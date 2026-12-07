<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Illuminate\Support\Facades\DB;

final readonly class InboxEventSource implements EventSource
{
    public function __construct(private readonly EventUpcasterRegistry $upcasters) {}

    public function stream(int $after, int $limit): EventPage
    {
        $rows = DB::table('inbox_events')
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return new EventPage(
            $rows->map(fn ($row): EventEnvelope => $this->upcasters->upcast(
                EventEnvelope::fromArray(json_decode((string) $row->envelope, true, 512, JSON_THROW_ON_ERROR)),
            ))->all(),
            (int) ($rows->last()?->id ?? $after),
        );
    }
}
