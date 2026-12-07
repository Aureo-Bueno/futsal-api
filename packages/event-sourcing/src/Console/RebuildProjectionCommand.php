<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Console;

use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\Projection;
use Futsal\EventSourcing\Projection\ProjectionRebuilder;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Illuminate\Console\Command;

abstract class RebuildProjectionCommand extends Command
{
    protected $signature = 'projection:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói uma projeção a partir do event store local';

    abstract protected function projection(): Projection;

    abstract protected function source(EventUpcasterRegistry $upcasters): EventSource;

    abstract protected function projectionName(): string;

    public function handle(EventUpcasterRegistry $upcasters): int
    {
        $rebuilder = new ProjectionRebuilder(
            $this->source($upcasters),
            $this->projection(),
            $this->projectionName(),
        );

        $after = $this->option('after') === null ? null : (int) $this->option('after');
        $count = $rebuilder->rebuild($after, (int) $this->option('batch'));

        $this->info("Rebuilt {$count} events for {$this->projectionName()}");

        return self::SUCCESS;
    }
}
