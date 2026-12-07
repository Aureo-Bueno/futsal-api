<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Team\Projectors\TeamProjector;
use App\Application\Team\TeamProjection;
use Futsal\EventSourcing\Console\RebuildProjectionCommand;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\LocalEventStoreSource;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;

final class RebuildTeamProjectionCommand extends RebuildProjectionCommand
{
    protected $signature = 'team:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói times e jogadores a partir do event store local';

    protected function projection(): TeamProjection
    {
        return new TeamProjection($this->laravel->make(TeamProjector::class));
    }

    protected function source(EventUpcasterRegistry $upcasters): EventSource
    {
        return new LocalEventStoreSource($upcasters);
    }

    protected function projectionName(): string
    {
        return 'teams';
    }
}
