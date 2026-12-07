<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Match\Handlers\CreateMatchHandler;
use App\Application\Match\Handlers\FinishMatchHandler;
use App\Application\Match\Handlers\StartMatchHandler;
use Futsal\EventSourcing\Exceptions\ConcurrencyException;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ConcurrencyRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_finish_match_succeeds_after_one_version_conflict(): void
    {
        $homeId = (string) Str::uuid();
        $awayId = (string) Str::uuid();
        DB::table('known_teams')->insert([
            ['id' => $homeId, 'name' => 'Home', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $awayId, 'name' => 'Away', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $matchId = $this->app->make(CreateMatchHandler::class)
            ->handle($homeId, $awayId, '2026-12-01 10:00:00');

        $this->app->make(StartMatchHandler::class)->handle($matchId);

        $inner = $this->app->make(EventStore::class);
        $this->app->instance(EventStore::class, new ConcurrencyOnceEventStore($inner));
        $this->app->forgetInstance(AggregateRepository::class);

        $this->app->make(FinishMatchHandler::class)->handle($matchId);

        $this->assertDatabaseHas('matches', ['id' => $matchId, 'status' => 'finished']);
    }
}

final class ConcurrencyOnceEventStore implements EventStore
{
    private bool $thrown = false;

    public function __construct(private readonly EventStore $inner) {}

    public function load(string $aggregateType, string $aggregateId): array
    {
        return $this->inner->load($aggregateType, $aggregateId);
    }

    public function append(
        string $aggregateType,
        string $aggregateId,
        int $expectedVersion,
        array $events,
        string $producer,
        array $metadata = [],
    ): array {
        if (! $this->thrown) {
            $this->thrown = true;
            throw new ConcurrencyException('Aggregate version conflict');
        }

        return $this->inner->append($aggregateType, $aggregateId, $expectedVersion, $events, $producer, $metadata);
    }
}
