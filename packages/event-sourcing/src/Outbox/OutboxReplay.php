<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Outbox;

use Illuminate\Support\Facades\DB;

final class OutboxReplay
{
    public function resetFailed(int $limit = 100, int $attempts = 0): int
    {
        return DB::table('outbox_events')
            ->where('status', 'failed')
            ->limit($limit)
            ->update([
                'status' => 'pending',
                'attempts' => $attempts,
                'available_at' => now(),
                'locked_at' => null,
                'locked_by' => null,
                'updated_at' => now(),
            ]);
    }
}
