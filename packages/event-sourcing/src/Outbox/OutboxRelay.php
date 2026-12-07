<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Outbox;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Publisher\EventPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class OutboxRelay
{
    private readonly string $workerId;

    public function __construct(private readonly EventPublisher $publisher)
    {
        $this->workerId = (string) Str::uuid();
    }

    public function relay(int $limit = 100): int
    {
        $claimed = DB::transaction(fn (): array => $this->claim($limit));

        $published = 0;

        foreach ($claimed as $row) {
            try {
                $envelope = EventEnvelope::fromArray(
                    json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)
                );

                $this->publisher->publish((string) $row->topic, $envelope);

                DB::table('outbox_events')
                    ->where('id', $row->id)
                    ->where('locked_by', $this->workerId)
                    ->update([
                        'status' => 'published',
                        'published_at' => now(),
                        'locked_at' => null,
                        'locked_by' => null,
                        'updated_at' => now(),
                    ]);

                $published++;
            } catch (Throwable $exception) {
                $attempts = (int) $row->attempts + 1;

                DB::table('outbox_events')
                    ->where('id', $row->id)
                    ->where('locked_by', $this->workerId)
                    ->update([
                        'attempts' => $attempts,
                        'status' => $attempts >= 10 ? 'failed' : 'pending',
                        'available_at' => now()->addSeconds(min(60, 2 ** $attempts)),
                        'locked_at' => null,
                        'locked_by' => null,
                        'updated_at' => now(),
                    ]);

                report($exception);
            }
        }

        return $published;
    }

    private function claim(int $limit): array
    {
        $rows = DB::table('outbox_events')
            ->where('status', 'pending')
            ->where('available_at', '<=', now())
            ->where(function ($query): void {
                $query->whereNull('locked_at')
                    ->orWhere('locked_at', '<', now()->subMinutes(2));
            })
            ->orderBy('available_at')
            ->limit($limit)
            ->lock('for update skip locked')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        DB::table('outbox_events')
            ->whereIn('id', $rows->pluck('id')->all())
            ->update([
                'locked_at' => now(),
                'locked_by' => $this->workerId,
                'updated_at' => now(),
            ]);

        return $rows->all();
    }
}
