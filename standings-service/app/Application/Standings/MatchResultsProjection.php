<?php

declare(strict_types=1);

namespace App\Application\Standings;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Projection\Projection;
use Illuminate\Support\Facades\DB;

final class MatchResultsProjection implements Projection
{
    public function __construct(private readonly StandingsProjector $projector) {}

    public function apply(EventEnvelope $event): void
    {
        if ($event->eventType !== EventType::MATCH_FINISHED) {
            return;
        }

        $this->projector->applyMatchResult(
            (string) $event->payload['match_id'],
            (string) $event->payload['home_team_id'],
            (string) $event->payload['away_team_id'],
            (int) $event->payload['home_score'],
            (int) $event->payload['away_score'],
        );
    }

    public function reset(): void
    {
        DB::table('match_results')->delete();
        DB::table('team_standings')->delete();
    }
}
