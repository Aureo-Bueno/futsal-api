<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Match\Handlers\CreateMatchHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RebuildMatchProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_matches_from_local_event_store_and_removes_stale_read_models(): void
    {
        $homeId = (string) Str::uuid();
        $awayId = (string) Str::uuid();
        DB::table('known_teams')->insert([
            ['id' => $homeId, 'name' => 'Home', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $awayId, 'name' => 'Away', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $id = $this->app->make(CreateMatchHandler::class)
            ->handle($homeId, $awayId, '2026-12-01 10:00:00');

        $staleMatchId = (string) Str::uuid();
        $staleGoalId = (string) Str::uuid();
        DB::table('matches')->insert([
            'id' => $staleMatchId,
            'home_team_id' => $homeId,
            'away_team_id' => $awayId,
            'status' => 'finished',
            'home_score' => 9,
            'away_score' => 9,
            'scheduled_at' => '2026-11-30 10:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('match_goals')->insert([
            'id' => $staleGoalId,
            'match_id' => $staleMatchId,
            'team_id' => $homeId,
            'player_id' => (string) Str::uuid(),
            'minute' => 89,
            'own_goal' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('match:rebuild')->assertExitCode(0);

        $this->assertDatabaseMissing('matches', ['id' => $staleMatchId]);
        $this->assertDatabaseMissing('match_goals', ['id' => $staleGoalId]);
        $this->assertDatabaseMissing('match_goals', ['match_id' => $staleMatchId]);
        $this->assertDatabaseHas('matches', ['id' => $id, 'status' => 'scheduled']);
        $this->assertSame('complete', DB::table('projection_checkpoints')->where('projection', 'matches')->value('status'));
    }
}
