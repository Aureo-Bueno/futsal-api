<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

interface EventSource
{
    public function stream(int $after, int $limit): EventPage;
}
