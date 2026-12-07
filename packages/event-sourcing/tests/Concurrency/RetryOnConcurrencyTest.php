<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Concurrency;

use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Exceptions\ConcurrencyException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RetryOnConcurrencyTest extends TestCase
{
    public function test_retries_only_concurrency_conflicts(): void
    {
        $calls = 0;

        $result = (new RetryOnConcurrency)->run(function () use (&$calls): string {
            $calls++;

            if ($calls < 3) {
                throw new ConcurrencyException('Aggregate version conflict');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(3, $calls);
    }

    public function test_rethrows_after_last_attempt(): void
    {
        $calls = 0;

        try {
            (new RetryOnConcurrency)->run(function () use (&$calls): void {
                $calls++;
                throw new ConcurrencyException('Aggregate version conflict');
            }, 2);
            $this->fail('Expected ConcurrencyException');
        } catch (ConcurrencyException) {
            $this->assertSame(2, $calls);
        }
    }

    public function test_does_not_retry_other_exceptions(): void
    {
        $calls = 0;

        try {
            (new RetryOnConcurrency)->run(function () use (&$calls): void {
                $calls++;
                throw new RuntimeException('boom');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            $this->assertSame(1, $calls);
        }
    }
}
