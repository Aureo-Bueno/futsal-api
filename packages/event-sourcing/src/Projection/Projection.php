<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Futsal\Contracts\EventEnvelope;

interface Projection
{
    public function apply(EventEnvelope $event): void;

    public function reset(): void;
}
