<?php

declare(strict_types=1);

namespace RestoreHub;

use RestoreHub\Exceptions\SignatureVerificationException;

/** Verifies `X-RestoreHub-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, t.rawBody)>`. */
final class Webhook
{
    public const SIGNATURE_HEADER = 'X-RestoreHub-Signature';
    public const DEFAULT_TOLERANCE = 300;

    public static function verify(string $secret, string $rawBody, string $header, int $tolerance = self::DEFAULT_TOLERANCE, ?int $now = null): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$k] ??= $v;
        }
        $t = $parts['t'] ?? '';
        $v1 = $parts['v1'] ?? '';
        if ($secret === '' || !ctype_digit($t) || $v1 === '') {
            return false;
        }
        if (abs(($now ?? time()) - (int) $t) > $tolerance) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $t . '.' . $rawBody, $secret), $v1);
    }

    /**
     * Verify, then decode the event envelope `{ id, type, createdAt, serverId, data }`.
     *
     * @return array<string, mixed>
     */
    public static function constructEvent(string $rawBody, string $header, string $secret, int $tolerance = self::DEFAULT_TOLERANCE): array
    {
        if (!self::verify($secret, $rawBody, $header, $tolerance)) {
            throw new SignatureVerificationException('Invalid Restore Hub webhook signature');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new SignatureVerificationException('Webhook body is not a JSON object');
        }

        return $event;
    }

    /** Build a header value (for tests and local tooling). */
    public static function sign(string $secret, string $rawBody, ?int $timestamp = null): string
    {
        $t = $timestamp ?? time();

        return "t=$t,v1=" . hash_hmac('sha256', $t . '.' . $rawBody, $secret);
    }
}
