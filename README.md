# Restore Hub PHP SDK

[![CI](https://github.com/restorehub-dev/restorehub-php/actions/workflows/ci.yml/badge.svg)](https://github.com/restorehub-dev/restorehub-php/actions/workflows/ci.yml)
[![Packagist Version](https://img.shields.io/packagist/v/restorehub/restorehub-php.svg)](https://packagist.org/packages/restorehub/restorehub-php)
[![PHP Version](https://img.shields.io/packagist/php-v/restorehub/restorehub-php.svg)](https://packagist.org/packages/restorehub/restorehub-php)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](https://github.com/restorehub-dev/restorehub-php/blob/main/LICENSE)

Official PHP client for the [Restore Hub](https://restorehub.net) API: Discord verification,
server backups and member restore. Covers all 182 operations of the v1 OpenAPI spec.

## Install

```bash
composer require restorehub/restorehub-php
```

PHP 8.1+. Uses any PSR-18 HTTP client (found with php-http/discovery; Guzzle is installed by default).

## Quickstart

```php
use RestoreHub\Client;

$client = new Client(getenv('RESTOREHUB_API_KEY')); // rh_...

$servers = $client->servers->list();
$client->backups->create($serverId, ['name' => 'nightly']);
$client->serverConfig->updateWidget($serverId, ['dryRun' => 1], [/* ... */]);
```

Every operation lives on a resource named after its OpenAPI tag (`servers`, `members`, `backups`,
`serverConfig`, `widget`, `oauthClients`, ...). Path parameters are positional strings, then
`$query` (array) when the endpoint takes query parameters, then `$body` (array) when it takes a body.
Methods return the decoded JSON as an array. See `src/Generated/Operations.php` for the full
method-to-endpoint map.

Options: `new Client($key, ['baseUrl' => ..., 'maxRetries' => 3, 'maxRetryAfter' => 60, 'httpClient' => $psr18, 'requestFactory' => $psr17, 'streamFactory' => $psr17])`.

### Pagination

Cursor lists return `{ items, nextCursor }`. `paginate()` walks every page for you:

```php
foreach ($client->paginate(fn (array $q) => $client->members->listPulls($serverId, $q), ['limit' => 200]) as $pull) {
    // ...
}
```

### Errors and retries

`429` responses are retried on any method, honoring `Retry-After` (up to `maxRetryAfter` seconds). `5xx`
responses and network errors are retried with exponential backoff only for `GET` and `HEAD`; writes
(`POST`, `PUT`, `PATCH`, `DELETE`) are not idempotent, so re-fetch state instead.
Plan gates are never retried.

| Status | Exception |
|---|---|
| 400 | `ValidationException` (`issues()`) |
| 401 | `AuthenticationException` |
| 403 | `PermissionException` (`requiredScope()`) |
| 403 with `code` + `upgradeUrl` | `PlanLimitException` (`errorCode()`, `limit()`, `plan()`, `requiredPlan()`, `upgradeUrl()`) |
| 404 | `NotFoundException` |
| 409 | `ConflictException` |
| 429 | `RateLimitException` (extends `PlanLimitException`, adds `retryAfter()`) |
| 5xx | `ServerException` |
| network | `TransportException` |

All extend `RestoreHub\Exceptions\ApiException` (`status`, `body`, `headers`, `details()`) except
`TransportException`. Everything implements `RestoreHubException`.

### Webhooks

```php
use RestoreHub\Webhook;

$event = Webhook::constructEvent(
    file_get_contents('php://input'),            // raw body, before JSON parsing
    $_SERVER['HTTP_X_RESTOREHUB_SIGNATURE'] ?? '',
    getenv('RESTOREHUB_WEBHOOK_SECRET'),
); // throws SignatureVerificationException; default tolerance 300s
```

Deliveries can repeat or arrive out of order: de-duplicate on `$event['id']`.

### Laravel

The service provider is auto-discovered. Set `RESTOREHUB_API_KEY` (and `RESTOREHUB_WEBHOOK_SECRET`), then:

```php
public function __construct(private \RestoreHub\Client $restorehub) {}

Route::post('/restorehub/webhook', WebhookController::class)->middleware('restorehub.webhook');
```

Publish the config with `php artisan vendor:publish --tag=restorehub-config`.

### OAuth / OIDC provider

The `oauthProvider` resource maps the `/api/oauth2` endpoints, but the spec defines no request body for
`token` and `revoke` (they take form-encoded OAuth parameters). For the sign-in flow use a standard OAuth
library such as [league/oauth2-client](https://github.com/thephpleague/oauth2-client) pointed at
`https://api.restorehub.net/api/oauth2/.well-known/openid-configuration`.

## Development

```bash
composer install
php bin/generate.php   # regenerate src/Resources + src/Generated from spec/openapi.json
vendor/bin/phpunit
vendor/bin/phpstan analyse
```

## Releases

Tag `vX.Y.Z` and push the tag: CI creates the GitHub release, and Packagist picks up the new version
through the Packagist GitHub webhook (no secret is needed in this repo).

## License

MIT, see [LICENSE](LICENSE).
