<?php

declare(strict_types=1);

namespace RestoreHub\Tests;

use PHPUnit\Framework\TestCase;
use RestoreHub\Exceptions\SignatureVerificationException;
use RestoreHub\Webhook;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const BODY = '{"id":"evt_1","type":"member.verified","data":{}}';

    public function testValidSignature(): void
    {
        $t = 1_700_000_000;
        $header = "t=$t,v1=" . hash_hmac('sha256', "$t." . self::BODY, self::SECRET);
        self::assertTrue(Webhook::verify(self::SECRET, self::BODY, $header, 300, $t + 10));
    }

    public function testRejectsTamperedBody(): void
    {
        $h = Webhook::sign(self::SECRET, self::BODY, 1000);
        self::assertFalse(Webhook::verify(self::SECRET, self::BODY . ' ', $h, 300, 1000));
    }

    public function testRejectsWrongSecret(): void
    {
        self::assertFalse(Webhook::verify('other', self::BODY, Webhook::sign(self::SECRET, self::BODY, 1000), 300, 1000));
    }

    public function testRejectsOutsideTolerance(): void
    {
        $h = Webhook::sign(self::SECRET, self::BODY, 1000);
        self::assertTrue(Webhook::verify(self::SECRET, self::BODY, $h, 300, 1300));
        self::assertFalse(Webhook::verify(self::SECRET, self::BODY, $h, 300, 1301));
        self::assertFalse(Webhook::verify(self::SECRET, self::BODY, $h, 300, 699));
    }

    public function testRejectsMalformedHeaders(): void
    {
        foreach (['', 't=1000', 'v1=abc', 't=abc,v1=def', 'garbage'] as $h) {
            self::assertFalse(Webhook::verify(self::SECRET, self::BODY, $h, 300, 1000), $h);
        }
        self::assertFalse(Webhook::verify('', self::BODY, Webhook::sign('', self::BODY, 1000), 300, 1000));
    }

    public function testConstructEvent(): void
    {
        $event = Webhook::constructEvent(self::BODY, Webhook::sign(self::SECRET, self::BODY), self::SECRET);
        self::assertSame('member.verified', $event['type']);

        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent(self::BODY, 't=1,v1=00', self::SECRET);
    }
}
