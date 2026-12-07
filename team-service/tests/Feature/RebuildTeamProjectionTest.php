<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Team\Handlers\CreateTeamHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RebuildTeamProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_teams_from_local_event_store_and_removes_stale_read_models(): void
    {
        $id = $this->app->make(CreateTeamHandler::class)->handle('Rebuilt Team');

        $staleTeamId = (string) Str::uuid();
        $stalePlayerId = (string) Str::uuid();
        DB::table('teams')->insert([
            'id' => $staleTeamId,
            'name' => 'Stale Team',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('players')->insert([
            'id' => $stalePlayerId,
            'team_id' => $staleTeamId,
            'name' => 'Stale Player',
            'jersey_number' => 99,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('team:rebuild')->assertExitCode(0);

        $this->assertDatabaseMissing('teams', ['id' => $staleTeamId]);
        $this->assertDatabaseMissing('teams', ['name' => 'Stale Team']);
        $this->assertDatabaseMissing('players', ['id' => $stalePlayerId]);
        $this->assertDatabaseMissing('players', ['name' => 'Stale Player']);
        $this->assertDatabaseHas('teams', ['id' => $id, 'name' => 'Rebuilt Team']);
        $this->assertSame('complete', DB::table('projection_checkpoints')->where('projection', 'teams')->value('status'));
    }
}
