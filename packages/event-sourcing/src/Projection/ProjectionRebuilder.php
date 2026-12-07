<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Illuminate\Support\Facades\DB;

use function Illuminate\Support\now;

final readonly class ProjectionRebuilder
{
    public function __construct(
        private readonly EventSource $source,
        private readonly Projection $projection,
        private readonly string $name,
    ) {}

    public function rebuild(?int $after = null, int $batchSize = 500): int
    {
        return DB::transaction(function () use ($after, $batchSize): int {
            $resume = $after !== null;
            $this->checkpoint('running', $after ?? 0);

            if (! $resume) {
                $this->projection->reset();
            }

            $position = $after ?? 0;
            $applied = 0;

            do {
                $page = $this->source->stream($position, $batchSize);

                foreach ($page->events as $event) {
                    $this->projection->apply($event);
                    $applied++;
                }

                $position = $page->position;
            } while ($page->events !== []);

            $this->checkpoint('complete', $position);

            return $applied;
        });
    }

    private function checkpoint(string $status, int $position): void
    {
        DB::table('projection_checkpoints')->updateOrInsert(
            ['projection' => $this->name],
            [
                'position' => $position,
                'status' => $status,
                'rebuilt_at' => $status === 'complete' ? now() : null,
                'updated_at' => now(),
            ],
        );
    }
}
