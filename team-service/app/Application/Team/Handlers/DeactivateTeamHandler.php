<?php

declare(strict_types=1);

namespace App\Application\Team\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Team\Team;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DeactivateTeamHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly EventStore $store,
        private readonly TeamProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $id): void
    {
        $this->retry->run(fn () => $this->apply($id));
    }

    private function apply(string $id): void
    {
        $events = $this->store->load('team', $id);

        if ($events === []) {
            throw new NotFoundHttpException('Team not found');
        }

        $team = Team::reconstitute($events);
        $team->deactivate();

        $this->repository->save(
            $team,
            Topics::TEAM_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
