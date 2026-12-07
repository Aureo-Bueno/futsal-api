<?php

declare(strict_types=1);

namespace App\Application\Match;

use App\Application\Match\Projectors\MatchProjector;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Projection\Projection;
use Illuminate\Support\Facades\DB;

final class MatchProjection implements Projection
{
    public function __construct(private readonly MatchProjector $projector) {}

    public function apply(EventEnvelope $event): void
    {
        $this->projector->project([$event]);
    }

    public function reset(): void
    {
        DB::table('match_goals')->delete();
        DB::table('matches')->delete();
    }
}
