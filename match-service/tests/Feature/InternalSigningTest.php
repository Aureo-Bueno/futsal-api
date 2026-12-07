<?php

declare(strict_types=1);

namespace Tests\Feature;

use Futsal\Contracts\Internal\RequestSigner;
use RuntimeException;
use Tests\TestCase;

final class InternalSigningTest extends TestCase
{
    private string $configCachePath;

    private ?string $configCacheBackup = null;

    protected function setUp(): void
    {
        $basePath = dirname(__DIR__, 2);
        $this->configCachePath = $basePath.'/bootstrap/cache/config.php';

        if (is_file($this->configCachePath)) {
            $this->configCacheBackup = file_get_contents($this->configCachePath);
        }

        $command = sprintf(
            'cd %s && env APP_ENV=local INTERNAL_HMAC_SECRET=configured-secret php artisan config:cache --no-interaction',
            escapeshellarg($basePath),
        );

        exec($command, $output, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException('Unable to build config cache for test: '.implode("\n", $output));
        }

        putenv('INTERNAL_HMAC_SECRET=local-secret');
        $_ENV['INTERNAL_HMAC_SECRET'] = 'local-secret';
        $_SERVER['INTERNAL_HMAC_SECRET'] = 'local-secret';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->configCacheBackup === null) {
            @unlink($this->configCachePath);
        } else {
            file_put_contents($this->configCachePath, $this->configCacheBackup);
        }

        putenv('INTERNAL_HMAC_SECRET');
        unset($_ENV['INTERNAL_HMAC_SECRET'], $_SERVER['INTERNAL_HMAC_SECRET']);
    }

    public function test_request_signer_uses_cached_config_secret(): void
    {
        $signature = $this->app->make(RequestSigner::class)->sign('GET', '/api/test', '', '123');

        $this->assertSame(
            hash_hmac('sha256', "GET\n/api/test\n\n123", 'configured-secret'),
            $signature,
        );
    }
}
