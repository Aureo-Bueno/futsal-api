<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Futsal\Contracts\EventEnvelope;

final readonly class EventPage
{
    /** @param EventEnvelope[] $events */
    public function __construct(
        public array $events,
        public int $position,
    ) {}
}
