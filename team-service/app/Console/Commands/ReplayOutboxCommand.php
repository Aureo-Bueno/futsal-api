<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Futsal\EventSourcing\Outbox\OutboxReplay;
use Illuminate\Console\Command;

final class ReplayOutboxCommand extends Command
{
    protected $signature = 'outbox:replay {--limit=100} {--attempts=0}';

    protected $description = 'Reenvia linhas failed da outbox para pending';

    public function handle(OutboxReplay $replay): int
    {
        $count = $replay->resetFailed(
            (int) $this->option('limit'),
            (int) $this->option('attempts'),
        );

        $this->info("Reset {$count} failed outbox events");

        return self::SUCCESS;
    }
}
