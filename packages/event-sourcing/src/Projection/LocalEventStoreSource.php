<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Illuminate\Support\Facades\DB;

final readonly class LocalEventStoreSource implements EventSource
{
    public function __construct(private readonly EventUpcasterRegistry $upcasters) {}

    public function stream(int $after, int $limit): EventPage
    {
        $rows = DB::table('domain_events')
            ->where('global_position', '>', $after)
            ->orderBy('global_position')
            ->limit($limit)
            ->get();

        return new EventPage(
            $rows->map(fn ($row): EventEnvelope => $this->upcasters->upcast(new EventEnvelope(
                eventId: (string) $row->id,
                eventType: (string) $row->event_type,
                eventVersion: (int) $row->event_version,
                aggregateType: (string) $row->aggregate_type,
                aggregateId: (string) $row->aggregate_id,
                aggregateVersion: (int) $row->aggregate_version,
                payload: json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR),
                metadata: json_decode((string) $row->metadata, true, 512, JSON_THROW_ON_ERROR),
                occurredAt: new DateTimeImmutable((string) $row->occurred_at),
                producer: (string) $row->producer,
            )))->all(),
            (int) ($rows->last()?->global_position ?? $after),
        );
    }
}
