<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Versioning;

use Futsal\Contracts\EventEnvelope;

interface EventUpcaster
{
    public function supports(EventEnvelope $event): bool;

    public function upcast(EventEnvelope $event): EventEnvelope;
}
