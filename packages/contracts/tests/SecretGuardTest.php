<?php

declare(strict_types=1);

namespace Futsal\Contracts\Tests;

use Futsal\Contracts\Internal\SecretGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretGuardTest extends TestCase
{
    public function test_accepts_configured_secret(): void
    {
        SecretGuard::assertNotDefault('a-random-secret', 'local-secret', 'INTERNAL_HMAC_SECRET');

        $this->assertTrue(true);
    }

    public function test_rejects_default_and_empty_secret(): void
    {
        foreach (['', 'local-secret'] as $value) {
            try {
                SecretGuard::assertNotDefault($value, 'local-secret', 'INTERNAL_HMAC_SECRET');
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('INTERNAL_HMAC_SECRET', $exception->getMessage());
            }
        }
    }
}
