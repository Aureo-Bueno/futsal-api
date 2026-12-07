<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Standings\MatchResultsProjection;
use App\Application\Standings\StandingsProjector;
use Futsal\EventSourcing\Console\RebuildProjectionCommand;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\InboxEventSource;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;

final class RebuildStandingsCommand extends RebuildProjectionCommand
{
    protected $signature = 'standings:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói a classificação a partir do inbox local';

    protected function projection(): MatchResultsProjection
    {
        return new MatchResultsProjection($this->laravel->make(StandingsProjector::class));
    }

    protected function source(EventUpcasterRegistry $upcasters): EventSource
    {
        return new InboxEventSource($upcasters);
    }

    protected function projectionName(): string
    {
        return 'team_standings';
    }
}
