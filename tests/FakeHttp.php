<?php

declare(strict_types=1);

namespace RestoreHub\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RestoreHub\Client;

/** Queued-response PSR-18 client. No network. */
final class FakeHttp implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];
    /** @var list<float> */
    public array $sleeps = [];

    /** @param list<ResponseInterface|\Throwable> $queue */
    public function __construct(private array $queue = [])
    {
    }

    /**
     * @param array<mixed>|null $body
     * @param array<string, string> $headers
     */
    public static function json(int $status, ?array $body, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? throw new \LogicException('No queued response');
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    /** @param array<string, mixed> $options */
    public function client(array $options = []): Client
    {
        $f = new HttpFactory();

        return new Client('rh_test', $options + [
            'httpClient' => $this,
            'requestFactory' => $f,
            'streamFactory' => $f,
            'sleep' => function (float $s): void {
                $this->sleeps[] = $s;
            },
        ]);
    }
}
