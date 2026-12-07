<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Match\MatchProjection;
use App\Application\Match\Projectors\MatchProjector;
use Futsal\EventSourcing\Console\RebuildProjectionCommand;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\LocalEventStoreSource;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;

final class RebuildMatchProjectionCommand extends RebuildProjectionCommand
{
    protected $signature = 'match:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói partidas a partir do event store local';

    protected function projection(): MatchProjection
    {
        return new MatchProjection($this->laravel->make(MatchProjector::class));
    }

    protected function source(EventUpcasterRegistry $upcasters): EventSource
    {
        return new LocalEventStoreSource($upcasters);
    }

    protected function projectionName(): string
    {
        return 'matches';
    }
}
