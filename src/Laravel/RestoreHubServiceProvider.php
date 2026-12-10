<?php

declare(strict_types=1);

namespace RestoreHub\Laravel;

use Illuminate\Support\ServiceProvider;
use RestoreHub\Client;

final class RestoreHubServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/restorehub.php', 'restorehub');

        $this->app->singleton(Client::class, function ($app): Client {
            /** @var array{api_key?: string|null, base_url?: string, max_retries?: int} $config */
            $config = $app['config']->get('restorehub', []);

            return new Client((string) ($config['api_key'] ?? ''), [
                'baseUrl' => $config['base_url'] ?? Client::DEFAULT_BASE_URL,
                'maxRetries' => $config['max_retries'] ?? 3,
            ]);
        });
        $this->app->alias(Client::class, 'restorehub');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../../config/restorehub.php' => $this->app->configPath('restorehub.php')], 'restorehub-config');
        $this->app['router']->aliasMiddleware('restorehub.webhook', VerifyWebhookSignature::class);
    }
}
