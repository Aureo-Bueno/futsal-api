<?php

declare(strict_types=1);

namespace Futsal\Contracts\Internal;

use RuntimeException;

final class SecretGuard
{
    public static function assertNotDefault(string $value, string $default, string $name): void
    {
        if ($value === '' || $value === $default) {
            throw new RuntimeException("{$name} must be configured with a non-default value outside local development");
        }
    }
}
