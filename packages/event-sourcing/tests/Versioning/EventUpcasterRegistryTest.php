<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Versioning;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Versioning\EventUpcaster;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Futsal\EventSourcing\Versioning\UnsupportedEventVersionException;
use PHPUnit\Framework\TestCase;

final class EventUpcasterRegistryTest extends TestCase
{
    private function envelope(int $version): EventEnvelope
    {
        return new EventEnvelope(
            eventId: '33333333-3333-4333-8333-333333333333',
            eventType: 'team.created',
            eventVersion: $version,
            aggregateType: 'team',
            aggregateId: '44444444-4444-4444-8444-444444444444',
            aggregateVersion: 1,
            payload: ['name' => 'Tigers'],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'team-service',
        );
    }

    public function test_leaves_current_version_untouched(): void
    {
        $event = $this->envelope(1);

        $this->assertSame($event, (new EventUpcasterRegistry)->upcast($event));
    }

    public function test_applies_registered_upcaster(): void
    {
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

        $result = $registry->upcast($this->envelope(0));

        $this->assertSame(1, $result->eventVersion);
        $this->assertSame('Tigers', $result->payload['display_name']);
    }

    public function test_rejects_version_without_upcaster(): void
    {
        $this->expectException(UnsupportedEventVersionException::class);
        $this->expectExceptionMessage('team.created:5');

        (new EventUpcasterRegistry)->upcast($this->envelope(5));
    }
}
