<?php

namespace App\Providers;

use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Eloquent\EloquentUserRepository;
use App\Services\Contracts\UserServiceInterface;
use App\Services\Implementations\UserService;
use Futsal\Contracts\Internal\RequestSigner;
use Futsal\Contracts\Internal\SecretGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UserRepositoryInterface::class, EloquentUserRepository::class);
        $this->app->singleton(UserServiceInterface::class, UserService::class);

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

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        $this->loadMigrationsFrom(base_path('vendor/laravel/passport/database/migrations'));
    }
}
