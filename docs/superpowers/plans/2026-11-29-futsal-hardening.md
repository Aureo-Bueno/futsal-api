# Futsal Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fechar as cinco bordas frágeis do monorepo (concorrência, outbox, versão de eventos, reprojeção e higiene) com mecanismos centralizados nos pacotes compartilhados.

**Architecture:** `packages/event-sourcing` passa a conter retry otimista, claim exclusivo da outbox, registry de upcast e primitivas de reprojeção; `packages/contracts` ganha a constante de versão e o guard de segredos. Cada serviço recebe apenas adapters, comandos finos e migrations novas. Nenhuma migration existente é editada.

**Tech Stack:** PHP 8.5, Laravel 13, PHPUnit 13 (pacotes) / 12 (apps), PostgreSQL 17, LocalStack SNS/SQS, Docker Compose, Pint, PHPStan.

**Spec:** `docs/superpowers/specs/2026-11-29-futsal-hardening-design.md`

## Global Constraints

- PHP 8.5 em todos os projetos; `declare(strict_types=1)` em classes novas de `app/` e dos pacotes, exceto service providers que seguem o estilo atual (sem a diretiva).
- `EventVersion::CURRENT = 1`; escrita de eventos continua gerando `event_version = 1`.
- Nenhuma migration já aplicada é alterada; toda mudança de schema vem de migration nova com timestamp `2026_11_29_...`.
- Comandos de teste dos pacotes: `php vendor/bin/phpunit --filter <Test>` dentro do diretório do pacote. Comandos de teste dos apps: `docker compose exec -T <serviço> php artisan test --filter=<Test>`.
- Não fazer `git commit`, `push` ou PR nesta sessão; cada task termina com um checkpoint de verificação (`git status`/`git diff`).
- Convenção de mensagem para commits futuros: `feat`, `fix`, `test`, `chore` (ex.: `fix(outbox): claim exclusivo com skip locked`), conforme `git log --oneline -10`.

---

### Task 1: `RetryOnConcurrency` no pacote

**Files:**
- Create: `packages/event-sourcing/src/Concurrency/RetryOnConcurrency.php`
- Test: `packages/event-sourcing/tests/Concurrency/RetryOnConcurrencyTest.php`

**Interfaces:**
- Consumes: `Futsal\EventSourcing\Exceptions\ConcurrencyException` (já existe).
- Produces: `RetryOnConcurrency::run(callable $operation, int $attempts = 3): mixed`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Concurrency;

use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Exceptions\ConcurrencyException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RetryOnConcurrencyTest extends TestCase
{
    public function test_retries_only_concurrency_conflicts(): void
    {
        $calls = 0;

        $result = (new RetryOnConcurrency)->run(function () use (&$calls): string {
            $calls++;

            if ($calls < 3) {
                throw new ConcurrencyException('Aggregate version conflict');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(3, $calls);
    }

    public function test_rethrows_after_last_attempt(): void
    {
        $calls = 0;

        try {
            (new RetryOnConcurrency)->run(function () use (&$calls): void {
                $calls++;
                throw new ConcurrencyException('Aggregate version conflict');
            }, 2);
            $this->fail('Expected ConcurrencyException');
        } catch (ConcurrencyException) {
            $this->assertSame(2, $calls);
        }
    }

    public function test_does_not_retry_other_exceptions(): void
    {
        $calls = 0;

        try {
            (new RetryOnConcurrency)->run(function () use (&$calls): void {
                $calls++;
                throw new RuntimeException('boom');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            $this->assertSame(1, $calls);
        }
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `cd packages/event-sourcing && php vendor/bin/phpunit --filter RetryOnConcurrencyTest`
Expected: FAIL — `Class "Futsal\EventSourcing\Concurrency\RetryOnConcurrency" not found`.

- [ ] **Step 3: Implementar o mínimo**

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Concurrency;

use Futsal\EventSourcing\Exceptions\ConcurrencyException;

final class RetryOnConcurrency
{
    public function run(callable $operation, int $attempts = 3): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();
            } catch (ConcurrencyException $exception) {
                if ($attempt >= $attempts) {
                    throw $exception;
                }

                usleep(random_int(20_000, 80_000) * $attempt);
            }
        }
    }
}
```

- [ ] **Step 4: Rodar e confirmar o sucesso**

Run: `cd packages/event-sourcing && php vendor/bin/phpunit --filter RetryOnConcurrencyTest`
Expected: PASS (3 testes).

- [ ] **Step 5: Checkpoint**

Run: `git status --short` — confirmar apenas os dois arquivos novos.

---

### Task 2: Handlers com retry e mapeamento 409

**Files:**
- Modify: 5 handlers em `match-service/app/Application/Match/Handlers/`
- Modify: 6 handlers em `team-service/app/Application/{Team,Player}/Handlers/`
- Modify: `match-service/bootstrap/app.php`, `team-service/bootstrap/app.php`
- Test: `match-service/tests/Feature/ConcurrencyRetryTest.php`

**Interfaces:**
- Consumes: `RetryOnConcurrency::run()` da Task 1.
- Produces: nenhuma nova assinatura pública; `handle()` mantém assinaturas atuais.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Match\Handlers\CreateMatchHandler;
use App\Application\Match\Handlers\FinishMatchHandler;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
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
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `docker compose exec -T match-service php artisan test --filter=ConcurrencyRetryTest`
Expected: FAIL — `ConcurrencyException` propagado; `matches.status` continua `scheduled`.

- [ ] **Step 3: Refatorar os 11 handlers**

Todos seguem o mesmo padrão: injetar `RetryOnConcurrency`, mover o corpo para `apply()` privado e chamar `retry->run()` em `handle()`. Nos três handlers que criam ID (`CreateMatchHandler`, `CreateTeamHandler`, `RegisterPlayerHandler`), o UUID é gerado **fora** do retry para que a resposta seja estável entre tentativas.

`match-service/app/Application/Match/Handlers/CreateMatchHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateMatchHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $homeTeamId, string $awayTeamId, string $scheduledAt): string
    {
        $id = (string) Str::uuid();
        $this->retry->run(fn () => $this->apply($id, $homeTeamId, $awayTeamId, $scheduledAt));

        return $id;
    }

    private function apply(string $id, string $homeTeamId, string $awayTeamId, string $scheduledAt): void
    {
        $activeTeams = DB::table('known_teams')
            ->whereIn('id', [$homeTeamId, $awayTeamId])
            ->where('active', true)
            ->count();

        if ($activeTeams !== 2) {
            throw new MatchDomainException('Both teams must exist and be active');
        }

        $match = MatchAggregate::create($id, $homeTeamId, $awayTeamId, $scheduledAt);

        $this->repository->save(
            $match,
            Topics::MATCH_EVENTS,
            fn (array $events) => $this->projector->project($events),
        );
    }
}
```

`match-service/app/Application/Match/Handlers/StartMatchHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;

final class StartMatchHandler
{
    public function __construct(
        private readonly EventStore $store,
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $matchId): void
    {
        $this->retry->run(fn () => $this->apply($matchId));
    }

    private function apply(string $matchId): void
    {
        $events = $this->store->load('match', $matchId);

        if ($events === []) {
            throw new MatchDomainException('Match not found');
        }

        $match = MatchAggregate::reconstitute($events);
        $match->start();

        $this->repository->save(
            $match,
            Topics::MATCH_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

`match-service/app/Application/Match/Handlers/ScoreGoalHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;
use Illuminate\Support\Facades\DB;

final class ScoreGoalHandler
{
    public function __construct(
        private readonly EventStore $store,
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $matchId, string $teamId, string $playerId, int $minute, bool $ownGoal = false): void
    {
        $this->retry->run(fn () => $this->apply($matchId, $teamId, $playerId, $minute, $ownGoal));
    }

    private function apply(string $matchId, string $teamId, string $playerId, int $minute, bool $ownGoal): void
    {
        $player = DB::table('known_players')
            ->where('id', $playerId)
            ->where('team_id', $teamId)
            ->where('active', true)
            ->first();

        if ($player === null) {
            throw new MatchDomainException('Player must belong to the scoring team and be active');
        }

        $events = $this->store->load('match', $matchId);

        if ($events === []) {
            throw new MatchDomainException('Match not found');
        }

        $match = MatchAggregate::reconstitute($events);
        $match->scoreGoal($teamId, $playerId, $minute, $ownGoal);

        $this->repository->save(
            $match,
            Topics::MATCH_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

`match-service/app/Application/Match/Handlers/FinishMatchHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;

final class FinishMatchHandler
{
    public function __construct(
        private readonly EventStore $store,
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $matchId): void
    {
        $this->retry->run(fn () => $this->apply($matchId));
    }

    private function apply(string $matchId): void
    {
        $events = $this->store->load('match', $matchId);

        if ($events === []) {
            throw new MatchDomainException('Match not found');
        }

        $match = MatchAggregate::reconstitute($events);
        $match->finish();

        $this->repository->save(
            $match,
            Topics::MATCH_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

`match-service/app/Application/Match/Handlers/CancelMatchHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;

final class CancelMatchHandler
{
    public function __construct(
        private readonly EventStore $store,
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $matchId, string $reason): void
    {
        $this->retry->run(fn () => $this->apply($matchId, $reason));
    }

    private function apply(string $matchId, string $reason): void
    {
        $events = $this->store->load('match', $matchId);

        if ($events === []) {
            throw new MatchDomainException('Match not found');
        }

        $match = MatchAggregate::reconstitute($events);
        $match->cancel($reason);

        $this->repository->save(
            $match,
            Topics::MATCH_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

`team-service/app/Application/Team/Handlers/CreateTeamHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Team\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Team\Team;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Illuminate\Support\Str;

final class CreateTeamHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly TeamProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $name): string
    {
        $id = (string) Str::uuid();
        $this->retry->run(fn () => $this->apply($id, $name));

        return $id;
    }

    private function apply(string $id, string $name): void
    {
        $team = Team::create($id, $name);

        $this->repository->save(
            $team,
            Topics::TEAM_EVENTS,
            fn (array $events) => $this->projector->project($events),
        );
    }
}
```

`team-service/app/Application/Team/Handlers/RenameTeamHandler.php`:

```php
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

final class RenameTeamHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly EventStore $store,
        private readonly TeamProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $id, string $name): void
    {
        $this->retry->run(fn () => $this->apply($id, $name));
    }

    private function apply(string $id, string $name): void
    {
        $events = $this->store->load('team', $id);

        if ($events === []) {
            throw new NotFoundHttpException('Team not found');
        }

        $team = Team::reconstitute($events);
        $team->rename($name);

        $this->repository->save(
            $team,
            Topics::TEAM_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

`team-service/app/Application/Team/Handlers/DeactivateTeamHandler.php`:

```php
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
```

`team-service/app/Application/Player/Handlers/RegisterPlayerHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Player\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Player\Exceptions\PlayerDomainException;
use App\Domain\Player\Player;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RegisterPlayerHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly TeamProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $teamId, string $name, int $jerseyNumber): string
    {
        $id = (string) Str::uuid();
        $this->retry->run(fn () => $this->apply($id, $teamId, $name, $jerseyNumber));

        return $id;
    }

    private function apply(string $id, string $teamId, string $name, int $jerseyNumber): void
    {
        $team = DB::table('teams')->where('id', $teamId)->where('active', true)->first();

        if ($team === null) {
            throw new PlayerDomainException('Active team not found');
        }

        $exists = DB::table('players')
            ->where('team_id', $teamId)
            ->where('jersey_number', $jerseyNumber)
            ->where('active', true)
            ->exists();

        if ($exists) {
            throw new PlayerDomainException('Jersey number already in use');
        }

        $player = Player::register($id, $teamId, $name, $jerseyNumber);

        $this->repository->save(
            $player,
            Topics::TEAM_EVENTS,
            fn (array $events) => $this->projector->project($events),
        );
    }
}
```

`team-service/app/Application/Player/Handlers/TransferPlayerHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Player\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Player\Exceptions\PlayerDomainException;
use App\Domain\Player\Player;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TransferPlayerHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly EventStore $store,
        private readonly TeamProjector $projector,
        private readonly RetryOnConcurrency $retry,
    ) {}

    public function handle(string $id, string $toTeamId): void
    {
        $this->retry->run(fn () => $this->apply($id, $toTeamId));
    }

    private function apply(string $id, string $toTeamId): void
    {
        $events = $this->store->load('player', $id);

        if ($events === []) {
            throw new NotFoundHttpException('Player not found');
        }

        $team = DB::table('teams')->where('id', $toTeamId)->where('active', true)->first();

        if ($team === null) {
            throw new PlayerDomainException('Active destination team not found');
        }

        $player = Player::reconstitute($events);
        $player->transferTo($toTeamId);

        $this->repository->save(
            $player,
            Topics::TEAM_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

`team-service/app/Application/Player/Handlers/RemovePlayerHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Player\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Player\Player;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Concurrency\RetryOnConcurrency;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class RemovePlayerHandler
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
        $events = $this->store->load('player', $id);

        if ($events === []) {
            throw new NotFoundHttpException('Player not found');
        }

        $player = Player::reconstitute($events);
        $player->remove();

        $this->repository->save(
            $player,
            Topics::TEAM_EVENTS,
            fn (array $pending) => $this->projector->project($pending),
        );
    }
}
```

Em `match-service/bootstrap/app.php` e `team-service/bootstrap/app.php`, adicionar o import e o renderizador dentro de `withExceptions`:

```php
use Futsal\EventSourcing\Exceptions\ConcurrencyException;
```

```php
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ConcurrencyException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        });

        $exceptions->render(function (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
```

O bloco acima substitui o `withExceptions` completo de `match-service/bootstrap/app.php`; em `team-service/bootstrap/app.php`, conferir se já existe um `render` para `DomainException`/`NotFoundHttpException` e mantê-lo abaixo do novo renderizador de 409.

- [ ] **Step 4: Rodar testes dos dois serviços**

Run: `docker compose exec -T match-service php artisan test --filter=ConcurrencyRetryTest` → PASS.
Run: `docker compose exec -T team-service php artisan test` → PASS (todos os handlers continuam respondendo).
Run: `docker compose exec -T match-service php artisan test` → PASS.

- [ ] **Step 5: Checkpoint**

Run: `git status --short` — confirmar 13 arquivos alterados + 1 teste novo.

---

### Task 3: Claim exclusivo na outbox

**Files:**
- Create: `team-service/database/migrations/2026_11_29_000001_add_outbox_claim_columns.php`
- Create: `match-service/database/migrations/2026_11_29_000001_add_outbox_claim_columns.php`
- Modify: `packages/event-sourcing/src/Outbox/OutboxRelay.php`
- Test: `team-service/tests/Feature/OutboxRelayClaimTest.php`

**Interfaces:**
- Consumes: `EventPublisher::publish()` (já existe).
- Produces: `OutboxRelay::relay()` mantém assinatura; colunas `locked_at`, `locked_by`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Outbox\OutboxRelay;
use Futsal\EventSourcing\Publisher\EventPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OutboxRelayClaimTest extends TestCase
{
    use RefreshDatabase;

    private function pendingOutbox(string $worker): void
    {
        $event = new EventEnvelope(
            eventId: (string) Str::uuid(),
            eventType: EventType::TEAM_CREATED,
            eventVersion: 1,
            aggregateType: 'team',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 1,
            payload: ['team_id' => (string) Str::uuid(), 'name' => 'Tigers'],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'team-service',
        );

        DB::table('outbox_events')->insert([
            'id' => (string) Str::uuid(),
            'event_id' => $event->eventId,
            'topic' => 'futsal-team-events',
            'payload' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'available_at' => now(),
            'locked_at' => $worker === 'stale' ? now()->subMinutes(3) : null,
            'locked_by' => $worker === 'stale' ? 'old-worker' : null,
        ]);
    }

    public function test_claims_pending_rows_and_marks_them_published(): void
    {
        $this->pendingOutbox('fresh');

        $publisher = new class implements EventPublisher
        {
            public int $count = 0;

            public function publish(string $topicArn, EventEnvelope $envelope): void
            {
                $this->count++;
            }
        };
        $this->app->instance(EventPublisher::class, $publisher);

        $this->assertSame(1, $this->app->make(OutboxRelay::class)->relay());
        $this->assertSame(1, $publisher->count);
        $this->assertDatabaseHas('outbox_events', ['status' => 'published']);
        $this->assertNull(DB::table('outbox_events')->value('locked_by'));
    }

    public function test_reclaims_a_stale_lock(): void
    {
        $this->pendingOutbox('stale');

        $publisher = new class implements EventPublisher
        {
            public int $count = 0;

            public function publish(string $topicArn, EventEnvelope $envelope): void
            {
                $this->count++;
            }
        };
        $this->app->instance(EventPublisher::class, $publisher);

        $this->assertSame(1, $this->app->make(OutboxRelay::class)->relay());
        $this->assertSame(1, $publisher->count);
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `docker compose exec -T team-service php artisan test --filter=OutboxRelayClaimTest`
Expected: FAIL — coluna `locked_at` inexistente.

- [ ] **Step 3: Criar as migrations nos dois serviços**

Conteúdo idêntico em `team-service/database/migrations/2026_11_29_000001_add_outbox_claim_columns.php` e `match-service/database/migrations/2026_11_29_000001_add_outbox_claim_columns.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->timestampTz('locked_at')->nullable();
            $table->string('locked_by')->nullable();
            $table->index(['status', 'locked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex(['status', 'locked_at']);
            $table->dropColumn(['locked_at', 'locked_by']);
        });
    }
};
```

- [ ] **Step 4: Reescrever `OutboxRelay`**

```php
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
            ->lockForUpdate()
            ->skipLocked()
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
```

- [ ] **Step 5: Rodar testes**

Run: `docker compose exec -T team-service php artisan test --filter=OutboxRelayClaimTest` → PASS.
Run: `docker compose exec -T team-service php artisan test --filter=OutboxRelayCommandTest` → PASS.
Run: `docker compose exec -T match-service php artisan test` → PASS.

- [ ] **Step 6: Checkpoint**

Run: `git status --short`.

---

### Task 4: Replay da outbox

**Files:**
- Create: `packages/event-sourcing/src/Outbox/OutboxReplay.php`
- Create: `team-service/app/Console/Commands/ReplayOutboxCommand.php`
- Create: `match-service/app/Console/Commands/ReplayOutboxCommand.php`
- Test: `team-service/tests/Feature/ReplayOutboxCommandTest.php`

**Interfaces:**
- Consumes: tabela `outbox_events` com colunas da Task 3.
- Produces: `OutboxReplay::resetFailed(int $limit, int $attempts = 0): int`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReplayOutboxCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_resets_failed_rows_to_pending(): void
    {
        DB::table('outbox_events')->insert([
            'id' => '11111111-1111-4111-8111-111111111111',
            'event_id' => '22222222-2222-4222-8222-222222222222',
            'topic' => 'futsal-team-events',
            'payload' => '{}',
            'status' => 'failed',
            'attempts' => 10,
            'available_at' => now()->addDay(),
            'locked_at' => now(),
            'locked_by' => 'dead-worker',
        ]);

        $this->artisan('outbox:replay')->assertExitCode(0);

        $row = DB::table('outbox_events')->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertNull($row->locked_at);
        $this->assertNull($row->locked_by);
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `docker compose exec -T team-service php artisan test --filter=ReplayOutboxCommandTest`
Expected: FAIL — comando `outbox:replay` inexistente.

- [ ] **Step 3: Implementar o serviço no pacote**

```php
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
```

- [ ] **Step 4: Implementar os dois comandos finos**

Conteúdo idêntico em `team-service/app/Console/Commands/ReplayOutboxCommand.php` e `match-service/app/Console/Commands/ReplayOutboxCommand.php` (trocar apenas o `description` se desejar):

```php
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
```

- [ ] **Step 5: Rodar testes**

Run: `docker compose exec -T team-service php artisan test --filter=ReplayOutboxCommandTest` → PASS.
Run: `docker compose exec -T match-service php artisan list --raw` → deve conter `outbox:replay`.

- [ ] **Step 6: Checkpoint**

Run: `git status --short`.

---

### Task 5: Versionamento efetivo com upcast

**Files:**
- Create: `packages/contracts/src/EventVersion.php`
- Create: `packages/event-sourcing/src/Versioning/EventUpcaster.php`
- Create: `packages/event-sourcing/src/Versioning/EventUpcasterRegistry.php`
- Create: `packages/event-sourcing/src/Versioning/UnsupportedEventVersionException.php`
- Modify: `packages/event-sourcing/src/Store/PostgresEventStore.php`
- Modify: `packages/event-sourcing/src/Consumer/SqsEventConsumer.php`
- Modify: `team-service/app/Providers/EventSourcingServiceProvider.php`
- Modify: `match-service/app/Providers/EventSourcingServiceProvider.php`
- Test: `packages/event-sourcing/tests/Versioning/EventUpcasterRegistryTest.php`

**Interfaces:**
- Consumes: `EventEnvelope`, `EventVersion::CURRENT`.
- Produces: `EventUpcasterRegistry::upcast(EventEnvelope): EventEnvelope`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Versioning;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Versioning\EventUpcaster;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Futsal\EventSourcing\Versioning\UnsupportedEventVersionException;
use PHPUnit\Framework\TestCase;

final class EventUpcasterRegistryTest extends TestCase
{
    private function envelope(int $version): EventEnvelope
    {
        return new EventEnvelope(
            eventId: '33333333-3333-4333-8333-333333333333',
            eventType: 'team.created',
            eventVersion: $version,
            aggregateType: 'team',
            aggregateId: '44444444-4444-4444-8444-444444444444',
            aggregateVersion: 1,
            payload: ['name' => 'Tigers'],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'team-service',
        );
    }

    public function test_leaves_current_version_untouched(): void
    {
        $event = $this->envelope(1);

        $this->assertSame($event, (new EventUpcasterRegistry)->upcast($event));
    }

    public function test_applies_registered_upcaster(): void
    {
        $registry = new EventUpcasterRegistry;
        $registry->register(new class implements EventUpcaster
        {
            public function supports(EventEnvelope $event): bool
            {
                return $event->eventType === 'team.created' && $event->eventVersion === 0;
            }

            public function upcast(EventEnvelope $event): EventEnvelope
            {
                return new EventEnvelope(
                    eventId: $event->eventId,
                    eventType: $event->eventType,
                    eventVersion: 1,
                    aggregateType: $event->aggregateType,
                    aggregateId: $event->aggregateId,
                    aggregateVersion: $event->aggregateVersion,
                    payload: [...$event->payload, 'display_name' => $event->payload['name']],
                    metadata: $event->metadata,
                    occurredAt: $event->occurredAt,
                    producer: $event->producer,
                );
            }
        });

        $result = $registry->upcast($this->envelope(0));

        $this->assertSame(1, $result->eventVersion);
        $this->assertSame('Tigers', $result->payload['display_name']);
    }

    public function test_rejects_version_without_upcaster(): void
    {
        $this->expectException(UnsupportedEventVersionException::class);
        $this->expectExceptionMessage('team.created:5');

        (new EventUpcasterRegistry)->upcast($this->envelope(5));
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `cd packages/event-sourcing && php vendor/bin/phpunit --filter EventUpcasterRegistryTest`
Expected: FAIL — classes inexistentes.

- [ ] **Step 3: Implementar contrato e registry**

`packages/contracts/src/EventVersion.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts;

final class EventVersion
{
    public const int CURRENT = 1;
}
```

`packages/event-sourcing/src/Versioning/EventUpcaster.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Versioning;

use Futsal\Contracts\EventEnvelope;

interface EventUpcaster
{
    public function supports(EventEnvelope $event): bool;

    public function upcast(EventEnvelope $event): EventEnvelope;
}
```

`packages/event-sourcing/src/Versioning/UnsupportedEventVersionException.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Versioning;

use RuntimeException;

final class UnsupportedEventVersionException extends RuntimeException {}
```

`packages/event-sourcing/src/Versioning/EventUpcasterRegistry.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Versioning;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventVersion;

final class EventUpcasterRegistry
{
    /** @var EventUpcaster[] */
    private array $upcasters = [];

    public function register(EventUpcaster $upcaster): void
    {
        $this->upcasters[] = $upcaster;
    }

    public function upcast(EventEnvelope $event): EventEnvelope
    {
        do {
            $applied = false;

            foreach ($this->upcasters as $upcaster) {
                if ($upcaster->supports($event)) {
                    $event = $upcaster->upcast($event);
                    $applied = true;
                    break;
                }
            }
        } while ($applied);

        if ($event->eventVersion !== EventVersion::CURRENT) {
            throw new UnsupportedEventVersionException(
                "Unsupported event version for {$event->eventType}:{$event->eventVersion}",
            );
        }

        return $event;
    }
}
```

- [ ] **Step 4: Integrar no store e no consumidor**

Em `packages/event-sourcing/src/Store/PostgresEventStore.php`, adicionar `use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;`, trocar a classe para:

```php
final class PostgresEventStore implements EventStore
{
    public function __construct(private readonly EventUpcasterRegistry $upcasters) {}
```

e envolver o envelope no `map()` de `load()`:

```php
            ->map(fn ($row): EventEnvelope => $this->upcasters->upcast(new EventEnvelope(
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
            )))
```

Em `packages/event-sourcing/src/Consumer/SqsEventConsumer.php`, adicionar o import e o parâmetro de construtor:

```php
    public function __construct(
        private readonly SqsClient $sqs,
        private readonly LoggerInterface $logger,
        private readonly EventUpcasterRegistry $upcasters,
    ) {}
```

e trocar a linha de dispatch dentro do `try`:

```php
                $handler->handle($this->upcasters->upcast(EventEnvelope::fromArray($payload)));
```

- [ ] **Step 5: Registrar o singleton nos providers**

Em `team-service/app/Providers/EventSourcingServiceProvider.php` e `match-service/app/Providers/EventSourcingServiceProvider.php`, adicionar:

```php
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
```

```php
        $this->app->singleton(EventUpcasterRegistry::class);
```

`- [ ] **Step 6: Rodar testes**

Run: `cd packages/event-sourcing && php vendor/bin/phpunit --filter EventUpcasterRegistryTest` → PASS.
Run: `docker compose exec -T team-service php artisan test` → PASS.
Run: `docker compose exec -T match-service php artisan test` → PASS.
Run: `docker compose exec -T standings-service php artisan test` → PASS (o `SqsEventConsumer` é auto-resolvido pelo container com o registry).

- [ ] **Step 7: Checkpoint**

Run: `git status --short`.

---

### Task 6: Primitivas de reprojeção no pacote

**Files:**
- Create: `packages/event-sourcing/src/Projection/Projection.php`
- Create: `packages/event-sourcing/src/Projection/EventPage.php`
- Create: `packages/event-sourcing/src/Projection/EventSource.php`
- Create: `packages/event-sourcing/src/Projection/LocalEventStoreSource.php`
- Create: `packages/event-sourcing/src/Projection/InboxEventSource.php`
- Create: `packages/event-sourcing/src/Projection/ProjectionRebuilder.php`
- Create: `packages/event-sourcing/src/Console/RebuildProjectionCommand.php`
- Test: `packages/event-sourcing/tests/Projection/ProjectionRebuilderTest.php`

**Interfaces:**
- Consumes: `EventEnvelope`, `EventSource::stream(int, int): EventPage`, `EventUpcasterRegistry::upcast()`.
- Produces: `Projection::apply()/reset()`, `ProjectionRebuilder::rebuild(?int, int): int`.

- [ ] **Step 1: Escrever o teste que falha**

O teste usa SQLite em memória com Capsule, porque o pacote não tem bootstrap Laravel:

```php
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
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `cd packages/event-sourcing && php vendor/bin/phpunit --filter ProjectionRebuilderTest`
Expected: FAIL — classes inexistentes.

- [ ] **Step 3: Criar as interfaces e fontes**

`packages/event-sourcing/src/Projection/Projection.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Futsal\Contracts\EventEnvelope;

interface Projection
{
    public function apply(EventEnvelope $event): void;

    public function reset(): void;
}
```

`packages/event-sourcing/src/Projection/EventPage.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Futsal\Contracts\EventEnvelope;

final readonly class EventPage
{
    /** @param EventEnvelope[] $events */
    public function __construct(
        public array $events,
        public int $position,
    ) {}
}
```

`packages/event-sourcing/src/Projection/EventSource.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

interface EventSource
{
    public function stream(int $after, int $limit): EventPage;
}
```

`packages/event-sourcing/src/Projection/LocalEventStoreSource.php`:

```php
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
```

`packages/event-sourcing/src/Projection/InboxEventSource.php`:

```php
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
```

- [ ] **Step 4: Criar o rebuilder e a classe base de comando**

`packages/event-sourcing/src/Projection/ProjectionRebuilder.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Projection;

use Illuminate\Support\Facades\DB;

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
```

`packages/event-sourcing/src/Console/RebuildProjectionCommand.php`:

```php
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
```

- [ ] **Step 5: Rodar testes**

Run: `cd packages/event-sourcing && php vendor/bin/phpunit --filter ProjectionRebuilderTest` → PASS (3 testes).

- [ ] **Step 6: Checkpoint**

Run: `git status --short`.

---

### Task 7: Inbox e rebuild do standings

**Files:**
- Create: `standings-service/database/migrations/2026_11_29_000002_create_inbox_events.php`
- Create: `standings-service/database/migrations/2026_11_29_000003_create_projection_checkpoints.php`
- Modify: `standings-service/app/Application/Standings/Handlers/SyncMatchResultsHandler.php`
- Create: `standings-service/app/Application/Standings/MatchResultsProjection.php`
- Create: `standings-service/app/Console/Commands/RebuildStandingsCommand.php`
- Test: `standings-service/tests/Feature/StandingsInboxTest.php`
- Modify: `standings-service/tests/Feature/RebuildStandingsCommandTest.php`

**Interfaces:**
- Consumes: `Projection`, `InboxEventSource`, `RebuildProjectionCommand` da Task 6.
- Produces: `MatchResultsProjection`, tabela `inbox_events`.

- [ ] **Step 1: Escrever o teste que falha**

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Standings\Handlers\SyncMatchResultsHandler;
use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StandingsInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_stores_consumed_envelope_in_inbox(): void
    {
        $eventId = (string) Str::uuid();
        $event = new EventEnvelope(
            eventId: $eventId,
            eventType: EventType::MATCH_FINISHED,
            eventVersion: 1,
            aggregateType: 'match',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 4,
            payload: [
                'match_id' => (string) Str::uuid(),
                'home_team_id' => (string) Str::uuid(),
                'away_team_id' => (string) Str::uuid(),
                'home_score' => 2,
                'away_score' => 0,
            ],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'match-service',
        );

        $this->app->make(SyncMatchResultsHandler::class)->handle($event);

        $row = DB::table('inbox_events')->where('event_id', $eventId)->first();
        $this->assertNotNull($row);
        $this->assertSame(EventType::MATCH_FINISHED, $row->event_type);
        $this->assertSame($eventId, json_decode((string) $row->envelope, true, 512, JSON_THROW_ON_ERROR)['event_id']);
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `docker compose exec -T standings-service php artisan test --filter=StandingsInboxTest`
Expected: FAIL — tabela `inbox_events` inexistente.

- [ ] **Step 3: Criar as migrations**

`standings-service/database/migrations/2026_11_29_000002_create_inbox_events.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('event_id')->unique();
            $table->string('event_type');
            $table->jsonb('envelope');
            $table->timestampTz('received_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_events');
    }
};
```

`standings-service/database/migrations/2026_11_29_000003_create_projection_checkpoints.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projection_checkpoints', function (Blueprint $table): void {
            $table->string('projection')->primary();
            $table->bigInteger('position');
            $table->string('status');
            $table->timestampTz('rebuilt_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projection_checkpoints');
    }
};
```

- [ ] **Step 4: Gravar o envelope no handler**

Substituir `standings-service/app/Application/Standings/Handlers/SyncMatchResultsHandler.php` por:

```php
<?php

declare(strict_types=1);

namespace App\Application\Standings\Handlers;

use App\Application\Standings\StandingsProjector;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Consumer\DomainEventHandler;
use Illuminate\Support\Facades\DB;

final class SyncMatchResultsHandler implements DomainEventHandler
{
    private const CONSUMER = 'standings-service:match-results';

    public function __construct(private readonly StandingsProjector $projector) {}

    public function handle(EventEnvelope $event): void
    {
        DB::transaction(function () use ($event): void {
            $alreadyProcessed = DB::table('processed_events')
                ->where('consumer', self::CONSUMER)
                ->where('event_id', $event->eventId)
                ->exists();

            if ($alreadyProcessed) {
                return;
            }

            if ($event->eventType === EventType::MATCH_FINISHED) {
                $this->projector->applyMatchResult(
                    (string) $event->payload['match_id'],
                    (string) $event->payload['home_team_id'],
                    (string) $event->payload['away_team_id'],
                    (int) $event->payload['home_score'],
                    (int) $event->payload['away_score'],
                );
            }

            DB::table('inbox_events')->insert([
                'event_id' => $event->eventId,
                'event_type' => $event->eventType,
                'envelope' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
                'received_at' => now(),
            ]);

            DB::table('processed_events')->insert([
                'consumer' => self::CONSUMER,
                'event_id' => $event->eventId,
                'processed_at' => now(),
            ]);
        });
    }
}
```

- [ ] **Step 5: Criar o adapter e o comando**

`standings-service/app/Application/Standings/MatchResultsProjection.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Standings;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Projection\Projection;
use Illuminate\Support\Facades\DB;

final class MatchResultsProjection implements Projection
{
    public function __construct(private readonly StandingsProjector $projector) {}

    public function apply(EventEnvelope $event): void
    {
        if ($event->eventType !== EventType::MATCH_FINISHED) {
            return;
        }

        $this->projector->applyMatchResult(
            (string) $event->payload['match_id'],
            (string) $event->payload['home_team_id'],
            (string) $event->payload['away_team_id'],
            (int) $event->payload['home_score'],
            (int) $event->payload['away_score'],
        );
    }

    public function reset(): void
    {
        DB::table('match_results')->delete();
        DB::table('team_standings')->delete();
    }
}
```

`standings-service/app/Console/Commands/RebuildStandingsCommand.php` (substitui a implementação HTTP atual):

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Standings\MatchResultsProjection;
use App\Application\Standings\StandingsProjector;
use Futsal\EventSourcing\Console\RebuildProjectionCommand;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\InboxEventSource;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;

final class RebuildStandingsCommand extends RebuildProjectionCommand
{
    protected $signature = 'standings:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói a classificação a partir do inbox local';

    protected function projection(): MatchResultsProjection
    {
        return new MatchResultsProjection($this->laravel->make(StandingsProjector::class));
    }

    protected function source(EventUpcasterRegistry $upcasters): EventSource
    {
        return new InboxEventSource($upcasters);
    }

    protected function projectionName(): string
    {
        return 'team_standings';
    }
}
```

- [ ] **Step 6: Rodar testes e substituir o teste antigo de rebuild**

`standings-service/tests/Feature/RebuildStandingsCommandTest.php` passa a semear o inbox em vez de fazer HTTP fake:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RebuildStandingsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_from_local_inbox(): void
    {
        $homeId = (string) Str::uuid();
        $awayId = (string) Str::uuid();
        $event = new EventEnvelope(
            eventId: (string) Str::uuid(),
            eventType: EventType::MATCH_FINISHED,
            eventVersion: 1,
            aggregateType: 'match',
            aggregateId: (string) Str::uuid(),
            aggregateVersion: 4,
            payload: [
                'match_id' => (string) Str::uuid(),
                'home_team_id' => $homeId,
                'away_team_id' => $awayId,
                'home_score' => 3,
                'away_score' => 1,
            ],
            metadata: [],
            occurredAt: new DateTimeImmutable,
            producer: 'match-service',
        );

        DB::table('inbox_events')->insert([
            'event_id' => $event->eventId,
            'event_type' => $event->eventType,
            'envelope' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
            'received_at' => now(),
        ]);

        $this->artisan('standings:rebuild')->assertExitCode(0);

        $this->assertDatabaseHas('match_results', ['match_id' => $event->payload['match_id']]);
        $this->assertDatabaseHas('team_standings', ['team_id' => $homeId, 'points' => 3, 'played' => 1]);
        $this->assertSame('complete', DB::table('projection_checkpoints')->where('projection', 'team_standings')->value('status'));
    }
}
```

Run: `docker compose exec -T standings-service php artisan test --filter=StandingsInboxTest` → PASS.
Run: `docker compose exec -T standings-service php artisan test --filter=RebuildStandingsCommandTest` → PASS.
Run: `docker compose exec -T standings-service php artisan test` → PASS.

- [ ] **Step 7: Checkpoint**

Run: `git status --short`.

---

### Task 8: Rebuild de team/match e limpeza de snapshots

**Files:**
- Create: `team-service/database/migrations/2026_11_29_000002_create_projection_checkpoints.php`
- Create: `match-service/database/migrations/2026_11_29_000002_create_projection_checkpoints.php`
- Create: `team-service/database/migrations/2026_11_29_000003_drop_snapshots.php`
- Create: `match-service/database/migrations/2026_11_29_000003_drop_snapshots.php`
- Create: `team-service/app/Application/Team/TeamProjection.php`
- Create: `match-service/app/Application/Match/MatchProjection.php`
- Create: `team-service/app/Console/Commands/RebuildTeamProjectionCommand.php`
- Create: `match-service/app/Console/Commands/RebuildMatchProjectionCommand.php`
- Test: `team-service/tests/Feature/RebuildTeamProjectionTest.php`
- Test: `match-service/tests/Feature/RebuildMatchProjectionTest.php`

**Interfaces:**
- Consumes: `LocalEventStoreSource`, `RebuildProjectionCommand` da Task 6.
- Produces: `team:rebuild`, `match:rebuild`.

- [ ] **Step 1: Escrever os testes que falham**

`team-service/tests/Feature/RebuildTeamProjectionTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Team\Handlers\CreateTeamHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RebuildTeamProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_teams_from_local_event_store(): void
    {
        $id = $this->app->make(CreateTeamHandler::class)->handle('Rebuilt Team');

        DB::table('teams')->delete();
        $this->assertSame(0, DB::table('teams')->count());

        $this->artisan('team:rebuild')->assertExitCode(0);

        $this->assertDatabaseHas('teams', ['id' => $id, 'name' => 'Rebuilt Team']);
        $this->assertSame('complete', DB::table('projection_checkpoints')->where('projection', 'teams')->value('status'));
    }
}
```

`match-service/tests/Feature/RebuildMatchProjectionTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Match\Handlers\CreateMatchHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RebuildMatchProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_matches_from_local_event_store(): void
    {
        $homeId = (string) Str::uuid();
        $awayId = (string) Str::uuid();
        DB::table('known_teams')->insert([
            ['id' => $homeId, 'name' => 'Home', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $awayId, 'name' => 'Away', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $id = $this->app->make(CreateMatchHandler::class)
            ->handle($homeId, $awayId, '2026-12-01 10:00:00');

        DB::table('matches')->delete();

        $this->artisan('match:rebuild')->assertExitCode(0);

        $this->assertDatabaseHas('matches', ['id' => $id, 'status' => 'scheduled']);
        $this->assertSame('complete', DB::table('projection_checkpoints')->where('projection', 'matches')->value('status'));
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `docker compose exec -T team-service php artisan test --filter=RebuildTeamProjectionTest` → FAIL (comando inexistente).
Run: `docker compose exec -T match-service php artisan test --filter=RebuildMatchProjectionTest` → FAIL (comando inexistente).

- [ ] **Step 3: Criar as migrations**

`create_projection_checkpoints` — mesmo conteúdo do standings da Task 7, em `team-service/database/migrations/2026_11_29_000002_create_projection_checkpoints.php` e `match-service/database/migrations/2026_11_29_000002_create_projection_checkpoints.php`.

`drop_snapshots` — mesmo conteúdo em `team-service/database/migrations/2026_11_29_000003_drop_snapshots.php` e `match-service/database/migrations/2026_11_29_000003_drop_snapshots.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('snapshots');
    }

    public function down(): void
    {
    }
};
```

- [ ] **Step 4: Criar os adapters**

`team-service/app/Application/Team/TeamProjection.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Team;

use App\Application\Team\Projectors\TeamProjector;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Projection\Projection;
use Illuminate\Support\Facades\DB;

final class TeamProjection implements Projection
{
    public function __construct(private readonly TeamProjector $projector) {}

    public function apply(EventEnvelope $event): void
    {
        $this->projector->project([$event]);
    }

    public function reset(): void
    {
        DB::table('players')->delete();
        DB::table('teams')->delete();
    }
}
```

`match-service/app/Application/Match/MatchProjection.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match;

use App\Application\Match\Projectors\MatchProjector;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Projection\Projection;
use Illuminate\Support\Facades\DB;

final class MatchProjection implements Projection
{
    public function __construct(private readonly MatchProjector $projector) {}

    public function apply(EventEnvelope $event): void
    {
        $this->projector->project([$event]);
    }

    public function reset(): void
    {
        DB::table('match_goals')->delete();
        DB::table('matches')->delete();
    }
}
```

- [ ] **Step 5: Criar os comandos**

`team-service/app/Console/Commands/RebuildTeamProjectionCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Team\Projectors\TeamProjector;
use App\Application\Team\TeamProjection;
use Futsal\EventSourcing\Console\RebuildProjectionCommand;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\LocalEventStoreSource;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;

final class RebuildTeamProjectionCommand extends RebuildProjectionCommand
{
    protected $signature = 'team:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói times e jogadores a partir do event store local';

    protected function projection(): TeamProjection
    {
        return new TeamProjection($this->laravel->make(TeamProjector::class));
    }

    protected function source(EventUpcasterRegistry $upcasters): EventSource
    {
        return new LocalEventStoreSource($upcasters);
    }

    protected function projectionName(): string
    {
        return 'teams';
    }
}
```

`match-service/app/Console/Commands/RebuildMatchProjectionCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Match\MatchProjection;
use App\Application\Match\Projectors\MatchProjector;
use Futsal\EventSourcing\Console\RebuildProjectionCommand;
use Futsal\EventSourcing\Projection\EventSource;
use Futsal\EventSourcing\Projection\LocalEventStoreSource;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;

final class RebuildMatchProjectionCommand extends RebuildProjectionCommand
{
    protected $signature = 'match:rebuild {--after=} {--batch=500}';

    protected $description = 'Reconstrói partidas a partir do event store local';

    protected function projection(): MatchProjection
    {
        return new MatchProjection($this->laravel->make(MatchProjector::class));
    }

    protected function source(EventUpcasterRegistry $upcasters): EventSource
    {
        return new LocalEventStoreSource($upcasters);
    }

    protected function projectionName(): string
    {
        return 'matches';
    }
}
```

- [ ] **Step 6: Rodar testes**

Run: `docker compose exec -T team-service php artisan test --filter=RebuildTeamProjectionTest` → PASS.
Run: `docker compose exec -T match-service php artisan test --filter=RebuildMatchProjectionTest` → PASS.
Run: `docker compose exec -T team-service php artisan test` → PASS.
Run: `docker compose exec -T match-service php artisan test` → PASS.

- [ ] **Step 7: Checkpoint**

Run: `git status --short`.

---

### Task 9: CI, Pint e PHPStan

**Files:**
- Create: `.github/workflows/ci.yml`
- Modify: `bff/composer.json`, `team-service/composer.json`, `match-service/composer.json`, `standings-service/composer.json`
- Modify: `packages/contracts/composer.json`, `packages/event-sourcing/composer.json`, `packages/observability/composer.json`
- Create: `phpstan.neon` em cada um dos 7 projetos (e `phpstan-baseline.neon` gerado)

**Interfaces:**
- Consumes: nada de tasks anteriores.
- Produces: comandos `composer lint`, `composer analyse`, `composer test` em todos os projetos.

- [ ] **Step 1: Adicionar dependências e scripts**

Em cada um dos 7 `composer.json`, adicionar em `require-dev`:

```json
"laravel/pint": "^1.27",
"phpstan/phpstan": "^2.1",
"larastan/larastan": "^3.0"
```

Em cada um dos 7 `composer.json`, adicionar em `scripts` (manter os existentes):

```json
"lint": "pint --test",
"analyse": "phpstan analyse --no-progress"
```

Para `test`: team-service, match-service e standings-service **já possuem** o script (`@php artisan config:clear` + `@php artisan test`) e devem mantê-lo; bff não possui, então recebe `"test": "@php artisan test"`. Nos 3 pacotes, criar `"test": "vendor/bin/phpunit"`.

Run: `composer update --no-interaction --prefer-dist` em cada projeto.
Expected: lockfiles atualizados sem conflitos de versão.

- [ ] **Step 2: Criar os arquivos de configuração**

Em cada app, `phpstan.neon`:

```neon
includes:
    - phpstan-baseline.neon
    - vendor/larastan/larastan/extension.neon

parameters:
    level: 5
    paths:
        - app
```

Em cada pacote, `phpstan.neon`:

```neon
includes:
    - phpstan-baseline.neon

parameters:
    level: 5
    paths:
        - src
```

- [ ] **Step 3: Gerar baselines**

Run (em cada projeto): `vendor/bin/phpstan analyse --generate-baseline --no-progress`
Expected: `phpstan-baseline.neon` criado em cada projeto; `vendor/bin/phpstan analyse` passa em seguida.

- [ ] **Step 4: Criar o workflow**

`.github/workflows/ci.yml`:

```yaml
name: CI

on:
  push:
    branches: [main]
  pull_request:

jobs:
  quality:
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        project:
          - packages/contracts
          - packages/event-sourcing
          - packages/observability
          - bff
          - team-service
          - match-service
          - standings-service
    defaults:
      run:
        working-directory: ${{ matrix.project }}
    services:
      postgres:
        image: postgres:17
        env:
          POSTGRES_DB: futsal_test_db
          POSTGRES_USER: futsal
          POSTGRES_PASSWORD: futsal
        ports:
          - 5432:5432
        options: >-
          --health-cmd=pg_isready
          --health-interval=10s
          --health-timeout=5s
          --health-retries=5
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.5'
          extensions: pdo_pgsql, json, mbstring
          tools: composer:v2
      - name: Install dependencies
        run: composer install --no-interaction --prefer-dist
      - name: Tests
        run: composer test
      - name: Pint
        run: composer lint
      - name: PHPStan
        run: composer analyse
```

Nota: os valores do serviço `postgres` acima foram copiados de `team-service/phpunit.xml` (`futsal_test_db`/`futsal`/`futsal` em `127.0.0.1:5432`); não alterar sem atualizar o `phpunit.xml` dos apps.

- [ ] **Step 5: Verificar localmente**

Run: `cd packages/event-sourcing && composer lint && composer analyse && composer test` → PASS.
Run: `docker compose exec -T team-service composer lint` e `docker compose exec -T team-service composer analyse` → PASS.

- [ ] **Step 6: Checkpoint**

Run: `git status --short` — confirmar 7 composer.json, 7 composer.lock, 14 arquivos neon e o workflow.

---

### Task 10: Limpeza do legado do BFF

**Files:**
- Delete: `bff/app/Http/Requests/TeamStoreRequest.php`, `TeamUpdateRequest.php`, `PlayersStoreRequest.php`, `PlayersUpdateRequest.php`, `TeamMatchStoreRequest.php`, `TeamMatchUpdateRequest.php`, `TeamClassificationStoreRequest.php`, `TeamClassificationUpdateRequest.php`
- Delete: `bff/app/Http/Resources/TeamResource.php`, `PlayerResource.php`, `TeamMatchResource.php`, `TeamClassificationResource.php`
- Delete: `bff/database/factories/TeamFactory.php`, `PlayersFactory.php`, `TeamMatchFactory.php`, `TeamClassificationFactory.php`
- Delete: `bff/database/migrations/2024_02_04_195656_create_players_table.php`, `2024_02_04_195730_create_teams_table.php`, `2024_02_04_213732_create_team_match_table.php`, `2024_02_04_215028_create_team_classification_table.php`, `2024_02_04_223930_add_column_to_players_table.php`, `2026_02_02_000001_add_soft_deletes_and_indexes.php`, `2026_11_06_000001_add_performance_indexes.php`

**Interfaces:**
- Consumes: nada.
- Produces: nenhuma; aliases read-only em `bff/routes/api.php` permanecem.

- [ ] **Step 1: Confirmar que não há referências**

Run (usar `grep`, não `rg`, que não está instalado):

```bash
grep -R -n -E 'TeamStoreRequest|TeamUpdateRequest|PlayersStoreRequest|PlayersUpdateRequest|TeamMatchStoreRequest|TeamMatchUpdateRequest|TeamClassificationStoreRequest|TeamClassificationUpdateRequest|TeamResource|PlayerResource|TeamMatchResource|TeamClassificationResource|TeamFactory|PlayersFactory|TeamMatchFactory|TeamClassificationFactory' bff/app bff/routes bff/tests bff/database/seeders
```

Expected: nenhum resultado fora dos próprios arquivos listing.

- [ ] **Step 2: Remover os 19 arquivos**

```bash
git rm bff/app/Http/Requests/{TeamStoreRequest,TeamUpdateRequest,PlayersStoreRequest,PlayersUpdateRequest,TeamMatchStoreRequest,TeamMatchUpdateRequest,TeamClassificationStoreRequest,TeamClassificationUpdateRequest}.php bff/app/Http/Resources/{TeamResource,PlayerResource,TeamMatchResource,TeamClassificationResource}.php bff/database/factories/{TeamFactory,PlayersFactory,TeamMatchFactory,TeamClassificationFactory}.php bff/database/migrations/{2024_02_04_195656_create_players_table,2024_02_04_195730_create_teams_table,2024_02_04_213732_create_team_match_table,2024_02_04_215028_create_team_classification_table,2024_02_04_223930_add_column_to_players_table,2026_02_02_000001_add_soft_deletes_and_indexes,2026_11_06_000001_add_performance_indexes}.php
```

- [ ] **Step 3: Verificar teste e schema**

Run: `docker compose exec -T bff php artisan test` → PASS.
Run: `docker compose exec -T bff php artisan migrate:fresh --force` em banco descartável (ou `futsal_test_db`) → PASS sem tabelas legadas.
Run: `cd bff && composer analyse` → PASS; se a baseline da Task 9 referenciar arquivos removidos, rodar `vendor/bin/phpstan analyse --generate-baseline --no-progress` novamente em `bff`.

- [ ] **Step 4: Checkpoint**

Run: `git status --short` — confirmar apenas exclusões no BFF.

---

### Task 11: Fail-fast de segredos e docs versionados

**Files:**
- Create: `packages/contracts/src/Internal/SecretGuard.php`
- Modify: `bff/app/Providers/AppServiceProvider.php`, `team-service/app/Providers/AppServiceProvider.php`, `match-service/app/Providers/AppServiceProvider.php`, `standings-service/app/Providers/AppServiceProvider.php`
- Modify: `.env.example` dos 4 projetos (comentário de rotação)
- Modify: `docker-compose.yml` (comentário nos defaults)
- Stage: `docs/superpowers/specs/2026-11-29-futsal-hardening-design.md` e o plano atual

**Interfaces:**
- Consumes: nada.
- Produces: `SecretGuard::assertNotDefault(string $value, string $default, string $name): void`.

- [ ] **Step 1: Escrever o teste que falha**

`packages/contracts/tests/SecretGuardTest.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts\Tests;

use Futsal\Contracts\Internal\SecretGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecretGuardTest extends TestCase
{
    public function test_accepts_configured_secret(): void
    {
        SecretGuard::assertNotDefault('a-random-secret', 'local-secret', 'INTERNAL_HMAC_SECRET');

        $this->assertTrue(true);
    }

    public function test_rejects_default_and_empty_secret(): void
    {
        foreach (['', 'local-secret'] as $value) {
            try {
                SecretGuard::assertNotDefault($value, 'local-secret', 'INTERNAL_HMAC_SECRET');
                $this->fail('Expected RuntimeException');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('INTERNAL_HMAC_SECRET', $exception->getMessage());
            }
        }
    }
}
```

- [ ] **Step 2: Rodar e confirmar a falha**

Run: `cd packages/contracts && php vendor/bin/phpunit --filter SecretGuardTest`
Expected: FAIL — classe inexistente.

- [ ] **Step 3: Implementar o guard**

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts\Internal;

use RuntimeException;

final class SecretGuard
{
    public static function assertNotDefault(string $value, string $default, string $name): void
    {
        if ($value === '' || $value === $default) {
            throw new RuntimeException("{$name} must be configured with a non-default value outside local development");
        }
    }
}
```

- [ ] **Step 4: Aplicar nos providers**

Em cada um dos 4 `AppServiceProvider`, adicionar `use Futsal\Contracts\Internal\SecretGuard;` e, dentro de `register()`:

BFF (já usa `config('services.internal.secret')`):

```php
        $secret = (string) config('services.internal.secret');

        if ($this->app->isProduction()) {
            SecretGuard::assertNotDefault($secret, 'local-secret', 'INTERNAL_HMAC_SECRET');
            SecretGuard::assertNotDefault(
                (string) config('app.key'),
                'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'APP_KEY',
            );
        }

        $this->app->singleton(RequestSigner::class, fn () => new RequestSigner($secret));
```

Team/match/standings (usam `env('INTERNAL_HMAC_SECRET', 'local-secret')`):

```php
        $secret = (string) env('INTERNAL_HMAC_SECRET', 'local-secret');

        if ($this->app->isProduction()) {
            SecretGuard::assertNotDefault($secret, 'local-secret', 'INTERNAL_HMAC_SECRET');
            SecretGuard::assertNotDefault(
                (string) config('app.key'),
                'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'APP_KEY',
            );
        }

        $this->app->singleton(RequestSigner::class, fn () => new RequestSigner($secret));
```

- [ ] **Step 5: Documentar os defaults**

Em cada `.env.example`, acrescentar acima da linha `INTERNAL_HMAC_SECRET`:

```dotenv
# Apenas para desenvolvimento local. Em produção, use um segredo gerado e gerenciado à parte.
```

No `docker-compose.yml`, acrescentar comentário acima do bloco de variáveis de ambiente compartilhadas:

```yaml
      # Defaults abaixo são exclusivos do ambiente local; produção deve sobrescrever todos.
```

- [ ] **Step 6: Rodar testes e incluir docs no índice**

Run: `cd packages/contracts && php vendor/bin/phpunit --filter SecretGuardTest` → PASS.
Run: `docker compose exec -T bff php artisan test` → PASS (`APP_ENV=testing`, então o guard não dispara).
Run: `git add docs/` — inclusão dos artefatos de spec/plano no controle de versão (sem commit).

- [ ] **Step 7: Checkpoint final**

Run: `git status --short` e `git diff --stat`.
Expected: todas as mudanças das tasks 1–11 presentes; nenhum commit criado.

---

## Self-review (preenchido ao escrever o plano)

- **Cobertura do spec:** item 1 → Tasks 1–2; item 2 → Tasks 3–4; item 3 → Task 5; item 4 → Tasks 6–8; item 5 → Tasks 9–11. Nenhum requisito do spec ficou sem task.
- **Desvio documentado:** os testes de claim da outbox ficam em `team-service/tests` (Task 3) em vez de `packages/event-sourcing/tests`, porque `report()` e o binding `db` exigem um app Laravel; o pacote não tem esse bootstrap. A lógica testada continua no pacote.
- **Consistência de nomes:** `EventUpcasterRegistry`, `ProjectionRebuilder`, `OutboxReplay`, `SecretGuard` e `RetryOnConcurrency` usam os mesmos nomes em todas as tasks. `ProjectionRebuilder` recebe apenas source, projection e nome; o registry fica no `EventSource` e no comando base.
