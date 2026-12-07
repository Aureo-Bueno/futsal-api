<?php

namespace App\Providers;

use Aws\Sqs\SqsClient;
use Futsal\Contracts\Internal\RequestSigner;
use Futsal\Contracts\Internal\SecretGuard;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $secret = (string) config('services.internal.secret');

        if ($this->app->isProduction()) {
            SecretGuard::assertNotDefault($secret, 'local-secret', 'INTERNAL_HMAC_SECRET');
            SecretGuard::assertNotDefault(
                (string) config('app.key'),
                'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'APP_KEY',
            );
        }

        $this->app->singleton(RequestSigner::class, fn () => new RequestSigner($secret));

        $this->app->singleton(SqsClient::class, fn () => new SqsClient([
            'version' => 'latest',
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'endpoint' => env('AWS_ENDPOINT_URL'),
            'credentials' => [
                'key' => env('AWS_ACCESS_KEY_ID', 'test'),
                'secret' => env('AWS_SECRET_ACCESS_KEY', 'test'),
            ],
        ]));
    }

    public function boot(): void
    {
        //
    }
}
