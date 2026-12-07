<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Projection;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Projection\EventPage;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\Projection;
use Futsal\EventSourcing\Projection\ProjectionRebuilder;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProjectionRebuilderTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        $this->capsule = new Capsule;
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $container = new Container;
        $container->instance('db', $this->capsule->getDatabaseManager());
        Facade::setFacadeApplication($container);

        $this->capsule->schema()->create('projection_checkpoints', function (Blueprint $table): void {
            $table->string('projection')->primary();
            $table->integer('position');
            $table->string('status');
            $table->timestamp('rebuilt_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function test_rebuild_applies_all_events_and_records_checkpoint(): void
    {
        $projection = new RecordingProjection;
        $source = new ArrayEventSource([
            $this->event(1),
            $this->event(2),
        ]);

        $count = (new ProjectionRebuilder($source, $projection, 'teams'))
            ->rebuild();

        $this->assertSame(2, $count);
        $this->assertSame(['team.created', 'team.created'], $projection->applied);
        $this->assertSame('complete', $this->capsule->table('projection_checkpoints')->value('status'));
    }

    public function test_failure_rolls_back_state_and_checkpoint(): void
    {
        $projection = new RecordingProjection;
        $projection->failOnSecond = true;

        try {
            (new ProjectionRebuilder(new ArrayEventSource([$this->event(1), $this->event(2)]), $projection, 'teams'))
                ->rebuild();
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            $this->assertSame(['team.created'], $projection->applied);
            $this->assertSame(0, $this->capsule->table('projection_checkpoints')->count());
        }
    }

    public function test_resume_does_not_reset_projection(): void
    {
        $projection = new RecordingProjection;
        $projection->applied = ['team.created'];

        (new ProjectionRebuilder(new ArrayEventSource([$this->event(2)]), $projection, 'teams'))
            ->rebuild(1);

        $this->assertSame(['team.created', 'team.created'], $projection->applied);
    }

    private function event(int $position): EventEnvelope
    {
        return new EventEnvelope(
            eventId: "event-{$position}",
            eventType: EventType::TEAM_CREATED,
            eventVersion: 1,
            aggregateType: 'team',
            aggregateId: "team-{$position}",
            aggregateVersion: 1,
            payload: ['team_id' => "team-{$position}", 'name' => "Team {$position}"],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'team-service',
        );
    }
}

final class ArrayEventSource implements EventSource
{
    /** @param EventEnvelope[] $events */
    public function __construct(private readonly array $events) {}

    public function stream(int $after, int $limit): EventPage
    {
        $slice = array_values(array_filter($this->events, fn ($e) => (int) substr($e->eventId, -1) > $after));
        $page = array_slice($slice, 0, $limit);

        return new EventPage($page, $page === [] ? $after : (int) substr(end($page)->eventId, -1));
    }
}

final class RecordingProjection implements Projection
{
    public array $applied = [];

    public bool $failOnSecond = false;

    public function apply(EventEnvelope $event): void
    {
        if ($this->failOnSecond && count($this->applied) === 1) {
            throw new RuntimeException('boom');
        }

        $this->applied[] = $event->eventType;
    }

    public function reset(): void
    {
        $this->applied = [];
    }
}
