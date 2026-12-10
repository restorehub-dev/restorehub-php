<?php

declare(strict_types=1);

namespace RestoreHub\Laravel;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RestoreHub\Webhook;
use Symfony\Component\HttpFoundation\Response;

/** Rejects requests whose X-RestoreHub-Signature does not match config('restorehub.webhook_secret'). */
final class VerifyWebhookSignature
{
    public function __construct(private readonly Repository $config)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) $this->config->get('restorehub.webhook_secret');
        $tolerance = (int) $this->config->get('restorehub.webhook_tolerance', Webhook::DEFAULT_TOLERANCE);
        $header = (string) $request->header(Webhook::SIGNATURE_HEADER, '');

        if (!Webhook::verify($secret, $request->getContent(), $header, $tolerance)) {
            return new JsonResponse(['error' => 'Invalid signature'], 401);
        }

        return $next($request);
    }
}
