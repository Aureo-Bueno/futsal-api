<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Versioning;

use RuntimeException;

final class UnsupportedEventVersionException extends RuntimeException {}
