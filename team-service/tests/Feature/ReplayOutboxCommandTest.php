<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReplayOutboxCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_resets_failed_rows_to_pending(): void
    {
        DB::table('outbox_events')->insert([
            'id' => '11111111-1111-4111-8111-111111111111',
            'event_id' => '22222222-2222-4222-8222-222222222222',
            'topic' => 'futsal-team-events',
            'payload' => '{}',
            'status' => 'failed',
            'attempts' => 10,
            'available_at' => now()->addDay(),
            'locked_at' => now(),
            'locked_by' => 'dead-worker',
        ]);

        $this->artisan('outbox:replay')->assertExitCode(0);

        $row = DB::table('outbox_events')->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertNull($row->locked_at);
        $this->assertNull($row->locked_by);
    }
}
