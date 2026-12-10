<?php

declare(strict_types=1);

namespace RestoreHub;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RestoreHub\Exceptions\ApiException;
use RestoreHub\Exceptions\TransportException;
use RestoreHub\Generated\Operations;

/**
 * Restore Hub API client.
 *
 * @generated-properties-start
 * @property-read Resources\AccountApi $account
 * @property-read Resources\AdsApi $ads
 * @property-read Resources\AlertsApi $alerts
 * @property-read Resources\AnalyticsApi $analytics
 * @property-read Resources\ApiKeysApi $apiKeys
 * @property-read Resources\AuditLogApi $auditLog
 * @property-read Resources\BackupsApi $backups
 * @property-read Resources\BillingApi $billing
 * @property-read Resources\BlacklistApi $blacklist
 * @property-read Resources\BotsApi $bots
 * @property-read Resources\DiscordGlueApi $discordGlue
 * @property-read Resources\DomainsApi $domains
 * @property-read Resources\FirewallApi $firewall
 * @property-read Resources\MarketplaceApi $marketplace
 * @property-read Resources\MembersApi $members
 * @property-read Resources\OAuthClientsApi $oauthClients
 * @property-read Resources\OAuthProviderApi $oauthProvider
 * @property-read Resources\PanelsApi $panels
 * @property-read Resources\PublicApi $public
 * @property-read Resources\ServerConfigApi $serverConfig
 * @property-read Resources\ServersApi $servers
 * @property-read Resources\TeamsApi $teams
 * @property-read Resources\TemplatesApi $templates
 * @property-read Resources\UploadApi $upload
 * @property-read Resources\WhitelistApi $whitelist
 * @property-read Resources\WidgetApi $widget
 * @generated-properties-end
 */
final class Client
{
    public const VERSION = '1.0.0';
    public const DEFAULT_BASE_URL = 'https://api.restorehub.net/api/v1';

    /** Plan gates: retrying never helps. */
    private const NO_RETRY_CODES = ['PLAN_READ_ONLY', 'FEATURE_NOT_AVAILABLE', 'MAX_SERVERS_REACHED', 'MAX_BOTS_REACHED', 'MAX_BACKUPS_REACHED'];

    private ClientInterface $http;
    private RequestFactoryInterface $requestFactory;
    private StreamFactoryInterface $streamFactory;
    private string $baseUrl;
    private int $maxRetries;
    private int $maxRetryAfter;
    /** @var callable(float): void */
    private $sleep;
    /** @var array<string, object> */
    private array $resources = [];

    /**
     * @param array{
     *     baseUrl?: string,
     *     maxRetries?: int,
     *     maxRetryAfter?: int,
     *     httpClient?: ClientInterface,
     *     requestFactory?: RequestFactoryInterface,
     *     streamFactory?: StreamFactoryInterface,
     *     sleep?: callable(float): void,
     * } $options maxRetries defaults to 3; maxRetryAfter (seconds) caps how long a Retry-After is waited out.
     */
    public function __construct(private readonly string $apiKey, array $options = [])
    {
        $this->baseUrl = rtrim($options['baseUrl'] ?? self::DEFAULT_BASE_URL, '/');
        $this->maxRetries = $options['maxRetries'] ?? 3;
        $this->maxRetryAfter = $options['maxRetryAfter'] ?? 60;
        $this->http = $options['httpClient'] ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $options['requestFactory'] ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $options['streamFactory'] ?? Psr17FactoryDiscovery::findStreamFactory();
        $this->sleep = $options['sleep'] ?? static fn (float $s) => usleep((int) ($s * 1_000_000));
    }

    public function __get(string $name): object
    {
        $class = Operations::RESOURCES[$name] ?? throw new \OutOfRangeException("Unknown resource \"$name\"");

        return $this->resources[$name] ??= new $class($this);
    }

    /** @param array<string, string> $params */
    public function path(string $template, array $params): string
    {
        return strtr($template, array_combine(
            array_map(fn ($k) => '{' . $k . '}', array_keys($params)),
            array_map('rawurlencode', array_values($params)),
        ));
    }

    /**
     * Send a request and return the decoded JSON body (null for empty responses).
     *
     * @param array<string, mixed> $query
     * @param array<mixed>|null $body
     * @param bool $multipart send $body as multipart/form-data (SplFileInfo values become file parts)
     * @return array<mixed>|null
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null, bool $multipart = false): ?array
    {
        // OAuth provider routes live at /api/oauth2, outside the v1 base
        $url = str_starts_with($path, '/api/')
            ? (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $this->baseUrl) . $path
            : $this->baseUrl . $path;
        $query = array_filter($query, fn ($v) => $v !== null);
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        for ($attempt = 0; ; $attempt++) {
            $request = $this->requestFactory->createRequest($method, $url)
                ->withHeader('Authorization', 'Bearer ' . $this->apiKey)
                ->withHeader('Accept', 'application/json')
                ->withHeader('User-Agent', 'restorehub-php/' . self::VERSION);
            if ($body !== null && $multipart) {
                $boundary = bin2hex(random_bytes(16));
                $request = $request->withHeader('Content-Type', "multipart/form-data; boundary=$boundary")
                    ->withBody($this->streamFactory->createStream(self::multipart($body, $boundary)));
            } elseif ($body !== null) {
                $request = $request->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streamFactory->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
            }

            try {
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                // writes are not idempotent: a lost response may still have been applied
                if (!$this->isSafe($method) || $attempt >= $this->maxRetries) {
                    throw new TransportException($e->getMessage(), 0, $e);
                }
                ($this->sleep)($this->backoff($attempt));
                continue;
            }

            $delay = $this->retryDelay($method, $response, $attempt);
            if ($delay === null) {
                break;
            }
            ($this->sleep)($delay);
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $decoded = $raw === '' ? null : json_decode($raw, true);
        if ($status >= 400) {
            throw ApiException::fromResponse($status, is_array($decoded) ? $decoded : ['error' => $raw], $response->getHeaders());
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Iterate every item of a cursor-paginated list (`items` + `nextCursor`).
     *
     * @param callable(array<string, mixed>): (array<mixed>|null) $fetch e.g. fn ($q) => $client->members->listPulls($id, $q)
     * @param array<string, mixed> $query
     * @return \Generator<int, mixed>
     */
    public function paginate(callable $fetch, array $query = []): \Generator
    {
        do {
            $page = $fetch($query) ?? [];
            $items = $page['items'] ?? $page['data'] ?? [];
            yield from is_array($items) ? array_values($items) : [];
            $query['cursor'] = $page['nextCursor'] ?? null;
        } while ($query['cursor'] !== null && $query['cursor'] !== '');
    }

    /** @param array<mixed> $fields */
    private static function multipart(array $fields, string $boundary): string
    {
        $out = '';
        foreach ($fields as $name => $value) {
            $out .= "--$boundary\r\n";
            if ($value instanceof \SplFileInfo) {
                $mime = (function_exists('mime_content_type') ? mime_content_type($value->getPathname()) : false) ?: 'application/octet-stream';
                $out .= "Content-Disposition: form-data; name=\"$name\"; filename=\"{$value->getFilename()}\"\r\nContent-Type: $mime\r\n\r\n"
                    . file_get_contents($value->getPathname()) . "\r\n";
            } else {
                $out .= "Content-Disposition: form-data; name=\"$name\"\r\n\r\n" . (is_scalar($value) ? (string) $value : '') . "\r\n";
            }
        }

        return $out . "--$boundary--\r\n";
    }

    private function retryDelay(string $method, ResponseInterface $response, int $attempt): ?float
    {
        $status = $response->getStatusCode();
        if ($attempt >= $this->maxRetries) {
            return null;
        }
        if ($status === 429) {
            $body = json_decode((string) $response->getBody(), true);
            $response->getBody()->rewind();
            if (is_array($body) && in_array($body['code'] ?? null, self::NO_RETRY_CODES, true)) {
                return null;
            }
            $after = $response->getHeaderLine('Retry-After');
            $seconds = is_numeric($after) ? (float) $after : (is_array($body) && isset($body['retryAfter']) ? (float) $body['retryAfter'] : null);
            if ($seconds !== null) {
                return $seconds <= $this->maxRetryAfter ? $seconds : null;
            }

            return $this->backoff($attempt);
        }
        // a 5xx write may already have been applied, so only reads retry
        if ($status >= 500 && $this->isSafe($method)) {
            return $this->backoff($attempt);
        }

        return null;
    }

    private function isSafe(string $method): bool
    {
        return in_array($method, ['GET', 'HEAD'], true);
    }

    private function backoff(int $attempt): float
    {
        return min(8.0, 0.5 * 2 ** $attempt) + mt_rand(0, 250) / 1000;
    }
}
