<?php

namespace App\Providers;

use Futsal\Contracts\Internal\RequestSigner;
use Futsal\Contracts\Internal\SecretGuard;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
