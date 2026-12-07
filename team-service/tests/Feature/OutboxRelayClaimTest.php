<?php

declare(strict_types=1);

namespace Tests\Feature;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Outbox\OutboxRelay;
use Futsal\EventSourcing\Publisher\EventPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OutboxRelayClaimTest extends TestCase
{
    use RefreshDatabase;

    private function pendingOutbox(string $worker): void
    {
        $event = new EventEnvelope(
            eventId: (string) Str::uuid(),
            eventType: EventType::TEAM_CREATED,
            eventVersion: 1,
            aggregateType: 'team',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 1,
            payload: ['team_id' => (string) Str::uuid(), 'name' => 'Tigers'],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'team-service',
        );

        DB::table('outbox_events')->insert([
            'id' => (string) Str::uuid(),
            'event_id' => $event->eventId,
            'topic' => 'futsal-team-events',
            'payload' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'available_at' => now(),
            'locked_at' => $worker === 'stale' ? now()->subMinutes(3) : null,
            'locked_by' => $worker === 'stale' ? 'old-worker' : null,
        ]);
    }

    public function test_claims_pending_rows_and_marks_them_published(): void
    {
        $this->pendingOutbox('fresh');

        $publisher = new class implements EventPublisher
        {
            public int $count = 0;

            public function publish(string $topicArn, EventEnvelope $envelope): void
            {
                $this->count++;
            }
        };
        $this->app->instance(EventPublisher::class, $publisher);

        $this->assertSame(1, $this->app->make(OutboxRelay::class)->relay());
        $this->assertSame(1, $publisher->count);
        $this->assertDatabaseHas('outbox_events', ['status' => 'published']);
        $this->assertNull(DB::table('outbox_events')->value('locked_by'));
    }

    public function test_reclaims_a_stale_lock(): void
    {
        $this->pendingOutbox('stale');

        $publisher = new class implements EventPublisher
        {
            public int $count = 0;

            public function publish(string $topicArn, EventEnvelope $envelope): void
            {
                $this->count++;
            }
        };
        $this->app->instance(EventPublisher::class, $publisher);

        $this->assertSame(1, $this->app->make(OutboxRelay::class)->relay());
        $this->assertSame(1, $publisher->count);
    }
}
