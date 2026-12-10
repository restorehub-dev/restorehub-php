<?php

declare(strict_types=1);

namespace RestoreHub\Tests;

use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use RestoreHub\Exceptions\ApiException;
use RestoreHub\Exceptions\AuthenticationException;
use RestoreHub\Exceptions\ConflictException;
use RestoreHub\Exceptions\NotFoundException;
use RestoreHub\Exceptions\PermissionException;
use RestoreHub\Exceptions\PlanLimitException;
use RestoreHub\Exceptions\RateLimitException;
use RestoreHub\Exceptions\ServerException;
use RestoreHub\Exceptions\TransportException;
use RestoreHub\Exceptions\ValidationException;
use RestoreHub\Generated\Operations;

final class ClientTest extends TestCase
{
    public function testGeneratedOperationCountMatchesSpec(): void
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/../spec/openapi.json'), true);
        $count = 0;
        foreach ($spec['paths'] as $item) {
            $count += count(array_intersect(array_keys($item), ['get', 'post', 'put', 'patch', 'delete']));
        }
        self::assertSame(182, $count);
        self::assertCount(182, Operations::ALL);

        $client = (new FakeHttp())->client();
        foreach (Operations::ALL as [, , $resource, $method]) {
            self::assertTrue(method_exists($client->{$resource}, $method), "$resource->$method");
        }
    }

    public function testBuildsRequest(): void
    {
        $http = new FakeHttp([FakeHttp::json(200, ['data' => ['ok' => true]])]);
        $result = $http->client()->serverConfig->updateWidget('srv 1', ['dryRun' => 1], ['isEnabled' => true]);

        self::assertSame(['data' => ['ok' => true]], $result);
        $req = $http->requests[0];
        self::assertSame('PUT', $req->getMethod());
        self::assertSame('https://api.restorehub.net/api/v1/servers/srv%201/widget?dryRun=1', (string) $req->getUri());
        self::assertSame('Bearer rh_test', $req->getHeaderLine('Authorization'));
        self::assertSame('{"isEnabled":true}', (string) $req->getBody());
    }

    public function testOauthProviderPathIsHostRelative(): void
    {
        $http = new FakeHttp([FakeHttp::json(200, [])]);
        $http->client()->oauthProvider->getUserinfo();
        self::assertSame('https://api.restorehub.net/api/oauth2/userinfo', (string) $http->requests[0]->getUri());
    }

    public function testMultipartUpload(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rh');
        file_put_contents($file, 'PNGDATA');
        $http = new FakeHttp([FakeHttp::json(201, ['url' => 'x'])]);
        $http->client()->upload->create(['file' => new \SplFileInfo($file), 'folder' => 'logos']);
        unlink($file);

        $req = $http->requests[0];
        self::assertStringStartsWith('multipart/form-data; boundary=', $req->getHeaderLine('Content-Type'));
        self::assertStringContainsString('PNGDATA', (string) $req->getBody());
        self::assertStringContainsString('name="folder"', (string) $req->getBody());
    }

    public function testRetriesRateLimitHonoringRetryAfter(): void
    {
        $http = new FakeHttp([
            FakeHttp::json(429, ['error' => 'slow', 'code' => 'RATE_LIMITED'], ['Retry-After' => '2']),
            FakeHttp::json(200, ['ok' => true]),
        ]);
        self::assertSame(['ok' => true], $http->client()->servers->list());
        self::assertSame([2.0], $http->sleeps);
    }

    public function testRetries5xxWithBackoffThenThrows(): void
    {
        $http = new FakeHttp(array_fill(0, 4, FakeHttp::json(503, ['error' => 'down'])));
        try {
            $http->client()->servers->get('s');
            self::fail('expected exception');
        } catch (ServerException $e) {
            self::assertSame(503, $e->status);
        }
        self::assertCount(4, $http->requests);
        self::assertCount(3, $http->sleeps);
        self::assertGreaterThan($http->sleeps[0], $http->sleeps[2]);
    }

    public function testDoesNotRetryPost5xx(): void
    {
        $http = new FakeHttp([FakeHttp::json(500, ['error' => 'boom'])]);
        $this->expectException(ServerException::class);
        try {
            $http->client()->servers->create(['guildId' => '1']);
        } finally {
            self::assertCount(1, $http->requests);
        }
    }

    public function testDoesNotRetryPut503(): void
    {
        $http = new FakeHttp([FakeHttp::json(503, ['error' => 'down'])]);
        try {
            $http->client()->servers->update('s', ['name' => 'x']);
            self::fail('expected exception');
        } catch (ServerException) {
        }
        self::assertCount(1, $http->requests);
        self::assertSame([], $http->sleeps);
    }

    public function testRetriesGet503(): void
    {
        $http = new FakeHttp([FakeHttp::json(503, ['error' => 'down']), FakeHttp::json(200, ['ok' => true])]);
        self::assertSame(['ok' => true], $http->client()->servers->get('s'));
        self::assertCount(2, $http->requests);
    }

    public function testRetriesPost429(): void
    {
        $http = new FakeHttp([
            FakeHttp::json(429, ['error' => 'slow', 'code' => 'RATE_LIMITED'], ['Retry-After' => '1']),
            FakeHttp::json(201, ['ok' => true]),
        ]);
        self::assertSame(['ok' => true], $http->client()->servers->create(['guildId' => '1']));
        self::assertSame([1.0], $http->sleeps);
    }

    public function testRetriesGetNetworkErrorButNotWrite(): void
    {
        $err = fn () => new class ('reset') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): \Psr\Http\Message\RequestInterface
            {
                return new Request('GET', '/');
            }
        };
        $http = new FakeHttp([$err(), FakeHttp::json(200, ['ok' => true])]);
        self::assertSame(['ok' => true], $http->client()->servers->list());

        $http = new FakeHttp([$err()]);
        $this->expectException(TransportException::class);
        $http->client()->servers->delete('s');
    }

    public function testPlanGateIsNotRetried(): void
    {
        $body = ['error' => 'Server limit reached (1/1).', 'code' => 'MAX_SERVERS_REACHED', 'limit' => ['name' => 'maxServers', 'value' => 1, 'current' => 1],
            'plan' => 'FREE', 'planSource' => 'account', 'requiredPlan' => 'STARTER', 'upgradeUrl' => 'https://restorehub.net/pricing'];
        $http = new FakeHttp([FakeHttp::json(403, $body)]);
        try {
            $http->client()->servers->create(['guildId' => '1']);
            self::fail('expected exception');
        } catch (PlanLimitException $e) {
            self::assertNotInstanceOf(RateLimitException::class, $e);
            self::assertSame('MAX_SERVERS_REACHED', $e->errorCode());
            self::assertSame('STARTER', $e->requiredPlan());
            self::assertSame('FREE', $e->plan());
            self::assertSame('account', $e->planSource());
            self::assertSame('https://restorehub.net/pricing', $e->upgradeUrl());
            self::assertSame(['name' => 'maxServers', 'value' => 1, 'current' => 1], $e->limit());
        }
        self::assertCount(1, $http->requests);
    }

    public function testLongCooldownIsNotWaitedOut(): void
    {
        $http = new FakeHttp([FakeHttp::json(429, ['error' => 'cooldown', 'code' => 'PULL_COOLDOWN_ACTIVE', 'retryAfter' => 3600], ['Retry-After' => '3600'])]);
        try {
            $http->client()->members->pull('s', ['sourceServerId' => 'x']);
            self::fail('expected exception');
        } catch (RateLimitException $e) {
            self::assertSame(3600, $e->retryAfter());
        }
        self::assertSame([], $http->sleeps);
    }

    /** @return iterable<string, array{int, array<string, mixed>, class-string}> */
    public static function statusMap(): iterable
    {
        yield '400' => [400, ['error' => 'bad', 'details' => ['issues' => [['path' => 'name']]]], ValidationException::class];
        yield '401' => [401, ['error' => 'no key'], AuthenticationException::class];
        yield '403' => [403, ['error' => 'scope', 'details' => ['requiredScope' => 'servers:write']], PermissionException::class];
        yield '404' => [404, ['error' => 'nope'], NotFoundException::class];
        yield '409' => [409, ['error' => 'conflict'], ConflictException::class];
        yield '418' => [418, ['error' => 'teapot'], ApiException::class];
    }

    /**
     * @param array<string, mixed> $body
     * @param class-string $class
     * @dataProvider statusMap
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('statusMap')]
    public function testMapsStatusToException(int $status, array $body, string $class): void
    {
        $http = new FakeHttp([FakeHttp::json($status, $body)]);
        try {
            $http->client()->servers->list();
            self::fail('expected exception');
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($body['error'], $e->getMessage());
            if ($e instanceof PermissionException) {
                self::assertSame('servers:write', $e->requiredScope());
            }
            if ($e instanceof ValidationException) {
                self::assertSame([['path' => 'name']], $e->issues());
            }
        }
    }

    public function testTransportErrorIsWrapped(): void
    {
        $err = new class ('reset') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): \Psr\Http\Message\RequestInterface
            {
                return new Request('GET', '/');
            }
        };
        $this->expectException(TransportException::class);
        (new FakeHttp([$err]))->client()->servers->create(["guildId" => "1"]);
    }

    public function testPaginateFollowsNextCursor(): void
    {
        $http = new FakeHttp([
            FakeHttp::json(200, ['items' => [1, 2], 'nextCursor' => 'abc']),
            FakeHttp::json(200, ['items' => [3], 'nextCursor' => null]),
        ]);
        $client = $http->client();
        $all = iterator_to_array($client->paginate(fn (array $q) => $client->members->listPulls('s', $q), ['limit' => 2]), false);

        self::assertSame([1, 2, 3], $all);
        self::assertStringContainsString('cursor=abc', $http->requests[1]->getUri()->getQuery());
        self::assertStringContainsString('limit=2', $http->requests[1]->getUri()->getQuery());
    }
}
