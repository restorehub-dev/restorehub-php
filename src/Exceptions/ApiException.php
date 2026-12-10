<?php

declare(strict_types=1);

namespace RestoreHub\Exceptions;

/** Any non-2xx response. Body follows `{ "error": string, "details"?: object }`. */
class ApiException extends \RuntimeException implements RestoreHubException
{
    /**
     * @param array<mixed> $body
     * @param array<string, list<string>> $headers
     */
    final public function __construct(
        string $message,
        public readonly int $status,
        public readonly array $body = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    /**
     * @param array<mixed> $body
     * @param array<string, list<string>> $headers
     */
    public static function fromResponse(int $status, array $body, array $headers = []): self
    {
        $message = is_string($body['error'] ?? null) ? $body['error'] : "HTTP $status";
        $isPlan = isset($body['code'], $body['upgradeUrl']) || ($status === 429 && isset($body['code']));
        $class = match (true) {
            $status === 429 => RateLimitException::class,
            $status === 403 && $isPlan => PlanLimitException::class,
            $status === 400 => ValidationException::class,
            $status === 401 => AuthenticationException::class,
            $status === 403 => PermissionException::class,
            $status === 404 => NotFoundException::class,
            $status === 409 => ConflictException::class,
            $status >= 500 => ServerException::class,
            default => self::class,
        };

        return new $class($message, $status, $body, $headers);
    }

    /** @return array<mixed> */
    public function details(): array
    {
        return is_array($this->body['details'] ?? null) ? $this->body['details'] : [];
    }

    public function errorCode(): ?string
    {
        return is_string($this->body['code'] ?? null) ? $this->body['code'] : null;
    }
}
