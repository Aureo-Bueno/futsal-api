<?php

declare(strict_types=1);

namespace Tests\Feature;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RebuildStandingsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_from_local_inbox(): void
    {
        $homeId = (string) Str::uuid();
        $awayId = (string) Str::uuid();
        $staleMatchId = (string) Str::uuid();
        $staleTeamId = (string) Str::uuid();
        $event = new EventEnvelope(
            eventId: (string) Str::uuid(),
            eventType: EventType::MATCH_FINISHED,
            eventVersion: 1,
            aggregateType: 'match',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 4,
            payload: [
                'match_id' => (string) Str::uuid(),
                'home_team_id' => $homeId,
                'away_team_id' => $awayId,
                'home_score' => 3,
                'away_score' => 1,
            ],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'match-service',
        );

        DB::table('match_results')->insert([
            'match_id' => $staleMatchId,
            'home_team_id' => $staleTeamId,
            'away_team_id' => (string) Str::uuid(),
            'home_score' => 9,
            'away_score' => 9,
            'processed_at' => now(),
        ]);
        DB::table('team_standings')->insert([
            'team_id' => $staleTeamId,
            'points' => 99,
            'played' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inbox_events')->insert([
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'envelope' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
            'received_at' => now(),
        ]);

        $this->artisan('standings:rebuild')->assertExitCode(0);

        $this->assertDatabaseMissing('match_results', ['match_id' => $staleMatchId]);
        $this->assertDatabaseMissing('team_standings', ['team_id' => $staleTeamId]);
        $this->assertDatabaseHas('match_results', ['match_id' => $event->payload['match_id']]);
        $this->assertDatabaseHas('team_standings', ['team_id' => $homeId, 'points' => 3, 'played' => 1]);
        $this->assertSame('complete', DB::table('projection_checkpoints')->where('projection', 'team_standings')->value('status'));
    }
}
