<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Standings\Handlers\SyncMatchResultsHandler;
use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StandingsInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_stores_consumed_envelope_in_inbox(): void
    {
        $eventId = (string) Str::uuid();
        $event = new EventEnvelope(
            eventId: $eventId,
            eventType: EventType::MATCH_FINISHED,
            eventVersion: 1,
            aggregateType: 'match',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 4,
            payload: [
                'match_id' => (string) Str::uuid(),
                'home_team_id' => (string) Str::uuid(),
                'away_team_id' => (string) Str::uuid(),
                'home_score' => 2,
                'away_score' => 0,
            ],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'match-service',
        );

        $this->app->make(SyncMatchResultsHandler::class)->handle($event);

        $row = DB::table('inbox_events')->where('event_id', $eventId)->first();
        $this->assertNotNull($row);
        $this->assertSame(EventType::MATCH_FINISHED, $row->event_type);
        $this->assertSame($eventId, json_decode((string) $row->envelope, true, 512, JSON_THROW_ON_ERROR)['event_id']);
    }

    public function test_suppresses_duplicate_event_ids(): void
    {
        $eventId = (string) Str::uuid();
        $event = $this->envelope(EventType::MATCH_FINISHED, $eventId);
        $handler = $this->app->make(SyncMatchResultsHandler::class);

        $handler->handle($event);
        $handler->handle($event);

        $this->assertSame(1, DB::table('inbox_events')->where('event_id', $eventId)->count());
        $this->assertSame(1, DB::table('processed_events')->where('event_id', $eventId)->count());
        $this->assertSame(1, DB::table('match_results')->where('match_id', $event->payload['match_id'])->count());
    }

    public function test_stores_cancelled_event_without_changing_match_results(): void
    {
        $eventId = (string) Str::uuid();
        $event = $this->envelope(EventType::MATCH_CANCELLED, $eventId);

        $this->app->make(SyncMatchResultsHandler::class)->handle($event);

        $row = DB::table('inbox_events')->where('event_id', $eventId)->first();
        $this->assertNotNull($row);
        $this->assertSame(EventType::MATCH_CANCELLED, $row->event_type);
        $this->assertSame($eventId, json_decode((string) $row->envelope, true, 512, JSON_THROW_ON_ERROR)['event_id']);
        $this->assertSame(0, DB::table('match_results')->where('match_id', $event->payload['match_id'])->count());
        $this->assertSame(0, DB::table('team_standings')->count());
    }

    public function test_rolls_back_projection_when_inbox_event_id_conflicts(): void
    {
        $eventId = (string) Str::uuid();
        $event = $this->envelope(EventType::MATCH_FINISHED, $eventId);

        DB::table('inbox_events')->insert([
            'event_id' => $eventId,
            'event_type' => EventType::MATCH_FINISHED,
            'envelope' => '{}',
            'received_at' => now(),
        ]);

        try {
            $this->app->make(SyncMatchResultsHandler::class)->handle($event);
            $this->fail('Expected unique constraint violation for inbox event_id');
        } catch (UniqueConstraintViolationException) {
        }

        $this->assertSame(0, DB::table('match_results')->where('match_id', $event->payload['match_id'])->count());
        $this->assertSame(0, DB::table('team_standings')->count());
        $this->assertSame(0, DB::table('processed_events')->where('event_id', $eventId)->count());
        $this->assertSame(1, DB::table('inbox_events')->where('event_id', $eventId)->count());
    }

    private function envelope(string $eventType, string $eventId): EventEnvelope
    {
        return new EventEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            eventVersion: 1,
            aggregateType: 'match',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 4,
            payload: [
                'match_id' => (string) Str::uuid(),
                'home_team_id' => (string) Str::uuid(),
                'away_team_id' => (string) Str::uuid(),
                'home_score' => 2,
                'away_score' => 0,
            ],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'match-service',
        );
    }
}
