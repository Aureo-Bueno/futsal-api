<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Store;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Store\PostgresEventStore;
use Futsal\EventSourcing\Versioning\EventUpcaster;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

final class PostgresEventStoreTest extends TestCase
{
    private mixed $previousApp = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousApp = Facade::getFacadeApplication();
    }

    protected function tearDown(): void
    {
        DB::clearResolvedInstance('db');
        Facade::setFacadeApplication($this->previousApp);

        parent::tearDown();
    }

    public function test_load_upcasts_each_envelope_before_returning_it(): void
    {
        $container = new Container;
        $container->instance('db', new FakeConnectionManager([$this->row()]));
        Facade::setFacadeApplication($container);
        DB::clearResolvedInstance('db');

        $registry = new EventUpcasterRegistry;
        $registry->register(new class implements EventUpcaster
        {
            public function supports(EventEnvelope $event): bool
            {
                return $event->eventType === 'team.created' && $event->eventVersion === 0;
            }

            public function upcast(EventEnvelope $event): EventEnvelope
            {
                return new EventEnvelope(
                    eventId: $event->eventId,
                    eventType: $event->eventType,
                    eventVersion: 1,
                    aggregateType: $event->aggregateType,
                    aggregateId: $event->aggregateId,
                    aggregateVersion: $event->aggregateVersion,
                    payload: [...$event->payload, 'display_name' => $event->payload['name']],
                    metadata: $event->metadata,
                    occurredAt: $event->occurredAt,
                    producer: $event->producer,
                );
            }
        });

        $events = (new PostgresEventStore($registry))->load('team', '44444444-4444-4444-8444-444444444444');

        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]->eventVersion);
        $this->assertSame('Tigers', $events[0]->payload['display_name']);
    }

    private function row(): object
    {
        return (object) [
            'id' => '33333333-3333-4333-8333-333333333333',
            'event_type' => 'team.created',
            'event_version' => 0,
            'aggregate_type' => 'team',
            'aggregate_id' => '44444444-4444-4444-8444-444444444444',
            'aggregate_version' => 1,
            'payload' => json_encode(['name' => 'Tigers'], JSON_THROW_ON_ERROR),
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'occurred_at' => '2026-11-29T10:00:00+00:00',
            'producer' => 'team-service',
        ];
    }
}

final class FakeConnectionManager
{
    public function __construct(private readonly array $rows) {}

    public function table(string $table): FakeQueryBuilder
    {
        return new FakeQueryBuilder($this->rows);
    }
}

final class FakeQueryBuilder
{
    public function __construct(private readonly array $rows) {}

    public function where(...$arguments): self
    {
        return $this;
    }

    public function orderBy(...$arguments): self
    {
        return $this;
    }

    public function get(): FakeCollection
    {
        return new FakeCollection($this->rows);
    }
}

final class FakeCollection
{
    public function __construct(private readonly array $items) {}

    public function map(callable $callback): self
    {
        return new self(array_map($callback, $this->items));
    }

    public function all(): array
    {
        return $this->items;
    }
}
