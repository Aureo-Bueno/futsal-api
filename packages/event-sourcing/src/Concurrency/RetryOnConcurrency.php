<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Concurrency;

use Futsal\EventSourcing\Exceptions\ConcurrencyException;

final class RetryOnConcurrency
{
    public function run(callable $operation, int $attempts = 3): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();
            } catch (ConcurrencyException $exception) {
                if ($attempt >= $attempts) {
                    throw $exception;
                }

                usleep(random_int(20_000, 80_000) * $attempt);
            }
        }
    }
}
