<?php

declare(strict_types=1);

namespace RestoreHub\Tests;

use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;
use RestoreHub\Laravel\VerifyWebhookSignature;
use RestoreHub\Webhook;

final class LaravelMiddlewareTest extends TestCase
{
    public function testAcceptsValidAndRejectsInvalid(): void
    {
        $mw = new VerifyWebhookSignature(new Repository(['restorehub' => ['webhook_secret' => 's3cret']]));
        $body = '{"id":"evt_1"}';
        $next = fn () => new Response('ok');

        $good = Request::create('/hook', 'POST', server: ['HTTP_X_RESTOREHUB_SIGNATURE' => Webhook::sign('s3cret', $body)], content: $body);
        self::assertSame(200, $mw->handle($good, $next)->getStatusCode());

        $bad = Request::create('/hook', 'POST', server: ['HTTP_X_RESTOREHUB_SIGNATURE' => Webhook::sign('wrong', $body)], content: $body);
        self::assertSame(401, $mw->handle($bad, $next)->getStatusCode());
    }
}
