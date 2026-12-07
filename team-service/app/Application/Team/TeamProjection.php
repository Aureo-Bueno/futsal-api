<?php

declare(strict_types=1);

namespace App\Application\Team;

use App\Application\Team\Projectors\TeamProjector;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Projection\Projection;
use Illuminate\Support\Facades\DB;

final class TeamProjection implements Projection
{
    public function __construct(private readonly TeamProjector $projector) {}

    public function apply(EventEnvelope $event): void
    {
        $this->projector->project([$event]);
    }

    public function reset(): void
    {
        DB::table('players')->delete();
        DB::table('teams')->delete();
    }
}
