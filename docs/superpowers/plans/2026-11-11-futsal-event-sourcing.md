# Futsal API Event Sourcing — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Transformar o monólito Laravel em um monorepo com BFF fino, três serviços event-sourced (`team-service`, `match-service`, `standings-service`) e comunicação SNS → SQS.

**Architecture:** Cada serviço de escrita mantém um event store append-only (`domain_events`), publica eventos via transactional outbox para SNS e projeta read models reconstruíveis. `standings-service` consome eventos de partida e expõe classificação somente leitura. O BFF mantém Passport e encaminha chamadas internas assinadas.

**Tech Stack:** PHP 8.5, Laravel 13.40, PostgreSQL 17, Laravel Passport 13.10, PHPUnit 13.4, AWS SDK PHP 3, LocalStack, Docker Compose, Laravel Pint.

**Spec:** `docs/superpowers/specs/2026-11-11-futsal-event-sourcing-design.md`

## Global Constraints

- PHP `^8.5`; Laravel `^13.40`; PostgreSQL 17; Passport `^13.10`; PHPUnit `^13.4`; AWS SDK `^3.0`.
- Monorepo na raiz `futsal-api`: `bff/`, `team-service/`, `match-service/`, `standings-service/`, `packages/contracts/`, `packages/event-sourcing/`.
- `docker-compose.yml` e `README.md` ficam na raiz.
- Event store append-only; nunca update/delete em `domain_events`.
- Publicação sempre via outbox transacional; consumidores sempre idempotentes.
- Tópicos fixos: `futsal-team-events` e `futsal-match-events.fifo`.
- Filas fixas: `match-team-events`, `standings-match-events.fifo`.
- Nenhuma regra de domínio no BFF.
- Eventos no passado: `team.created`, `player.registered`, `match.scheduled`, `match.goal_scored`, `match.finished`, etc.
- Bancos locais: `bff_db`, `team_db`, `match_db`, `standings_db`, `futsal_test_db`.
- LocalStack em `http://localstack:4566`; credenciais locais `test`/`test`.
- Toda alteração começa por um teste que falha.
- Rodar `vendor/bin/pint --test` antes de cada commit.

---

## Phase 0 — Fundação do monorepo

### Task 1: Mover o app atual para `bff/`

**Files:**
- Move: `app/`, `artisan`, `bootstrap/`, `composer.json`, `composer.lock`, `config/`, `database/`, `docker/`, `Dockerfile`, `phpunit.xml`, `public/`, `routes/`, `storage/`, `tests/`, `.dockerignore`, `.editorconfig`, `.gitattributes`, `.styleci.yml`, `CHANGELOG.md`, `README.md`
- Move (não versionados): `.env`, `vendor/`
- Modify: `.gitignore`
- Create: `README.md` na raiz

**Interfaces:**
- Produces: app Laravel atual executando em `bff/` com `php artisan test` verde.

- [ ] **Step 1: Criar a pasta e mover os arquivos versionados**

```bash
mkdir -p bff
git mv app artisan bootstrap composer.json composer.lock config database docker Dockerfile phpunit.xml public routes storage tests .dockerignore .editorconfig .gitattributes .styleci.yml CHANGELOG.md README.md bff/
```

- [ ] **Step 2: Mover arquivos não versionados**

```bash
[ -f .env ] && mv .env bff/.env || true
[ -d vendor ] && mv vendor bff/vendor || true
```

- [ ] **Step 3: Atualizar o `.gitignore` da raiz**

```gitignore
/bff/vendor
/bff/.env
/bff/.env.backup
/bff/.env.production
/bff/.phpunit.cache
/bff/.phpunit.result.cache
/bff/public/storage
/bff/storage/*.key
auth.json
/.fleet
/.idea
/.vscode
**/vendor
**/.env
**/.phpunit.cache
**/.phpunit.result.cache
```

- [ ] **Step 4: Criar README temporário na raiz**

```markdown
# Futsal API

Monorepo com BFF e serviços de domínio event-sourced.
Consulte `docs/superpowers/specs/2026-11-11-futsal-event-sourcing-design.md`.
```

- [ ] **Step 5: Validar o app movido**

```bash
cd bff
composer install
php artisan test
```

Expected: a suíte atual passa.

- [ ] **Step 6: Commit**

```bash
git add .gitignore README.md bff
git commit -m "refactor: move laravel app into bff/"
```

---

### Task 2: Criar `packages/contracts`

**Files:**
- Create: `packages/contracts/composer.json`
- Create: `packages/contracts/phpunit.xml`
- Create: `packages/contracts/src/EventEnvelope.php`
- Create: `packages/contracts/src/EventType.php`
- Create: `packages/contracts/src/Topics.php`
- Create: `packages/contracts/src/Internal/RequestSigner.php`
- Create: `packages/contracts/tests/EventEnvelopeTest.php`
- Create: `packages/contracts/tests/RequestSignerTest.php`

**Interfaces:**
- Produces:
  - `Futsal\Contracts\EventEnvelope` (`eventId`, `eventType`, `eventVersion`, `aggregateType`, `aggregateId`, `aggregateVersion`, `payload`, `metadata`, `occurredAt`, `producer`, `toArray()`, `fromArray()`).
  - `Futsal\Contracts\EventType` com constantes de todos os eventos.
  - `Futsal\Contracts\Topics::TEAM_EVENTS` e `Topics::MATCH_EVENTS`.
  - `Futsal\Contracts\Internal\RequestSigner::sign(string $method, string $path, string $body, string $timestamp): string`.

- [ ] **Step 1: Criar `composer.json`**

```json
{
    "name": "futsal/contracts",
    "description": "Contratos de eventos e protocolo interno da Futsal API",
    "type": "library",
    "require": { "php": "^8.5" },
    "require-dev": { "phpunit/phpunit": "^13.4" },
    "autoload": { "psr-4": { "Futsal\\Contracts\\": "src/" } },
    "autoload-dev": { "psr-4": { "Futsal\\Contracts\\Tests\\": "tests/" } },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

- [ ] **Step 2: Escrever o teste do envelope**

`packages/contracts/tests/EventEnvelopeTest.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts\Tests;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use PHPUnit\Framework\TestCase;

final class EventEnvelopeTest extends TestCase
{
    public function test_round_trip(): void
    {
        $envelope = new EventEnvelope(
            eventId: '11111111-1111-4111-8111-111111111111',
            eventType: 'team.created',
            eventVersion: 1,
            aggregateType: 'team',
            aggregateId: '22222222-2222-4222-8222-222222222222',
            aggregateVersion: 1,
            payload: ['team_id' => '22222222-2222-4222-8222-222222222222', 'name' => 'Tigers'],
            metadata: ['correlation_id' => '33333333-3333-4333-8333-333333333333'],
            occurredAt: new DateTimeImmutable('2026-11-11T10:00:00+00:00'),
            producer: 'team-service',
        );

        $decoded = EventEnvelope::fromArray($envelope->toArray());

        $this->assertSame($envelope->toArray(), $decoded->toArray());
    }

    public function test_requires_all_envelope_fields(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        EventEnvelope::fromArray(['event_id' => 'only-id']);
    }
}
```

- [ ] **Step 3: Implementar `EventEnvelope`**

`packages/contracts/src/EventEnvelope.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class EventEnvelope
{
    public function __construct(
        public string $eventId,
        public string $eventType,
        public int $eventVersion,
        public string $aggregateType,
        public string $aggregateId,
        public int $aggregateVersion,
        public array $payload,
        public array $metadata,
        public DateTimeImmutable $occurredAt,
        public string $producer,
    ) {}

    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'event_type' => $this->eventType,
            'event_version' => $this->eventVersion,
            'aggregate_type' => $this->aggregateType,
            'aggregate_id' => $this->aggregateId,
            'aggregate_version' => $this->aggregateVersion,
            'payload' => $this->payload,
            'metadata' => $this->metadata,
            'occurred_at' => $this->occurredAt->format('Y-m-d\TH:i:s.uP'),
            'producer' => $this->producer,
        ];
    }

    public static function fromArray(array $data): self
    {
        foreach (['event_id', 'event_type', 'event_version', 'aggregate_type', 'aggregate_id', 'aggregate_version', 'payload', 'metadata', 'occurred_at', 'producer'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing envelope field: {$field}");
            }
        }

        return new self(
            eventId: (string) $data['event_id'],
            eventType: (string) $data['event_type'],
            eventVersion: (int) $data['event_version'],
            aggregateType: (string) $data['aggregate_type'],
            aggregateId: (string) $data['aggregate_id'],
            aggregateVersion: (int) $data['aggregate_version'],
            payload: (array) $data['payload'],
            metadata: (array) $data['metadata'],
            occurredAt: new DateTimeImmutable((string) $data['occurred_at']),
            producer: (string) $data['producer'],
        );
    }
}
```

- [ ] **Step 4: Criar constantes**

`packages/contracts/src/EventType.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts;

final class EventType
{
    public const TEAM_CREATED = 'team.created';
    public const TEAM_UPDATED = 'team.updated';
    public const TEAM_DEACTIVATED = 'team.deactivated';
    public const PLAYER_REGISTERED = 'player.registered';
    public const PLAYER_TRANSFERRED = 'player.transferred';
    public const PLAYER_REMOVED = 'player.removed';
    public const MATCH_SCHEDULED = 'match.scheduled';
    public const MATCH_STARTED = 'match.started';
    public const MATCH_GOAL_SCORED = 'match.goal_scored';
    public const MATCH_FINISHED = 'match.finished';
    public const MATCH_CANCELLED = 'match.cancelled';
}
```

`packages/contracts/src/Topics.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts;

final class Topics
{
    public const TEAM_EVENTS = 'futsal-team-events';
    public const MATCH_EVENTS = 'futsal-match-events.fifo';
}
```

- [ ] **Step 5: Escrever e implementar `RequestSigner`**

`packages/contracts/tests/RequestSignerTest.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts\Tests;

use Futsal\Contracts\Internal\RequestSigner;
use PHPUnit\Framework\TestCase;

final class RequestSignerTest extends TestCase
{
    public function test_sign_is_deterministic(): void
    {
        $signer = new RequestSigner('secret');

        $this->assertSame(
            hash_hmac('sha256', "POST\n/matches\n{\"a\":1}\n1700000000", 'secret'),
            $signer->sign('POST', '/matches', '{"a":1}', '1700000000'),
        );
    }
}
```

`packages/contracts/src/Internal/RequestSigner.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\Contracts\Internal;

final readonly class RequestSigner
{
    public function __construct(private string $secret) {}

    public function sign(string $method, string $path, string $body, string $timestamp): string
    {
        return hash_hmac(
            'sha256',
            implode("\n", [strtoupper($method), $path, $body, $timestamp]),
            $this->secret,
        );
    }
}
```

- [ ] **Step 6: Rodar os testes**

```bash
cd packages/contracts
composer install
vendor/bin/phpunit
```

Expected: 3 tests PASS.

- [ ] **Step 7: Commit**

```bash
git add packages/contracts
git commit -m "feat(contracts): add event envelope and internal request signer"
```

---

### Task 3: Criar `packages/event-sourcing`

**Files:**
- Create: `packages/event-sourcing/composer.json`
- Create: `packages/event-sourcing/src/DomainEvent.php`
- Create: `packages/event-sourcing/src/AggregateRoot.php`
- Create: `packages/event-sourcing/src/Exceptions/ConcurrencyException.php`
- Create: `packages/event-sourcing/src/Store/EventStore.php`
- Create: `packages/event-sourcing/src/Store/PostgresEventStore.php`
- Create: `packages/event-sourcing/src/Outbox/OutboxRecorder.php`
- Create: `packages/event-sourcing/src/Outbox/OutboxRelay.php`
- Create: `packages/event-sourcing/src/Publisher/EventPublisher.php`
- Create: `packages/event-sourcing/src/Publisher/SnsPublisher.php`
- Create: `packages/event-sourcing/src/Repository/AggregateRepository.php`
- Create: `packages/event-sourcing/src/Consumer/DomainEventHandler.php`
- Create: `packages/event-sourcing/src/Consumer/SqsEventConsumer.php`
- Create: `packages/event-sourcing/tests/AggregateRootTest.php`

**Interfaces:**
- Consumes: `Futsal\Contracts\EventEnvelope`.
- Produces:
  - `DomainEvent(string $eventType, array $payload, array $metadata = [])`.
  - `AggregateRoot` com `aggregateId()`, `aggregateType()`, `version()`, `pendingEvents()`, `replay()`, `clearPendingEvents()`.
  - `EventStore::load()` e `EventStore::append()`.
  - `AggregateRepository::save(AggregateRoot $aggregate, string $topic, ?callable $withinTransaction = null): void`.
  - `EventPublisher::publish(string $topicArn, EventEnvelope $envelope): void`.
  - `OutboxRelay::relay(int $limit = 100): int`.
  - `DomainEventHandler::handle(EventEnvelope $event): void`.
  - `SqsEventConsumer::consume(string $queueUrl, DomainEventHandler $handler, int $maxMessages = 10): int`.

- [ ] **Step 1: Criar `composer.json`**

```json
{
    "name": "futsal/event-sourcing",
    "description": "Event store, outbox e mensageria para os serviços da Futsal API",
    "type": "library",
    "require": {
        "php": "^8.5",
        "futsal/contracts": "@dev",
        "illuminate/database": "^13.0",
        "illuminate/support": "^13.0",
        "aws/aws-sdk-php": "^3.0"
    },
    "require-dev": {
        "phpunit/phpunit": "^13.4"
    },
    "repositories": [
        { "type": "path", "url": "../contracts", "options": { "symlink": true } }
    ],
    "autoload": { "psr-4": { "Futsal\\EventSourcing\\": "src/" } },
    "autoload-dev": { "psr-4": { "Futsal\\EventSourcing\\Tests\\": "tests/" } },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

- [ ] **Step 2: Escrever o teste do agregado**

`packages/event-sourcing/tests/AggregateRootTest.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests;

use Futsal\EventSourcing\AggregateRoot;
use Futsal\EventSourcing\DomainEvent;
use PHPUnit\Framework\TestCase;

final class AggregateRootTest extends TestCase
{
    public function test_records_events_and_increments_version(): void
    {
        $aggregate = FakeAggregate::create('a1');

        $this->assertSame(1, $aggregate->version());
        $this->assertCount(1, $aggregate->pendingEvents());
        $this->assertSame('fake.created', $aggregate->pendingEvents()[0]->eventType);
    }

    public function test_replays_events_without_pending(): void
    {
        $aggregate = FakeAggregate::reconstitute([
            new DomainEvent('fake.created', ['id' => 'a1', 'name' => 'First']),
            new DomainEvent('fake.renamed', ['name' => 'Second']),
        ]);

        $this->assertSame('Second', $aggregate->name());
        $this->assertSame(2, $aggregate->version());
        $this->assertSame([], $aggregate->pendingEvents());
    }
}

final class FakeAggregate extends AggregateRoot
{
    private string $id = '';
    private string $name = '';

    public static function create(string $id): self
    {
        $aggregate = new self();
        $aggregate->record(new DomainEvent('fake.created', ['id' => $id, 'name' => 'First']));

        return $aggregate;
    }

    public static function reconstitute(array $events): self
    {
        $aggregate = new self();
        $aggregate->replay($events);

        return $aggregate;
    }

    public function aggregateId(): string { return $this->id; }

    public function aggregateType(): string { return 'fake'; }

    public function name(): string { return $this->name; }

    protected function apply(DomainEvent $event): void
    {
        if ($event->eventType === 'fake.created') {
            $this->id = $event->payload['id'];
            $this->name = $event->payload['name'];
        }

        if ($event->eventType === 'fake.renamed') {
            $this->name = $event->payload['name'];
        }
    }
}
```

- [ ] **Step 3: Implementar `DomainEvent` e `AggregateRoot`**

`packages/event-sourcing/src/DomainEvent.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing;

final readonly class DomainEvent
{
    public function __construct(
        public string $eventType,
        public array $payload,
        public array $metadata = [],
    ) {}
}
```

`packages/event-sourcing/src/AggregateRoot.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing;

abstract class AggregateRoot
{
    protected int $version = 0;

    /** @var DomainEvent[] */
    private array $pendingEvents = [];

    abstract public function aggregateId(): string;

    abstract public function aggregateType(): string;

    abstract protected function apply(DomainEvent $event): void;

    public function version(): int { return $this->version; }

    /** @return DomainEvent[] */
    public function pendingEvents(): array { return $this->pendingEvents; }

    /** @param DomainEvent[] $events */
    public function replay(array $events): void
    {
        foreach ($events as $event) {
            $this->apply($event);
            $this->version++;
        }
    }

    protected function record(DomainEvent $event): void
    {
        $this->apply($event);
        $this->version++;
        $this->pendingEvents[] = $event;
    }

    public function clearPendingEvents(): void { $this->pendingEvents = []; }
}
```

- [ ] **Step 4: Implementar event store em PostgreSQL**

`packages/event-sourcing/src/Exceptions/ConcurrencyException.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Exceptions;

use RuntimeException;

final class ConcurrencyException extends RuntimeException {}
```

`packages/event-sourcing/src/Store/EventStore.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Store;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\DomainEvent;

interface EventStore
{
    /** @return EventEnvelope[] */
    public function load(string $aggregateType, string $aggregateId): array;

    /** @param DomainEvent[] $events @return EventEnvelope[] */
    public function append(
        string $aggregateType,
        string $aggregateId,
        int $expectedVersion,
        array $events,
        string $producer,
        array $metadata = [],
    ): array;
}
```

`packages/event-sourcing/src/Store/PostgresEventStore.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Store;

use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\DomainEvent;
use Futsal\EventSourcing\Exceptions\ConcurrencyException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PostgresEventStore implements EventStore
{
    public function load(string $aggregateType, string $aggregateId): array
    {
        return DB::table('domain_events')
            ->where('aggregate_type', $aggregateType)
            ->where('aggregate_id', $aggregateId)
            ->orderBy('aggregate_version')
            ->get()
            ->map(fn ($row): EventEnvelope => new EventEnvelope(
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
            ))
            ->all();
    }

    public function append(
        string $aggregateType,
        string $aggregateId,
        int $expectedVersion,
        array $events,
        string $producer,
        array $metadata = [],
    ): array {
        $envelopes = [];
        $occurredAt = new DateTimeImmutable();

        foreach ($events as $index => $event) {
            $version = $expectedVersion + $index + 1;
            $eventId = (string) Str::uuid();
            $envelope = new EventEnvelope(
                eventId: $eventId,
                eventType: $event->eventType,
                eventVersion: 1,
                aggregateType: $aggregateType,
                aggregateId: $aggregateId,
                aggregateVersion: $version,
                payload: $event->payload,
                metadata: array_merge($metadata, $event->metadata),
                occurredAt: $occurredAt,
                producer: $producer,
            );

            try {
                DB::table('domain_events')->insert([
                    'id' => $eventId,
                    'aggregate_type' => $aggregateType,
                    'aggregate_id' => $aggregateId,
                    'aggregate_version' => $version,
                    'event_type' => $event->eventType,
                    'event_version' => 1,
                    'payload' => json_encode($event->payload, JSON_THROW_ON_ERROR),
                    'metadata' => json_encode($envelope->metadata, JSON_THROW_ON_ERROR),
                    'occurred_at' => $occurredAt->format('Y-m-d H:i:sP'),
                    'producer' => $producer,
                ]);
            } catch (QueryException $exception) {
                if (($exception->errorInfo[0] ?? null) === '23505') {
                    throw new ConcurrencyException('Aggregate version conflict', 0, $exception);
                }

                throw $exception;
            }

            $envelopes[] = $envelope;
        }

        return $envelopes;
    }
}
```

- [ ] **Step 5: Implementar outbox e repositório**

`packages/event-sourcing/src/Outbox/OutboxRecorder.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Outbox;

use Futsal\Contracts\EventEnvelope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OutboxRecorder
{
    public function record(string $topic, EventEnvelope $event): void
    {
        DB::table('outbox_events')->insert([
            'id' => (string) Str::uuid(),
            'event_id' => $event->eventId,
            'topic' => $topic,
            'payload' => json_encode($event->toArray(), JSON_THROW_ON_ERROR),
            'headers' => json_encode([
                'eventType' => $event->eventType,
                'aggregateType' => $event->aggregateType,
                'aggregateId' => $event->aggregateId,
                'eventVersion' => $event->eventVersion,
            ], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
```

`packages/event-sourcing/src/Repository/AggregateRepository.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Repository;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\AggregateRoot;
use Futsal\EventSourcing\Outbox\OutboxRecorder;
use Futsal\EventSourcing\Store\EventStore;
use Illuminate\Support\Facades\DB;

final class AggregateRepository
{
    public function __construct(
        private readonly EventStore $store,
        private readonly OutboxRecorder $outbox,
        private readonly string $producer,
    ) {}

    /** @param callable(EventEnvelope[]): void|null $withinTransaction */
    public function save(AggregateRoot $aggregate, string $topic, ?callable $withinTransaction = null): void
    {
        $events = $aggregate->pendingEvents();

        if ($events === []) {
            return;
        }

        $expectedVersion = $aggregate->version() - count($events);

        DB::transaction(function () use ($aggregate, $topic, $events, $expectedVersion, $withinTransaction): void {
            $envelopes = $this->store->append(
                $aggregate->aggregateType(),
                $aggregate->aggregateId(),
                $expectedVersion,
                $events,
                $this->producer,
            );

            foreach ($envelopes as $envelope) {
                $this->outbox->record($topic, $envelope);
            }

            if ($withinTransaction !== null) {
                $withinTransaction($envelopes);
            }
        });

        $aggregate->clearPendingEvents();
    }
}
```

- [ ] **Step 6: Implementar publisher, relay e consumer**

`packages/event-sourcing/src/Publisher/EventPublisher.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Publisher;

use Futsal\Contracts\EventEnvelope;

interface EventPublisher
{
    public function publish(string $topicArn, EventEnvelope $envelope): void;
}
```

`packages/event-sourcing/src/Publisher/SnsPublisher.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Publisher;

use Aws\Sns\SnsClient;
use Futsal\Contracts\EventEnvelope;

final class SnsPublisher implements EventPublisher
{
    public function __construct(private readonly SnsClient $sns) {}

    public function publish(string $topicArn, EventEnvelope $envelope): void
    {
        $arguments = [
            'TopicArn' => $topicArn,
            'Message' => json_encode($envelope->toArray(), JSON_THROW_ON_ERROR),
            'MessageAttributes' => [
                'eventType' => ['DataType' => 'String', 'StringValue' => $envelope->eventType],
                'aggregateType' => ['DataType' => 'String', 'StringValue' => $envelope->aggregateType],
                'aggregateId' => ['DataType' => 'String', 'StringValue' => $envelope->aggregateId],
            ],
        ];

        if (str_ends_with($topicArn, '.fifo')) {
            $arguments['MessageGroupId'] = $envelope->aggregateId;
            $arguments['MessageDeduplicationId'] = $envelope->eventId;
        }

        $this->sns->publish($arguments);
    }
}
```

`packages/event-sourcing/src/Outbox/OutboxRelay.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Outbox;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Publisher\EventPublisher;
use Illuminate\Support\Facades\DB;
use Throwable;

final class OutboxRelay
{
    public function __construct(private readonly EventPublisher $publisher) {}

    public function relay(int $limit = 100): int
    {
        $published = 0;

        $rows = DB::table('outbox_events')
            ->where('status', 'pending')
            ->where('available_at', '<=', now())
            ->orderBy('available_at')
            ->limit($limit)
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            try {
                $envelope = EventEnvelope::fromArray(
                    json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)
                );

                $this->publisher->publish((string) $row->topic, $envelope);

                DB::table('outbox_events')->where('id', $row->id)->update([
                    'status' => 'published',
                    'published_at' => now(),
                    'updated_at' => now(),
                ]);

                $published++;
            } catch (Throwable $exception) {
                $attempts = (int) $row->attempts + 1;

                DB::table('outbox_events')->where('id', $row->id)->update([
                    'attempts' => $attempts,
                    'status' => $attempts >= 10 ? 'failed' : 'pending',
                    'available_at' => now()->addSeconds(min(60, 2 ** $attempts)),
                    'updated_at' => now(),
                ]);

                report($exception);
            }
        }

        return $published;
    }
}
```

`packages/event-sourcing/src/Consumer/DomainEventHandler.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Consumer;

use Futsal\Contracts\EventEnvelope;

interface DomainEventHandler
{
    public function handle(EventEnvelope $event): void;
}
```

`packages/event-sourcing/src/Consumer/SqsEventConsumer.php`:

```php
<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Consumer;

use Aws\Sqs\SqsClient;
use Futsal\Contracts\EventEnvelope;
use Psr\Log\LoggerInterface;
use Throwable;

final class SqsEventConsumer
{
    public function __construct(
        private readonly SqsClient $sqs,
        private readonly LoggerInterface $logger,
    ) {}

    public function consume(string $queueUrl, DomainEventHandler $handler, int $maxMessages = 10): int
    {
        $result = $this->sqs->receiveMessage([
            'QueueUrl' => $queueUrl,
            'MaxNumberOfMessages' => $maxMessages,
            'WaitTimeSeconds' => 20,
            'VisibilityTimeout' => 60,
        ]);

        $processed = 0;

        foreach ($result->get('Messages') ?? [] as $message) {
            try {
                $payload = json_decode((string) $message['Body'], true, 512, JSON_THROW_ON_ERROR);
                $handler->handle(EventEnvelope::fromArray($payload));

                $this->sqs->deleteMessage([
                    'QueueUrl' => $queueUrl,
                    'ReceiptHandle' => $message['ReceiptHandle'],
                ]);

                $processed++;
            } catch (Throwable $exception) {
                $this->logger->error('Domain event processing failed', [
                    'queue' => $queueUrl,
                    'message_id' => $message['MessageId'] ?? null,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $processed;
    }
}
```

- [ ] **Step 7: Rodar os testes**

```bash
cd packages/event-sourcing
composer install
vendor/bin/phpunit
```

Expected: 2 tests PASS.

- [ ] **Step 8: Commit**

```bash
git add packages/event-sourcing
git commit -m "feat(event-sourcing): add aggregate, event store, outbox and sqs consumer"
```

---

### Task 4: Docker Compose raiz, PostgreSQL multi-banco e LocalStack

**Files:**
- Create: `docker-compose.yml`
- Create: `docker/postgres/init.sql`
- Create: `infra/localstack/init.sh`

**Interfaces:**
- Produces:
  - PostgreSQL com `bff_db`, `team_db`, `match_db`, `standings_db`, `futsal_test_db`.
  - SNS topics `futsal-team-events` e `futsal-match-events.fifo`.
  - SQS queues `match-team-events` e `standings-match-events.fifo` + DLQs.

- [ ] **Step 1: Criar `docker/postgres/init.sql`**

```sql
SELECT 'CREATE DATABASE bff_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'bff_db')\gexec

SELECT 'CREATE DATABASE team_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'team_db')\gexec

SELECT 'CREATE DATABASE match_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'match_db')\gexec

SELECT 'CREATE DATABASE standings_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'standings_db')\gexec

SELECT 'CREATE DATABASE futsal_test_db'
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'futsal_test_db')\gexec
```

- [ ] **Step 2: Criar `infra/localstack/init.sh`**

```bash
#!/usr/bin/env bash
set -euo pipefail

TOPIC_TEAM=$(awslocal sns create-topic --name futsal-team-events --query TopicArn --output text)
TOPIC_MATCH=$(awslocal sns create-topic --name futsal-match-events.fifo --attributes FifoTopic=true --query TopicArn --output text)

queue_url() {
  local name="$1"
  local fifo="${2:-false}"
  local attrs=""
  if [ "$fifo" = "true" ]; then
    attrs="--attributes FifoQueue=true"
  fi
  awslocal sqs create-queue --queue-name "$name" $attrs --query QueueUrl --output text
}

queue_arn() {
  awslocal sqs get-queue-attributes \
    --queue-url "$1" \
    --attribute-names QueueArn \
    --query Attributes.QueueArn \
    --output text
}

DLQ_STANDINGS=$(queue_url standings-match-events-dlq.fifo true)
DLQ_MATCH=$(queue_url match-team-events-dlq false)
QUEUE_STANDINGS=$(queue_url standings-match-events.fifo true)
QUEUE_MATCH=$(queue_url match-team-events false)

DLQ_STANDINGS_ARN=$(queue_arn "$DLQ_STANDINGS")
DLQ_MATCH_ARN=$(queue_arn "$DLQ_MATCH")

awslocal sqs set-queue-attributes --queue-url "$QUEUE_STANDINGS" \
  --attributes "{\"RedrivePolicy\":\"{\\\"deadLetterTargetArn\\\":\\\"$DLQ_STANDINGS_ARN\\\",\\\"maxReceiveCount\\\":\\\"5\\\"}\"}"

awslocal sqs set-queue-attributes --queue-url "$QUEUE_MATCH" \
  --attributes "{\"RedrivePolicy\":\"{\\\"deadLetterTargetArn\\\":\\\"$DLQ_MATCH_ARN\\\",\\\"maxReceiveCount\\\":\\\"5\\\"}\"}"

STANDINGS_ARN=$(queue_arn "$QUEUE_STANDINGS")
MATCH_ARN=$(queue_arn "$QUEUE_MATCH")

awslocal sns subscribe \
  --topic-arn "$TOPIC_MATCH" \
  --protocol sqs \
  --notification-endpoint "$STANDINGS_ARN" \
  --attributes '{"RawMessageDelivery":"true","FilterPolicy":"{\"eventType\":[\"match.finished\",\"match.cancelled\"]}"}'

awslocal sns subscribe \
  --topic-arn "$TOPIC_TEAM" \
  --protocol sqs \
  --notification-endpoint "$MATCH_ARN" \
  --attributes '{"RawMessageDelivery":"true","FilterPolicy":"{\"eventType\":[\"team.created\",\"team.updated\",\"team.deactivated\",\"player.registered\",\"player.transferred\",\"player.removed\"]}"}'
```

- [ ] **Step 3: Criar `docker-compose.yml` inicial**

```yaml
services:
  postgres:
    image: postgres:17
    container_name: futsal-postgres
    environment:
      POSTGRES_DB: bff_db
      POSTGRES_USER: futsal
      POSTGRES_PASSWORD: futsal
    ports:
      - "5432:5432"
    volumes:
      - postgres_data:/var/lib/postgresql/data
      - ./docker/postgres/init.sql:/docker-entrypoint-initdb.d/01-init.sql:ro
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U futsal -d bff_db"]
      interval: 5s
      timeout: 5s
      retries: 10

  localstack:
    image: localstack/localstack:3
    container_name: futsal-localstack
    environment:
      SERVICES: sns,sqs
      AWS_DEFAULT_REGION: us-east-1
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
    ports:
      - "4566:4566"
    volumes:
      - ./infra/localstack/init.sh:/etc/localstack/init/ready.d/init.sh:ro
      - localstack_data:/var/lib/localstack
    healthcheck:
      test: ["CMD", "curl", "-f", "http://localhost:4566/_localstack/health"]
      interval: 5s
      timeout: 5s
      retries: 10

volumes:
  postgres_data:
    name: futsal_event_sourcing_postgres_data
  localstack_data:
    name: futsal_event_sourcing_localstack_data
```

- [ ] **Step 4: Subir e validar**

```bash
chmod +x infra/localstack/init.sh
docker compose up -d postgres localstack
sleep 5
docker compose exec localstack awslocal sns list-topics
docker compose exec localstack awslocal sqs list-queues
docker compose exec postgres psql -U futsal -d bff_db -c '\l'
```

Expected: tópicos, filas e bancos listados.

- [ ] **Step 5: Commit**

```bash
git add docker-compose.yml docker/postgres/init.sql infra/localstack/init.sh
git commit -m "chore(infra): add postgres multi-db and localstack sns/sqs"
```

---

## Phase 1 — `team-service`

### Task 5: Scaffold do `team-service` e migrations

**Files:**
- Create: `team-service/` (projeto Laravel)
- Create: `team-service/database/migrations/2026_11_11_000001_create_event_sourcing_tables.php`
- Create: `team-service/database/migrations/2026_11_11_000002_create_team_read_models.php`
- Create: `team-service/app/Providers/EventSourcingServiceProvider.php`
- Modify: `team-service/.env.example`
- Modify: `team-service/bootstrap/providers.php`

**Interfaces:**
- Produces: serviço Laravel com event store, outbox, inbox, snapshots e read models `teams`/`players`.

- [ ] **Step 1: Criar o projeto**

```bash
composer create-project laravel/laravel:^13.0 team-service
```

Se a resolução falhar:

```bash
composer create-project laravel/laravel team-service "13.40.*"
```

- [ ] **Step 2: Adicionar dependências locais**

```bash
cd team-service
composer config repositories.contracts path ../packages/contracts
composer config repositories.event-sourcing path ../packages/event-sourcing
composer require futsal/contracts:@dev futsal/event-sourcing:@dev aws/aws-sdk-php:^3.0
```

- [ ] **Step 3: Criar migration do event sourcing**

```bash
php artisan make:migration create_event_sourcing_tables
```

Conteúdo:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_events', function (Blueprint $table): void {
            $table->bigIncrements('global_position');
            $table->uuid('id')->primary();
            $table->string('aggregate_type');
            $table->uuid('aggregate_id');
            $table->unsignedInteger('aggregate_version');
            $table->string('event_type');
            $table->unsignedInteger('event_version')->default(1);
            $table->jsonb('payload');
            $table->jsonb('metadata')->default('{}');
            $table->string('producer');
            $table->timestampTz('occurred_at');
            $table->timestampTz('recorded_at')->useCurrent();

            $table->unique(['aggregate_id', 'aggregate_version']);
            $table->index(['aggregate_type', 'aggregate_id', 'aggregate_version']);
        });

        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id');
            $table->string('topic');
            $table->jsonb('payload');
            $table->jsonb('headers')->default('{}');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at')->useCurrent();
            $table->timestampTz('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at']);
        });

        Schema::create('processed_events', function (Blueprint $table): void {
            $table->string('consumer');
            $table->uuid('event_id');
            $table->timestampTz('processed_at')->useCurrent();

            $table->primary(['consumer', 'event_id']);
        });

        Schema::create('snapshots', function (Blueprint $table): void {
            $table->string('aggregate_type');
            $table->uuid('aggregate_id');
            $table->unsignedInteger('aggregate_version');
            $table->jsonb('state');
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['aggregate_type', 'aggregate_id', 'aggregate_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('snapshots');
        Schema::dropIfExists('processed_events');
        Schema::dropIfExists('outbox_events');
        Schema::dropIfExists('domain_events');
    }
};
```

- [ ] **Step 4: Criar migration dos read models**

```bash
php artisan make:migration create_team_read_models
```

Conteúdo:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('players', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->string('name');
            $table->unsignedInteger('jersey_number');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->foreign('team_id')->references('id')->on('teams');
            $table->index(['team_id', 'jersey_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('players');
        Schema::dropIfExists('teams');
    }
};
```

- [ ] **Step 5: Configurar `.env.example`**

```dotenv
APP_NAME=team-service
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=team_db
DB_USERNAME=futsal
DB_PASSWORD=futsal

AWS_ACCESS_KEY_ID=test
AWS_SECRET_ACCESS_KEY=test
AWS_DEFAULT_REGION=us-east-1
AWS_ENDPOINT_URL=http://localstack:4566

TEAM_EVENTS_TOPIC_ARN=arn:aws:sns:us-east-1:000000000000:futsal-team-events
INTERNAL_HMAC_SECRET=local-secret
```

- [ ] **Step 6: Criar `EventSourcingServiceProvider`**

`team-service/app/Providers/EventSourcingServiceProvider.php`:

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;
use Futsal\EventSourcing\Outbox\OutboxRecorder;
use Futsal\EventSourcing\Outbox\OutboxRelay;
use Futsal\EventSourcing\Publisher\EventPublisher;
use Futsal\EventSourcing\Publisher\SnsPublisher;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;
use Futsal\EventSourcing\Store\PostgresEventStore;
use Illuminate\Support\ServiceProvider;

final class EventSourcingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(EventStore::class, PostgresEventStore::class);
        $this->app->singleton(OutboxRecorder::class);

        $aws = [
            'version' => 'latest',
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'endpoint' => env('AWS_ENDPOINT_URL'),
            'credentials' => [
                'key' => env('AWS_ACCESS_KEY_ID', 'test'),
                'secret' => env('AWS_SECRET_ACCESS_KEY', 'test'),
            ],
        ];

        $this->app->singleton(SnsClient::class, fn () => new SnsClient($aws));
        $this->app->singleton(SqsClient::class, fn () => new SqsClient($aws));
        $this->app->singleton(EventPublisher::class, SnsPublisher::class);
        $this->app->singleton(OutboxRelay::class);

        $this->app->singleton(AggregateRepository::class, fn ($app) => new AggregateRepository(
            $app->make(EventStore::class),
            $app->make(OutboxRecorder::class),
            config('app.name', 'team-service'),
        ));
    }
}
```

Registrar em `team-service/bootstrap/providers.php`:

```php
<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\EventSourcingServiceProvider::class,
];
```

- [ ] **Step 7: Rodar migrations**

```bash
cd team-service
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh
```

- [ ] **Step 8: Commit**

```bash
git add team-service
git commit -m "feat(team-service): scaffold service with event store and read models"
```

---

### Task 6: Agregados `Team` e `Player` com TDD

**Files:**
- Create: `team-service/app/Domain/Team/Team.php`
- Create: `team-service/app/Domain/Team/Exceptions/TeamDomainException.php`
- Create: `team-service/app/Domain/Player/Player.php`
- Create: `team-service/app/Domain/Player/Exceptions/PlayerDomainException.php`
- Create: `team-service/tests/Unit/Domain/Team/TeamTest.php`
- Create: `team-service/tests/Unit/Domain/Player/PlayerTest.php`

**Interfaces:**
- Produces:
  - `Team::create()`, `Team::reconstitute()`, `Team::rename()`, `Team::deactivate()`, `Team::id()`, `Team::name()`, `Team::isActive()`.
  - `Player::register()`, `Player::reconstitute()`, `Player::transferTo()`, `Player::remove()`, `Player::id()`, `Player::teamId()`, `Player::isActive()`.

- [ ] **Step 1: Escrever os testes que falham**

`team-service/tests/Unit/Domain/Team/TeamTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Team;

use App\Domain\Team\Exceptions\TeamDomainException;
use App\Domain\Team\Team;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\DomainEvent;
use PHPUnit\Framework\TestCase;

final class TeamTest extends TestCase
{
    public function test_creates_team_and_records_event(): void
    {
        $team = Team::create('t1', 'Tigers');

        $this->assertSame('t1', $team->id());
        $this->assertSame('Tigers', $team->name());
        $this->assertTrue($team->isActive());
        $this->assertSame(EventType::TEAM_CREATED, $team->pendingEvents()[0]->eventType);
    }

    public function test_renames_team(): void
    {
        $team = Team::reconstitute([
            new DomainEvent(EventType::TEAM_CREATED, ['team_id' => 't1', 'name' => 'Tigers']),
        ]);

        $team->rename('Lions');

        $this->assertSame('Lions', $team->name());
        $this->assertSame(EventType::TEAM_UPDATED, $team->pendingEvents()[0]->eventType);
    }

    public function test_rejects_empty_name(): void
    {
        $team = Team::create('t1', 'Tigers');

        $this->expectException(TeamDomainException::class);
        $team->rename('   ');
    }

    public function test_deactivates_team(): void
    {
        $team = Team::reconstitute([
            new DomainEvent(EventType::TEAM_CREATED, ['team_id' => 't1', 'name' => 'Tigers']),
        ]);

        $team->deactivate();

        $this->assertFalse($team->isActive());
        $this->assertSame(EventType::TEAM_DEACTIVATED, $team->pendingEvents()[0]->eventType);
    }
}
```

`team-service/tests/Unit/Domain/Player/PlayerTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Player;

use App\Domain\Player\Exceptions\PlayerDomainException;
use App\Domain\Player\Player;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\DomainEvent;
use PHPUnit\Framework\TestCase;

final class PlayerTest extends TestCase
{
    public function test_registers_player(): void
    {
        $player = Player::register('p1', 't1', 'John', 10);

        $this->assertSame('p1', $player->id());
        $this->assertSame('t1', $player->teamId());
        $this->assertTrue($player->isActive());
        $this->assertSame(EventType::PLAYER_REGISTERED, $player->pendingEvents()[0]->eventType);
    }

    public function test_transfers_player(): void
    {
        $player = Player::reconstitute([
            new DomainEvent(EventType::PLAYER_REGISTERED, [
                'player_id' => 'p1', 'team_id' => 't1', 'name' => 'John', 'jersey_number' => 10,
            ]),
        ]);

        $player->transferTo('t2');

        $this->assertSame('t2', $player->teamId());
        $this->assertSame(EventType::PLAYER_TRANSFERRED, $player->pendingEvents()[0]->eventType);
    }

    public function test_removes_player(): void
    {
        $player = Player::reconstitute([
            new DomainEvent(EventType::PLAYER_REGISTERED, [
                'player_id' => 'p1', 'team_id' => 't1', 'name' => 'John', 'jersey_number' => 10,
            ]),
        ]);

        $player->remove();

        $this->assertFalse($player->isActive());
        $this->assertSame(EventType::PLAYER_REMOVED, $player->pendingEvents()[0]->eventType);
    }

    public function test_inactive_player_cannot_transfer(): void
    {
        $player = Player::reconstitute([
            new DomainEvent(EventType::PLAYER_REGISTERED, [
                'player_id' => 'p1', 'team_id' => 't1', 'name' => 'John', 'jersey_number' => 10,
            ]),
            new DomainEvent(EventType::PLAYER_REMOVED, ['player_id' => 'p1', 'team_id' => 't1']),
        ]);

        $this->expectException(PlayerDomainException::class);
        $player->transferTo('t2');
    }
}
```

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd team-service
php artisan test --filter=TeamTest
php artisan test --filter=PlayerTest
```

Expected: FAIL — classes não existem.

- [ ] **Step 3: Implementar `Team`**

`team-service/app/Domain/Team/Exceptions/TeamDomainException.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Team\Exceptions;

use DomainException;

final class TeamDomainException extends DomainException {}
```

`team-service/app/Domain/Team/Team.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Team;

use App\Domain\Team\Exceptions\TeamDomainException;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\AggregateRoot;
use Futsal\EventSourcing\DomainEvent;

final class Team extends AggregateRoot
{
    private string $id = '';
    private string $name = '';
    private bool $active = true;

    public static function create(string $id, string $name): self
    {
        $team = new self();
        $team->record(new DomainEvent(EventType::TEAM_CREATED, ['team_id' => $id, 'name' => $name]));

        return $team;
    }

    /** @param DomainEvent[] $events */
    public static function reconstitute(array $events): self
    {
        $team = new self();
        $team->replay($events);

        return $team;
    }

    public function aggregateId(): string { return $this->id; }

    public function aggregateType(): string { return 'team'; }

    public function id(): string { return $this->id; }

    public function name(): string { return $this->name; }

    public function isActive(): bool { return $this->active; }

    public function rename(string $name): void
    {
        if (! $this->active) {
            throw new TeamDomainException('Inactive team cannot be renamed');
        }

        if (trim($name) === '') {
            throw new TeamDomainException('Team name is required');
        }

        $this->record(new DomainEvent(EventType::TEAM_UPDATED, [
            'team_id' => $this->id,
            'name' => $name,
        ]));
    }

    public function deactivate(): void
    {
        if (! $this->active) {
            return;
        }

        $this->record(new DomainEvent(EventType::TEAM_DEACTIVATED, ['team_id' => $this->id]));
    }

    protected function apply(DomainEvent $event): void
    {
        switch ($event->eventType) {
            case EventType::TEAM_CREATED:
                $this->id = (string) $event->payload['team_id'];
                $this->name = (string) $event->payload['name'];
                $this->active = true;
                break;
            case EventType::TEAM_UPDATED:
                $this->name = (string) $event->payload['name'];
                break;
            case EventType::TEAM_DEACTIVATED:
                $this->active = false;
                break;
            default:
                throw new \LogicException('Unknown team event: '.$event->eventType);
        }
    }
}
```

- [ ] **Step 4: Implementar `Player`**

`team-service/app/Domain/Player/Exceptions/PlayerDomainException.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Player\Exceptions;

use DomainException;

final class PlayerDomainException extends DomainException {}
```

`team-service/app/Domain/Player/Player.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Player;

use App\Domain\Player\Exceptions\PlayerDomainException;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\AggregateRoot;
use Futsal\EventSourcing\DomainEvent;

final class Player extends AggregateRoot
{
    private string $id = '';
    private string $teamId = '';
    private string $name = '';
    private int $jerseyNumber = 0;
    private bool $active = true;

    public static function register(string $id, string $teamId, string $name, int $jerseyNumber): self
    {
        if (trim($name) === '') {
            throw new PlayerDomainException('Player name is required');
        }

        if ($jerseyNumber < 1 || $jerseyNumber > 99) {
            throw new PlayerDomainException('Jersey number must be between 1 and 99');
        }

        $player = new self();
        $player->record(new DomainEvent(EventType::PLAYER_REGISTERED, [
            'player_id' => $id,
            'team_id' => $teamId,
            'name' => $name,
            'jersey_number' => $jerseyNumber,
        ]));

        return $player;
    }

    /** @param DomainEvent[] $events */
    public static function reconstitute(array $events): self
    {
        $player = new self();
        $player->replay($events);

        return $player;
    }

    public function aggregateId(): string { return $this->id; }

    public function aggregateType(): string { return 'player'; }

    public function id(): string { return $this->id; }

    public function teamId(): string { return $this->teamId; }

    public function isActive(): bool { return $this->active; }

    public function transferTo(string $toTeamId): void
    {
        if (! $this->active) {
            throw new PlayerDomainException('Inactive player cannot be transferred');
        }

        if ($toTeamId === $this->teamId) {
            throw new PlayerDomainException('Player is already in this team');
        }

        $this->record(new DomainEvent(EventType::PLAYER_TRANSFERRED, [
            'player_id' => $this->id,
            'from_team_id' => $this->teamId,
            'to_team_id' => $toTeamId,
        ]));
    }

    public function remove(): void
    {
        if (! $this->active) {
            return;
        }

        $this->record(new DomainEvent(EventType::PLAYER_REMOVED, [
            'player_id' => $this->id,
            'team_id' => $this->teamId,
        ]));
    }

    protected function apply(DomainEvent $event): void
    {
        switch ($event->eventType) {
            case EventType::PLAYER_REGISTERED:
                $this->id = (string) $event->payload['player_id'];
                $this->teamId = (string) $event->payload['team_id'];
                $this->name = (string) $event->payload['name'];
                $this->jerseyNumber = (int) $event->payload['jersey_number'];
                $this->active = true;
                break;
            case EventType::PLAYER_TRANSFERRED:
                $this->teamId = (string) $event->payload['to_team_id'];
                break;
            case EventType::PLAYER_REMOVED:
                $this->active = false;
                break;
            default:
                throw new \LogicException('Unknown player event: '.$event->eventType);
        }
    }
}
```

- [ ] **Step 5: Rodar e ver passar**

```bash
cd team-service
php artisan test --filter=TeamTest
php artisan test --filter=PlayerTest
```

Expected: 8 tests PASS.

- [ ] **Step 6: Commit**

```bash
git add team-service/app/Domain team-service/tests/Unit/Domain
git commit -m "feat(team-service): add team and player aggregates"
```

---

### Task 7: Persistência, API HTTP e relay de outbox do `team-service`

**Files:**
- Create: `team-service/app/Application/Team/Projectors/TeamProjector.php`
- Create: `team-service/app/Application/Team/Handlers/CreateTeamHandler.php`
- Create: `team-service/app/Application/Team/Handlers/RenameTeamHandler.php`
- Create: `team-service/app/Application/Team/Handlers/DeactivateTeamHandler.php`
- Create: `team-service/app/Application/Player/Handlers/RegisterPlayerHandler.php`
- Create: `team-service/app/Application/Player/Handlers/TransferPlayerHandler.php`
- Create: `team-service/app/Application/Player/Handlers/RemovePlayerHandler.php`
- Create: `team-service/app/Http/Controllers/TeamController.php`
- Create: `team-service/app/Http/Controllers/PlayerController.php`
- Create: `team-service/app/Http/Requests/*.php`
- Create: `team-service/app/Console/Commands/RelayOutboxCommand.php`
- Modify: `team-service/routes/api.php`
- Modify: `team-service/bootstrap/app.php`
- Create: `team-service/tests/Feature/TeamApiTest.php`
- Create: `team-service/tests/Feature/PlayerApiTest.php`
- Create: `team-service/tests/Feature/OutboxRelayCommandTest.php`

**Interfaces:**
- Consumes: `AggregateRepository`, `EventStore`, `Team`, `Player`, `Topics::TEAM_EVENTS`.
- Produces:
  - `POST /teams`, `PUT /teams/{id}`, `DELETE /teams/{id}`, `GET /teams`, `GET /teams/{id}`.
  - `POST /teams/{id}/players`, `PUT /players/{id}/transfer`, `DELETE /players/{id}`.
  - `php artisan outbox:relay [--daemon]`.

- [ ] **Step 1: Escrever os testes de feature que falham**

`team-service/tests/Feature/TeamApiTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TeamApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_team_persists_event_outbox_and_read_model(): void
    {
        $response = $this->postJson('/teams', ['name' => 'Tigers']);

        $response->assertCreated()->assertJsonPath('name', 'Tigers');

        $teamId = $response->json('id');

        $this->assertDatabaseHas('teams', ['id' => $teamId, 'name' => 'Tigers']);
        $this->assertDatabaseHas('domain_events', [
            'aggregate_type' => 'team',
            'aggregate_id' => $teamId,
            'event_type' => 'team.created',
        ]);
        $this->assertDatabaseHas('outbox_events', ['status' => 'pending']);
    }

    public function test_renames_team(): void
    {
        $id = $this->postJson('/teams', ['name' => 'Tigers'])->json('id');

        $this->putJson("/teams/{$id}", ['name' => 'Lions'])
            ->assertOk()
            ->assertJsonPath('name', 'Lions');

        $this->assertDatabaseHas('teams', ['id' => $id, 'name' => 'Lions']);
    }
}
```

`team-service/tests/Feature/PlayerApiTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PlayerApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_registers_player_and_rejects_duplicate_jersey(): void
    {
        $teamId = $this->postJson('/teams', ['name' => 'Tigers'])->json('id');

        $this->postJson("/teams/{$teamId}/players", [
            'name' => 'John',
            'jersey_number' => 10,
        ])->assertCreated();

        $this->postJson("/teams/{$teamId}/players", [
            'name' => 'Doe',
            'jersey_number' => 10,
        ])->assertStatus(422);

        $this->assertDatabaseHas('players', ['team_id' => $teamId, 'jersey_number' => 10]);
    }
}
```

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd team-service
php artisan test --filter=TeamApiTest
```

Expected: FAIL — rota `/teams` não existe.

- [ ] **Step 3: Implementar `TeamProjector`**

`team-service/app/Application/Team/Projectors/TeamProjector.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Team\Projectors;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Support\Facades\DB;

final class TeamProjector
{
    /** @param EventEnvelope[] $events */
    public function project(array $events): void
    {
        foreach ($events as $event) {
            $this->projectOne($event);
        }
    }

    private function projectOne(EventEnvelope $event): void
    {
        switch ($event->eventType) {
            case EventType::TEAM_CREATED:
                DB::table('teams')->insert([
                    'id' => $event->payload['team_id'],
                    'name' => $event->payload['name'],
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                break;
            case EventType::TEAM_UPDATED:
                DB::table('teams')->where('id', $event->payload['team_id'])->update([
                    'name' => $event->payload['name'],
                    'updated_at' => now(),
                ]);
                break;
            case EventType::TEAM_DEACTIVATED:
                DB::table('teams')->where('id', $event->payload['team_id'])->update([
                    'active' => false,
                    'updated_at' => now(),
                ]);
                break;
            case EventType::PLAYER_REGISTERED:
                DB::table('players')->insert([
                    'id' => $event->payload['player_id'],
                    'team_id' => $event->payload['team_id'],
                    'name' => $event->payload['name'],
                    'jersey_number' => (int) $event->payload['jersey_number'],
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                break;
            case EventType::PLAYER_TRANSFERRED:
                DB::table('players')->where('id', $event->payload['player_id'])->update([
                    'team_id' => $event->payload['to_team_id'],
                    'updated_at' => now(),
                ]);
                break;
            case EventType::PLAYER_REMOVED:
                DB::table('players')->where('id', $event->payload['player_id'])->update([
                    'active' => false,
                    'updated_at' => now(),
                ]);
                break;
        }
    }
}
```

- [ ] **Step 4: Implementar handlers**

`team-service/app/Application/Team/Handlers/CreateTeamHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Team\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Team\Team;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Illuminate\Support\Str;

final class CreateTeamHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly TeamProjector $projector,
    ) {}

    public function handle(string $name): string
    {
        $id = (string) Str::uuid();
        $team = Team::create($id, $name);

        $this->repository->save(
            $team,
            Topics::TEAM_EVENTS,
            fn (array $events) => $this->projector->project($events),
        );

        return $id;
    }
}
```

`RenameTeamHandler.php` e `DeactivateTeamHandler.php` seguem o mesmo padrão: carregar com `EventStore::load('team', $id)`, reconstituir, chamar o método do agregado e salvar com o projector.

`RegisterPlayerHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Player\Handlers;

use App\Application\Team\Projectors\TeamProjector;
use App\Domain\Player\Exceptions\PlayerDomainException;
use App\Domain\Player\Player;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RegisterPlayerHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly TeamProjector $projector,
    ) {}

    public function handle(string $teamId, string $name, int $jerseyNumber): string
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

        $id = (string) Str::uuid();
        $player = Player::register($id, $teamId, $name, $jerseyNumber);

        $this->repository->save(
            $player,
            Topics::TEAM_EVENTS,
            fn (array $events) => $this->projector->project($events),
        );

        return $id;
    }
}
```

`TransferPlayerHandler.php` e `RemovePlayerHandler.php` seguem o mesmo padrão, validando o time de destino ativo quando aplicável.

- [ ] **Step 5: Implementar controllers, requests e rotas**

`team-service/routes/api.php`:

```php
<?php

use App\Http\Controllers\PlayerController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::get('/teams', [TeamController::class, 'index']);
Route::get('/teams/{id}', [TeamController::class, 'show']);
Route::post('/teams', [TeamController::class, 'store']);
Route::put('/teams/{id}', [TeamController::class, 'update']);
Route::delete('/teams/{id}', [TeamController::class, 'destroy']);

Route::post('/teams/{teamId}/players', [PlayerController::class, 'store']);
Route::put('/players/{id}/transfer', [PlayerController::class, 'transfer']);
Route::delete('/players/{id}', [PlayerController::class, 'destroy']);
```

`TeamController` deve retornar o read model após cada comando, usando `DB::table('teams')->where('id', $id)->first()`. `PlayerController` faz o mesmo com `players`. Requests validam `name`, `jersey_number` e `team_id`.

- [ ] **Step 6: Mapear `DomainException` para 422**

Em `team-service/bootstrap/app.php`:

```php
->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->render(function (DomainException $exception) {
        return response()->json(['message' => $exception->getMessage()], 422);
    });
})
```

- [ ] **Step 7: Implementar `RelayOutboxCommand`**

`team-service/app/Console/Commands/RelayOutboxCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Futsal\EventSourcing\Outbox\OutboxRelay;
use Illuminate\Console\Command;

final class RelayOutboxCommand extends Command
{
    protected $signature = 'outbox:relay {--daemon} {--limit=100}';

    protected $description = 'Publica eventos pendentes da outbox no SNS';

    public function handle(OutboxRelay $relay): int
    {
        do {
            $count = $relay->relay((int) $this->option('limit'));
            $this->info("Published {$count} events");

            if (! $this->option('daemon')) {
                break;
            }

            sleep(1);
        } while (true);

        return self::SUCCESS;
    }
}
```

- [ ] **Step 8: Testar o relay com publisher fake**

`team-service/tests/Feature/OutboxRelayCommandTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Publisher\EventPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OutboxRelayCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_relays_pending_outbox_to_publisher(): void
    {
        $this->postJson('/teams', ['name' => 'Tigers'])->assertCreated();

        $publisher = new class implements EventPublisher
        {
            public array $published = [];

            public function publish(string $topicArn, EventEnvelope $envelope): void
            {
                $this->published[] = [$topicArn, $envelope];
            }
        };

        $this->app->instance(EventPublisher::class, $publisher);

        $this->artisan('outbox:relay')->assertExitCode(0);

        $this->assertCount(1, $publisher->published);
        $this->assertDatabaseHas('outbox_events', ['status' => 'published']);
    }
}
```

- [ ] **Step 9: Rodar os testes**

```bash
cd team-service
php artisan test --filter=TeamApiTest
php artisan test --filter=PlayerApiTest
php artisan test --filter=OutboxRelayCommandTest
```

Expected: todos PASS.

- [ ] **Step 10: Commit**

```bash
git add team-service
git commit -m "feat(team-service): add handlers, projections, http api and outbox relay"
```

---

### Task 8: Autenticação interna, Dockerfile, API e worker do `team-service`

**Files:**
- Create: `team-service/app/Http/Middleware/VerifyInternalSignature.php`
- Create: `team-service/Dockerfile`
- Create: `team-service/docker/entrypoint.sh`
- Create: `team-service/docker/worker.sh`
- Modify: `team-service/bootstrap/app.php`
- Modify: `team-service/routes/api.php`
- Modify: `docker-compose.yml`

**Interfaces:**
- Consumes: headers `X-User-Id`, `X-Request-Id`, `X-Correlation-Id`, `X-Internal-Timestamp`, `X-Signature` e `Futsal\Contracts\Internal\RequestSigner`.
- Produces:
  - `team-service` (API) na porta interna `8001`.
  - `team-worker` sem porta HTTP, executando `outbox:relay --daemon` (o `team-service` publica, não consome SQS).

- [ ] **Step 1: Implementar o middleware**

`team-service/app/Http/Middleware/VerifyInternalSignature.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Futsal\Contracts\Internal\RequestSigner;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyInternalSignature
{
    public function __construct(private readonly RequestSigner $signer) {}

    public function handle(Request $request, Closure $next): Response
    {
        $headers = [
            'X-User-Id' => $request->header('X-User-Id'),
            'X-Request-Id' => $request->header('X-Request-Id'),
            'X-Correlation-Id' => $request->header('X-Correlation-Id'),
            'X-Internal-Timestamp' => $request->header('X-Internal-Timestamp'),
            'X-Signature' => $request->header('X-Signature'),
        ];

        foreach ($headers as $name => $value) {
            if ($value === null || $value === '') {
                return response()->json(['message' => "Missing {$name}"], 401);
            }
        }

        $age = abs(time() - (int) $headers['X-Internal-Timestamp']);

        if ($age > 300) {
            return response()->json(['message' => 'Expired signature'], 401);
        }

        $expected = $this->signer->sign(
            $request->method(),
            '/'.$request->path(),
            $request->getContent(),
            $headers['X-Internal-Timestamp'],
        );

        if (! hash_equals($expected, $headers['X-Signature'])) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        return $next($request);
    }
}
```

- [ ] **Step 2: Registrar middleware e proteger rotas**

Em `team-service/bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->alias([
        'internal' => \App\Http\Middleware\VerifyInternalSignature::class,
    ]);
})
```

Em `team-service/routes/api.php`, mover o health check para fora e envolver as demais rotas:

```php
Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::middleware('internal')->group(function (): void {
    Route::get('/teams', [TeamController::class, 'index']);
    Route::get('/teams/{id}', [TeamController::class, 'show']);
    Route::post('/teams', [TeamController::class, 'store']);
    Route::put('/teams/{id}', [TeamController::class, 'update']);
    Route::delete('/teams/{id}', [TeamController::class, 'destroy']);

    Route::post('/teams/{teamId}/players', [PlayerController::class, 'store']);
    Route::put('/players/{id}/transfer', [PlayerController::class, 'transfer']);
    Route::delete('/players/{id}', [PlayerController::class, 'destroy']);
});
```

- [ ] **Step 2b: Registrar o binding do `RequestSigner`**

Em `team-service/app/Providers/AppServiceProvider.php`:

```php
public function register(): void
{
    $this->app->singleton(\Futsal\Contracts\Internal\RequestSigner::class, fn () => new \Futsal\Contracts\Internal\RequestSigner(
        (string) env('INTERNAL_HMAC_SECRET', 'local-secret'),
    ));
}
```

- [ ] **Step 3: Atualizar os testes de feature para assinar requisições**

Criar helper em `team-service/tests/TestCase.php`:

```php
protected function internalHeaders(string $method, string $path, string $body = ''): array
{
    $timestamp = (string) time();
    $signer = $this->app->make(\Futsal\Contracts\Internal\RequestSigner::class);

    return [
        'X-User-Id' => '00000000-0000-0000-0000-000000000001',
        'X-Request-Id' => (string) \Illuminate\Support\Str::uuid(),
        'X-Correlation-Id' => (string) \Illuminate\Support\Str::uuid(),
        'X-Internal-Timestamp' => $timestamp,
        'X-Signature' => $signer->sign($method, $path, $body, $timestamp),
    ];
}
```

Nos testes, trocar `$this->postJson('/teams', ...)` por:

```php
$body = json_encode(['name' => 'Tigers']);
$this->postJson('/teams', ['name' => 'Tigers'], $this->internalHeaders('POST', '/teams', $body))
```

O mesmo padrão vale para `putJson` e `deleteJson`.

- [ ] **Step 4: Criar Dockerfile e entrypoint**

`team-service/Dockerfile`:

```dockerfile
FROM php:8.5-cli

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libzip-dev \
    && docker-php-ext-install pdo_pgsql zip pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --optimize

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY docker/worker.sh /usr/local/bin/worker.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/worker.sh

EXPOSE 8001

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8001"]
```

`team-service/docker/entrypoint.sh`:

```bash
#!/usr/bin/env bash
set -e

until php -r "new PDO('pgsql:host='.getenv('DB_HOST').';dbname='.getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));" >/dev/null 2>&1; do
  echo "Waiting for database..."
  sleep 2
done

php artisan migrate --force

exec "$@"
```

- [ ] **Step 4b: Criar o worker do `team-service`**

`team-service/docker/worker.sh`:

```bash
#!/usr/bin/env bash
set -e

until php -r "new PDO('pgsql:host='.getenv('DB_HOST').';dbname='.getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));" >/dev/null 2>&1; do
  echo "Waiting for database..."
  sleep 2
done

exec php artisan outbox:relay --daemon
```

O worker usa a mesma imagem do serviço, mas **não expõe porta** e não executa `php artisan serve`.

- [ ] **Step 5: Adicionar API e worker ao Compose**

Em `docker-compose.yml`, adicionar:

```yaml
  team-service:
    build:
      context: ./team-service
    container_name: futsal-team-service
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: team_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
      AWS_DEFAULT_REGION: us-east-1
      AWS_ENDPOINT_URL: http://localstack:4566
      TEAM_EVENTS_TOPIC_ARN: arn:aws:sns:us-east-1:000000000000:futsal-team-events
      INTERNAL_HMAC_SECRET: local-secret
    ports:
      - "8001:8001"
    volumes:
      - ./team-service:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      localstack:
        condition: service_healthy

  team-worker:
    build:
      context: ./team-service
    container_name: futsal-team-worker
    entrypoint: ["/usr/local/bin/worker.sh"]
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: team_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
      AWS_DEFAULT_REGION: us-east-1
      AWS_ENDPOINT_URL: http://localstack:4566
      TEAM_EVENTS_TOPIC_ARN: arn:aws:sns:us-east-1:000000000000:futsal-team-events
      INTERNAL_HMAC_SECRET: local-secret
    volumes:
      - ./team-service:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      localstack:
        condition: service_healthy
```

O `team-worker` não tem `ports`: ele só publica outbox no SNS.

- [ ] **Step 6: Subir e validar**

```bash
docker compose up -d --build team-service team-worker
docker compose logs -f team-service
docker compose logs -f team-worker
curl -s http://localhost:8001/health
```

Expected: `{"status":"ok"}` e worker publicado eventos pendentes.

- [ ] **Step 7: Commit**

```bash
git add team-service docker-compose.yml
git commit -m "feat(team-service): add internal auth, dockerfile, api and worker"
```

---

### Task 9: Verificação da Phase 1

- [ ] **Step 1: Rodar todos os testes do `team-service`**

```bash
docker compose exec team-service php artisan test
```

Expected: todos PASS.

- [ ] **Step 2: Validar fluxo completo via HTTP assinado**

```bash
php -r '
require "team-service/vendor/autoload.php";
$ts = (string) time();
$signer = new Futsal\Contracts\Internal\RequestSigner("local-secret");
$body = json_encode(["name" => "Tigers"]);
echo $signer->sign("POST", "/teams", $body, $ts), PHP_EOL, $ts, PHP_EOL;
'
```

Usar os valores para chamar:

```bash
curl -s -X POST http://localhost:8001/teams \
  -H 'Content-Type: application/json' \
  -H 'X-User-Id: 00000000-0000-0000-0000-000000000001' \
  -H 'X-Request-Id: 11111111-1111-1111-1111-111111111111' \
  -H 'X-Correlation-Id: 22222222-2222-2222-2222-222222222222' \
  -H "X-Internal-Timestamp: <TS>" \
  -H "X-Signature: <SIG>" \
  -d '{"name":"Tigers"}'
```

Expected: `201` com `id`.

- [ ] **Step 3: Conferir event store, outbox e read model**

```bash
docker compose exec postgres psql -U futsal -d team_db -c 'select aggregate_type, event_type, aggregate_version from domain_events;'
docker compose exec postgres psql -U futsal -d team_db -c 'select status, topic from outbox_events;'
docker compose exec postgres psql -U futsal -d team_db -c 'select id, name, active from teams;'
```

Expected: um evento `team.created`, uma outbox `pending` e um time.

- [ ] **Step 4: Verificar a publicação feita pelo worker**

```bash
sleep 5
docker compose logs --tail=20 team-worker
docker compose exec postgres psql -U futsal -d team_db -c "select status from outbox_events;"
docker compose exec localstack awslocal sqs receive-message --queue-url http://localhost:4566/000000000000/match-team-events --max-number-of-messages 1
```

Expected: outbox `published` e mensagem com `eventType = team.created`.

---

## Phase 2 — `match-service`

> **Nota de conformidade:** os snippets desta fase usam `scheduled_at` para simplificar. Antes de executar, aplique os *Ajustes de conformidade com o spec* no fim do plano: `scheduled_date`, `start_time`, `end_time`, validação de `start_time < end_time` e checagem de sobreposição por time. Os nomes de status já usam `in_progress`.

### Task 10: Scaffold do `match-service` e read models de partida

**Files:**
- Create: `match-service/` (projeto Laravel)
- Create: `match-service/database/migrations/2026_11_11_000001_create_event_sourcing_tables.php`
- Create: `match-service/database/migrations/2026_11_11_000002_create_match_read_models.php`
- Create: `match-service/app/Providers/EventSourcingServiceProvider.php`
- Modify: `match-service/.env.example`
- Modify: `match-service/bootstrap/providers.php`

**Interfaces:**
- Produces: event store/outbox/inbox/snapshots, read models `matches`, `match_goals` e `known_teams`.

- [ ] **Step 1: Criar o projeto e dependências**

```bash
composer create-project laravel/laravel:^13.0 match-service
cd match-service
composer config repositories.contracts path ../packages/contracts
composer config repositories.event-sourcing path ../packages/event-sourcing
composer require futsal/contracts:@dev futsal/event-sourcing:@dev aws/aws-sdk-php:^3.0
```

- [ ] **Step 2: Criar a migration de event sourcing**

Copiar exatamente a migration do Task 5, Step 3.

- [ ] **Step 3: Criar a migration dos read models**

```bash
php artisan make:migration create_match_read_models
```

Conteúdo:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('home_team_id');
            $table->uuid('away_team_id');
            $table->string('status');
            $table->unsignedInteger('home_score')->default(0);
            $table->unsignedInteger('away_score')->default(0);
            $table->timestampTz('scheduled_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('match_goals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('match_id');
            $table->uuid('team_id');
            $table->uuid('player_id');
            $table->unsignedInteger('minute');
            $table->boolean('own_goal')->default(false);
            $table->timestamps();

            $table->foreign('match_id')->references('id')->on('matches');
            $table->index(['match_id', 'minute']);
        });

        Schema::create('known_teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('players_count')->default(0);
            $table->timestamps();
        });

        Schema::create('known_players', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['team_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('known_players');
        Schema::dropIfExists('known_teams');
        Schema::dropIfExists('match_goals');
        Schema::dropIfExists('matches');
    }
};
```

- [ ] **Step 4: Configurar `.env.example`**

```dotenv
APP_NAME=match-service
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=match_db
DB_USERNAME=futsal
DB_PASSWORD=futsal

AWS_ACCESS_KEY_ID=test
AWS_SECRET_ACCESS_KEY=test
AWS_DEFAULT_REGION=us-east-1
AWS_ENDPOINT_URL=http://localstack:4566

MATCH_EVENTS_TOPIC_ARN=arn:aws:sns:us-east-1:000000000000:futsal-match-events.fifo
TEAM_EVENTS_QUEUE_URL=http://localstack:4566/000000000000/match-team-events
INTERNAL_HMAC_SECRET=local-secret
```

- [ ] **Step 5: Registrar `EventSourcingServiceProvider`**

Copiar o provider do Task 5, Step 6, trocando o nome padrão para `match-service`, e registrar em `bootstrap/providers.php`.

- [ ] **Step 6: Rodar migrations**

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh
```

- [ ] **Step 7: Commit**

```bash
git add match-service
git commit -m "feat(match-service): scaffold service with match read models"
```

---

### Task 11: Agregado `Match` com regras de domínio

**Files:**
- Create: `match-service/app/Domain/Match/MatchAggregate.php`
- Create: `match-service/app/Domain/Match/Exceptions/MatchDomainException.php`
- Create: `match-service/tests/Unit/Domain/Match/MatchAggregateTest.php`

**Interfaces:**
- Produces:
  - `MatchAggregate::create()`, `reconstitute()`, `start()`, `scoreGoal()`, `finish()`, `cancel()`, `id()`, `status()`, `homeScore()`, `awayScore()`.

- [ ] **Step 1: Escrever os testes que falham**

`match-service/tests/Unit/Domain/Match/MatchAggregateTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Match;

use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\DomainEvent;
use PHPUnit\Framework\TestCase;

final class MatchAggregateTest extends TestCase
{
    private function scheduled(): MatchAggregate
    {
        return MatchAggregate::create(
            'm1', 'home', 'away', '2026-11-12T20:00:00+00:00',
        );
    }

    public function test_creates_match(): void
    {
        $match = $this->scheduled();

        $this->assertSame('m1', $match->id());
        $this->assertSame('scheduled', $match->status());
        $this->assertSame(EventType::MATCH_SCHEDULED, $match->pendingEvents()[0]->eventType);
    }

    public function test_rejects_same_team(): void
    {
        $this->expectException(MatchDomainException::class);

        MatchAggregate::create('m1', 'same', 'same', '2026-11-12T20:00:00+00:00');
    }

    public function test_starts_match(): void
    {
        $match = $this->scheduled();
        $match->start();

        $this->assertSame('in_progress', $match->status());
        $this->assertSame(EventType::MATCH_STARTED, $match->pendingEvents()[0]->eventType);
    }

    public function test_scores_goal_for_home_team(): void
    {
        $match = $this->scheduled();
        $match->start();
        $match->scoreGoal('home', 'p1', 7);

        $this->assertSame(1, $match->homeScore());
        $this->assertSame(0, $match->awayScore());
        $this->assertSame(EventType::MATCH_GOAL_SCORED, $match->pendingEvents()[0]->eventType);
    }

    public function test_own_goal_counts_for_opponent(): void
    {
        $match = $this->scheduled();
        $match->start();
        $match->scoreGoal('away', 'p1', 9, true);

        $this->assertSame(1, $match->homeScore());
        $this->assertSame(0, $match->awayScore());
    }

    public function test_rejects_goal_when_not_live(): void
    {
        $match = $this->scheduled();

        $this->expectException(MatchDomainException::class);
        $match->scoreGoal('home', 'p1', 7);
    }

    public function test_rejects_goal_from_unknown_team(): void
    {
        $match = $this->scheduled();
        $match->start();

        $this->expectException(MatchDomainException::class);
        $match->scoreGoal('other', 'p1', 7);
    }

    public function test_rejects_invalid_minute(): void
    {
        $match = $this->scheduled();
        $match->start();

        $this->expectException(MatchDomainException::class);
        $match->scoreGoal('home', 'p1', 41);
    }

    public function test_finishes_live_match(): void
    {
        $match = $this->scheduled();
        $match->start();
        $match->finish();

        $this->assertSame('finished', $match->status());
        $this->assertSame(EventType::MATCH_FINISHED, $match->pendingEvents()[0]->eventType);
    }

    public function test_cannot_cancel_finished_match(): void
    {
        $match = $this->scheduled();
        $match->start();
        $match->finish();

        $this->expectException(MatchDomainException::class);
        $match->cancel('weather');
    }

    public function test_reconstitutes_from_events(): void
    {
        $match = MatchAggregate::reconstitute([
            new DomainEvent(EventType::MATCH_SCHEDULED, [
                'match_id' => 'm1', 'home_team_id' => 'home', 'away_team_id' => 'away',
                'scheduled_at' => '2026-11-12T20:00:00+00:00',
            ]),
            new DomainEvent(EventType::MATCH_STARTED, ['match_id' => 'm1']),
            new DomainEvent(EventType::MATCH_GOAL_SCORED, [
                'match_id' => 'm1', 'scoring_team_id' => 'home', 'player_id' => 'p1',
                'minute' => 7, 'own_goal' => false,
            ]),
        ]);

        $this->assertSame('in_progress', $match->status());
        $this->assertSame(1, $match->homeScore());
    }
}
```

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd match-service
php artisan test --filter=MatchAggregateTest
```

Expected: FAIL — classe não existe.

- [ ] **Step 3: Implementar o agregado**

`match-service/app/Domain/Match/Exceptions/MatchDomainException.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Match\Exceptions;

use DomainException;

final class MatchDomainException extends DomainException {}
```

`match-service/app/Domain/Match/MatchAggregate.php`:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Match;

use App\Domain\Match\Exceptions\MatchDomainException;
use DateTimeImmutable;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\AggregateRoot;
use Futsal\EventSourcing\DomainEvent;

final class MatchAggregate extends AggregateRoot
{
    private string $id = '';
    private string $homeTeamId = '';
    private string $awayTeamId = '';
    private string $status = 'scheduled';
    private int $homeScore = 0;
    private int $awayScore = 0;
    private string $scheduledAt = '';

    public static function create(string $id, string $homeTeamId, string $awayTeamId, string $scheduledAt): self
    {
        if ($homeTeamId === $awayTeamId) {
            throw new MatchDomainException('Home and away teams must be different');
        }

        if ($homeTeamId === '' || $awayTeamId === '') {
            throw new MatchDomainException('Both teams are required');
        }

        new DateTimeImmutable($scheduledAt);

        $match = new self();
        $match->record(new DomainEvent(EventType::MATCH_SCHEDULED, [
            'match_id' => $id,
            'home_team_id' => $homeTeamId,
            'away_team_id' => $awayTeamId,
            'scheduled_at' => $scheduledAt,
        ]));

        return $match;
    }

    /** @param DomainEvent[] $events */
    public static function reconstitute(array $events): self
    {
        $match = new self();
        $match->replay($events);

        return $match;
    }

    public function aggregateId(): string { return $this->id; }

    public function aggregateType(): string { return 'match'; }

    public function id(): string { return $this->id; }

    public function status(): string { return $this->status; }

    public function homeScore(): int { return $this->homeScore; }

    public function awayScore(): int { return $this->awayScore; }

    public function start(): void
    {
        if ($this->status !== 'scheduled') {
            throw new MatchDomainException('Only scheduled matches can start');
        }

        $this->record(new DomainEvent(EventType::MATCH_STARTED, ['match_id' => $this->id]));
    }

    public function scoreGoal(string $teamId, string $playerId, int $minute, bool $ownGoal = false): void
    {
        if ($this->status !== 'in_progress') {
            throw new MatchDomainException('Goals can only be scored in a live match');
        }

        if ($teamId !== $this->homeTeamId && $teamId !== $this->awayTeamId) {
            throw new MatchDomainException('Team does not play this match');
        }

        if ($minute < 1 || $minute > 40) {
            throw new MatchDomainException('Goal minute must be between 1 and 40');
        }

        $scoringTeamId = $teamId;

        if ($ownGoal) {
            $scoringTeamId = $teamId === $this->homeTeamId ? $this->awayTeamId : $this->homeTeamId;
        }

        $this->record(new DomainEvent(EventType::MATCH_GOAL_SCORED, [
            'match_id' => $this->id,
            'scoring_team_id' => $scoringTeamId,
            'player_id' => $playerId,
            'team_id' => $teamId,
            'minute' => $minute,
            'own_goal' => $ownGoal,
        ]));
    }

    public function finish(): void
    {
        if ($this->status !== 'in_progress') {
            throw new MatchDomainException('Only live matches can finish');
        }

        $this->record(new DomainEvent(EventType::MATCH_FINISHED, [
            'match_id' => $this->id,
            'home_team_id' => $this->homeTeamId,
            'away_team_id' => $this->awayTeamId,
            'home_score' => $this->homeScore,
            'away_score' => $this->awayScore,
        ]));
    }

    public function cancel(string $reason): void
    {
        if ($this->status === 'finished') {
            throw new MatchDomainException('Finished match cannot be cancelled');
        }

        if ($this->status === 'cancelled') {
            return;
        }

        if (trim($reason) === '') {
            throw new MatchDomainException('Cancellation reason is required');
        }

        $this->record(new DomainEvent(EventType::MATCH_CANCELLED, [
            'match_id' => $this->id,
            'reason' => $reason,
        ]));
    }

    protected function apply(DomainEvent $event): void
    {
        switch ($event->eventType) {
            case EventType::MATCH_SCHEDULED:
                $this->id = (string) $event->payload['match_id'];
                $this->homeTeamId = (string) $event->payload['home_team_id'];
                $this->awayTeamId = (string) $event->payload['away_team_id'];
                $this->scheduledAt = (string) $event->payload['scheduled_at'];
                $this->status = 'scheduled';
                break;
            case EventType::MATCH_STARTED:
                $this->status = 'in_progress';
                break;
            case EventType::MATCH_GOAL_SCORED:
                if ($event->payload['scoring_team_id'] === $this->homeTeamId) {
                    $this->homeScore++;
                } else {
                    $this->awayScore++;
                }
                break;
            case EventType::MATCH_FINISHED:
                $this->status = 'finished';
                break;
            case EventType::MATCH_CANCELLED:
                $this->status = 'cancelled';
                break;
            default:
                throw new \LogicException('Unknown match event: '.$event->eventType);
        }
    }
}
```

- [ ] **Step 4: Rodar e ver passar**

```bash
cd match-service
php artisan test --filter=MatchAggregateTest
```

Expected: 11 tests PASS.

- [ ] **Step 5: Commit**

```bash
git add match-service/app/Domain match-service/tests/Unit/Domain
git commit -m "feat(match-service): add match aggregate with domain rules"
```

- [ ] **Step 5: Commit**

```bash
git add match-service/app/Domain match-service/tests/Unit/Domain
git commit -m "feat(match-service): add match aggregate with domain rules"
```

---

### Task 12: Persistência, API HTTP e relay de outbox do `match-service`

**Files:**
- Create: `match-service/app/Application/Match/Projectors/MatchProjector.php`
- Create: `match-service/app/Application/Match/Handlers/CreateMatchHandler.php`
- Create: `match-service/app/Application/Match/Handlers/StartMatchHandler.php`
- Create: `match-service/app/Application/Match/Handlers/ScoreGoalHandler.php`
- Create: `match-service/app/Application/Match/Handlers/FinishMatchHandler.php`
- Create: `match-service/app/Application/Match/Handlers/CancelMatchHandler.php`
- Create: `match-service/app/Http/Controllers/MatchController.php`
- Create: `match-service/app/Console/Commands/RelayOutboxCommand.php`
- Create: `match-service/tests/Feature/MatchApiTest.php`
- Modify: `match-service/routes/api.php`
- Modify: `match-service/bootstrap/app.php`

**Interfaces:**
- Consumes: `AggregateRepository`, `EventStore`, `MatchAggregate`, `Topics::MATCH_EVENTS`.
- Produces:
  - `POST /matches`, `POST /matches/{id}/start`, `POST /matches/{id}/goals`, `POST /matches/{id}/finish`, `POST /matches/{id}/cancel`, `GET /matches`, `GET /matches/{id}`.
  - `php artisan outbox:relay [--daemon]`.

- [ ] **Step 1: Escrever os testes de feature que falham**

`match-service/tests/Feature/MatchApiTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MatchApiTest extends TestCase
{
    use RefreshDatabase;

    private string $homeId;
    private string $awayId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->homeId = (string) Str::uuid();
        $this->awayId = (string) Str::uuid();

        DB::table('known_teams')->insert([
            ['id' => $this->homeId, 'name' => 'Home', 'active' => true, 'players_count' => 5, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $this->awayId, 'name' => 'Away', 'active' => true, 'players_count' => 5, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function test_creates_scheduled_match(): void
    {
        $response = $this->postJson('/matches', [
            'home_team_id' => $this->homeId,
            'away_team_id' => $this->awayId,
            'scheduled_at' => '2026-11-12T20:00:00+00:00',
        ], $this->internalHeaders('POST', '/matches', json_encode([
            'home_team_id' => $this->homeId,
            'away_team_id' => $this->awayId,
            'scheduled_at' => '2026-11-12T20:00:00+00:00',
        ])));

        $response->assertCreated()->assertJsonPath('status', 'scheduled');

        $matchId = $response->json('id');

        $this->assertDatabaseHas('matches', ['id' => $matchId, 'status' => 'scheduled']);
        $this->assertDatabaseHas('domain_events', [
            'aggregate_type' => 'match',
            'aggregate_id' => $matchId,
            'event_type' => 'match.scheduled',
        ]);
        $this->assertDatabaseHas('outbox_events', ['status' => 'pending']);
    }

    public function test_rejects_unknown_team(): void
    {
        $this->postJson('/matches', [
            'home_team_id' => $this->homeId,
            'away_team_id' => (string) Str::uuid(),
            'scheduled_at' => '2026-11-12T20:00:00+00:00',
        ], $this->internalHeaders('POST', '/matches', '{"invalid":true}'))
            ->assertStatus(422);
    }

    public function test_starts_scores_and_finishes_match(): void
    {
        $body = json_encode([
            'home_team_id' => $this->homeId,
            'away_team_id' => $this->awayId,
            'scheduled_at' => '2026-11-12T20:00:00+00:00',
        ]);

        $matchId = $this->postJson('/matches', json_decode($body, true), $this->internalHeaders('POST', '/matches', $body))
            ->json('id');

        $this->postJson("/matches/{$matchId}/start", [], $this->internalHeaders('POST', "/matches/{$matchId}/start"))
            ->assertOk()
            ->assertJsonPath('status', 'in_progress');

        $goal = json_encode(['team_id' => $this->homeId, 'player_id' => (string) Str::uuid(), 'minute' => 7, 'own_goal' => false]);

        $this->postJson("/matches/{$matchId}/goals", json_decode($goal, true), $this->internalHeaders('POST', "/matches/{$matchId}/goals", $goal))
            ->assertOk()
            ->assertJsonPath('home_score', 1);

        $this->postJson("/matches/{$matchId}/finish", [], $this->internalHeaders('POST', "/matches/{$matchId}/finish"))
            ->assertOk()
            ->assertJsonPath('status', 'finished');

        $this->assertDatabaseHas('match_goals', ['match_id' => $matchId, 'team_id' => $this->homeId, 'minute' => 7]);
        $this->assertDatabaseHas('domain_events', ['aggregate_id' => $matchId, 'event_type' => 'match.finished']);
    }

    public function test_cancels_scheduled_match(): void
    {
        $body = json_encode([
            'home_team_id' => $this->homeId,
            'away_team_id' => $this->awayId,
            'scheduled_at' => '2026-11-12T20:00:00+00:00',
        ]);

        $matchId = $this->postJson('/matches', json_decode($body, true), $this->internalHeaders('POST', '/matches', $body))
            ->json('id');

        $cancel = json_encode(['reason' => 'Court unavailable']);

        $this->postJson("/matches/{$matchId}/cancel", json_decode($cancel, true), $this->internalHeaders('POST', "/matches/{$matchId}/cancel", $cancel))
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');
    }
}
```

Adicionar o helper `internalHeaders` ao `match-service/tests/TestCase.php` exatamente como no Task 8, Step 3.

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd match-service
php artisan test --filter=MatchApiTest
```

Expected: FAIL — rotas não existem.

- [ ] **Step 3: Implementar `MatchProjector`**

`match-service/app/Application/Match/Projectors/MatchProjector.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Projectors;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MatchProjector
{
    /** @param EventEnvelope[] $events */
    public function project(array $events): void
    {
        foreach ($events as $event) {
            $this->projectOne($event);
        }
    }

    private function projectOne(EventEnvelope $event): void
    {
        $matchId = $event->payload['match_id'] ?? null;

        switch ($event->eventType) {
            case EventType::MATCH_SCHEDULED:
                DB::table('matches')->insert([
                    'id' => $matchId,
                    'home_team_id' => $event->payload['home_team_id'],
                    'away_team_id' => $event->payload['away_team_id'],
                    'status' => 'scheduled',
                    'home_score' => 0,
                    'away_score' => 0,
                    'scheduled_at' => $event->payload['scheduled_at'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                break;
            case EventType::MATCH_STARTED:
                DB::table('matches')->where('id', $matchId)->update([
                    'status' => 'in_progress',
                    'started_at' => now(),
                    'updated_at' => now(),
                ]);
                break;
            case EventType::MATCH_GOAL_SCORED:
                $match = DB::table('matches')->where('id', $matchId)->first();

                $column = $event->payload['scoring_team_id'] === $match->home_team_id
                    ? 'home_score'
                    : 'away_score';

                DB::table('matches')->where('id', $matchId)->update([
                    $column => ((int) $match->{$column}) + 1,
                    'updated_at' => now(),
                ]);

                DB::table('match_goals')->insert([
                    'id' => (string) Str::uuid(),
                    'match_id' => $matchId,
                    'team_id' => $event->payload['scoring_team_id'],
                    'player_id' => $event->payload['player_id'],
                    'minute' => (int) $event->payload['minute'],
                    'own_goal' => (bool) $event->payload['own_goal'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                break;
            case EventType::MATCH_FINISHED:
                DB::table('matches')->where('id', $matchId)->update([
                    'status' => 'finished',
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
                break;
            case EventType::MATCH_CANCELLED:
                DB::table('matches')->where('id', $matchId)->update([
                    'status' => 'cancelled',
                    'cancellation_reason' => $event->payload['reason'],
                    'updated_at' => now(),
                ]);
                break;
        }
    }
}
```

- [ ] **Step 4: Implementar handlers**

`match-service/app/Application/Match/Handlers/CreateMatchHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateMatchHandler
{
    public function __construct(
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
    ) {}

    public function handle(string $homeTeamId, string $awayTeamId, string $scheduledAt): string
    {
        $activeTeams = DB::table('known_teams')
            ->whereIn('id', [$homeTeamId, $awayTeamId])
            ->where('active', true)
            ->count();

        if ($activeTeams !== 2) {
            throw new MatchDomainException('Both teams must exist and be active');
        }

        $id = (string) Str::uuid();
        $match = MatchAggregate::create($id, $homeTeamId, $awayTeamId, $scheduledAt);

        $this->repository->save(
            $match,
            Topics::MATCH_EVENTS,
            fn (array $events) => $this->projector->project($events),
        );

        return $id;
    }
}
```

`StartMatchHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Match\Handlers;

use App\Application\Match\Projectors\MatchProjector;
use App\Domain\Match\Exceptions\MatchDomainException;
use App\Domain\Match\MatchAggregate;
use Futsal\Contracts\Topics;
use Futsal\EventSourcing\Repository\AggregateRepository;
use Futsal\EventSourcing\Store\EventStore;

final class StartMatchHandler
{
    public function __construct(
        private readonly EventStore $store,
        private readonly AggregateRepository $repository,
        private readonly MatchProjector $projector,
    ) {}

    public function handle(string $matchId): void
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
            fn (array $events) => $this->projector->project($events),
        );
    }
}
```

`ScoreGoalHandler.php` recebe `matchId`, `teamId`, `playerId`, `minute`, `ownGoal`, valida em `known_players` que o jogador pertence ao time e está ativo, carrega o agregado, chama `scoreGoal()` e salva com o projector.

`FinishMatchHandler.php` e `CancelMatchHandler.php` seguem o mesmo padrão de carregar/salvar.

- [ ] **Step 5: Implementar controller e rotas**

`match-service/app/Http/Controllers/MatchController.php` deve:
- `store`: validar `home_team_id`, `away_team_id` (uuid), `scheduled_at` (date); chamar `CreateMatchHandler`; retornar `201` com o read model.
- `start`, `finish`: chamar handler; retornar `200` com o read model.
- `goal`: validar `team_id` (uuid), `player_id` (uuid), `minute` (1..40), `own_goal` (bool); chamar `ScoreGoalHandler`.
- `cancel`: validar `reason` (string); chamar `CancelMatchHandler`.
- `index`: listar `matches` ordenando por `scheduled_at`.
- `show`: buscar por `id` ou `404`.

`match-service/routes/api.php`:

```php
Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::middleware('internal')->group(function (): void {
    Route::get('/matches', [MatchController::class, 'index']);
    Route::get('/matches/{id}', [MatchController::class, 'show']);
    Route::post('/matches', [MatchController::class, 'store']);
    Route::post('/matches/{id}/start', [MatchController::class, 'start']);
    Route::post('/matches/{id}/goals', [MatchController::class, 'goal']);
    Route::post('/matches/{id}/finish', [MatchController::class, 'finish']);
    Route::post('/matches/{id}/cancel', [MatchController::class, 'cancel']);
});
```

Registrar o alias `internal`, o binding do `RequestSigner` e o render de `DomainException` como no Task 8.

- [ ] **Step 6: Implementar `RelayOutboxCommand`**

Copiar o comando do Task 7, Step 7 (idêntico).

- [ ] **Step 7: Rodar os testes**

```bash
cd match-service
php artisan test --filter=MatchApiTest
php artisan test --filter=MatchAggregateTest
```

Expected: todos PASS.

- [ ] **Step 8: Commit**

```bash
git add match-service
git commit -m "feat(match-service): add handlers, projections, http api and outbox relay"
```

---

### Task 13: Projeção `known_teams` e consumo SQS de eventos de time

**Files:**
- Create: `match-service/app/Application/Team/Handlers/SyncKnownTeamsHandler.php`
- Create: `match-service/app/Console/Commands/ConsumeTeamEventsCommand.php`
- Create: `match-service/tests/Feature/SyncKnownTeamsHandlerTest.php`
- Modify: `match-service/routes/console.php`
- Modify: `docker-compose.yml`

**Interfaces:**
- Consumes: `SqsEventConsumer::consume(string $queueUrl, DomainEventHandler $handler, int $maxMessages = 10)`, `EventType::TEAM_*` e `EventType::PLAYER_*`.
- Produces: `known_teams` atualizado de forma idempotente; comando `events:consume-team`.

- [ ] **Step 1: Escrever o teste que falha**

`match-service/tests/Feature/SyncKnownTeamsHandlerTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Team\Handlers\SyncKnownTeamsHandler;
use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SyncKnownTeamsHandlerTest extends TestCase
{
    use RefreshDatabase;

    private function envelope(string $type, array $payload, string $eventId): EventEnvelope
    {
        return new EventEnvelope(
            eventId: $eventId,
            eventType: $type,
            eventVersion: 1,
            aggregateType: 'team',
            aggregateId: $payload['team_id'],
            aggregateVersion: 1,
            payload: $payload,
            metadata: [],
            occurredAt: new DateTimeImmutable(),
            producer: 'team-service',
        );
    }

    public function test_projects_team_lifecycle_and_is_idempotent(): void
    {
        $teamId = (string) Str::uuid();
        $eventId = (string) Str::uuid();
        $handler = $this->app->make(SyncKnownTeamsHandler::class);

        $handler->handle($this->envelope(EventType::TEAM_CREATED, ['team_id' => $teamId, 'name' => 'Tigers'], $eventId));

        $this->assertDatabaseHas('known_teams', ['id' => $teamId, 'name' => 'Tigers', 'active' => true]);

        $handler->handle($this->envelope(EventType::TEAM_CREATED, ['team_id' => $teamId, 'name' => 'Tigers'], $eventId));

        $this->assertSame(1, \DB::table('known_teams')->where('id', $teamId)->count());
        $this->assertSame(1, \DB::table('processed_events')->where('event_id', $eventId)->count());
    }

    public function test_updates_and_deactivates_team(): void
    {
        $teamId = (string) Str::uuid();
        $handler = $this->app->make(SyncKnownTeamsHandler::class);

        $handler->handle($this->envelope(EventType::TEAM_CREATED, ['team_id' => $teamId, 'name' => 'Tigers'], (string) Str::uuid()));
        $handler->handle($this->envelope(EventType::TEAM_UPDATED, ['team_id' => $teamId, 'name' => 'Lions'], (string) Str::uuid()));
        $handler->handle($this->envelope(EventType::TEAM_DEACTIVATED, ['team_id' => $teamId], (string) Str::uuid()));

        $this->assertDatabaseHas('known_teams', ['id' => $teamId, 'name' => 'Lions', 'active' => false]);
    }
}
```

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd match-service
php artisan test --filter=SyncKnownTeamsHandlerTest
```

Expected: FAIL — handler não existe.

- [ ] **Step 3: Implementar o handler**

`match-service/app/Application/Team/Handlers/SyncKnownTeamsHandler.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Team\Handlers;

use Futsal\Contracts\EventEnvelope;
use Futsal\Contracts\EventType;
use Futsal\EventSourcing\Consumer\DomainEventHandler;
use Illuminate\Support\Facades\DB;

final class SyncKnownTeamsHandler implements DomainEventHandler
{
    private const CONSUMER = 'match-service:known-teams';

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

            $teamId = $event->payload['team_id'] ?? null;

            switch ($event->eventType) {
                case EventType::TEAM_CREATED:
                    DB::table('known_teams')->insert([
                        'id' => $teamId,
                        'name' => $event->payload['name'],
                        'active' => true,
                        'players_count' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    break;
                case EventType::TEAM_UPDATED:
                    DB::table('known_teams')->where('id', $teamId)->update([
                        'name' => $event->payload['name'],
                        'updated_at' => now(),
                    ]);
                    break;
                case EventType::TEAM_DEACTIVATED:
                    DB::table('known_teams')->where('id', $teamId)->update([
                        'active' => false,
                        'updated_at' => now(),
                    ]);
                    break;
                case EventType::PLAYER_REGISTERED:
                    DB::table('known_teams')->where('id', $teamId)->increment('players_count');

                    DB::table('known_players')->insert([
                        'id' => $event->payload['player_id'],
                        'team_id' => $teamId,
                        'active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    break;
                case EventType::PLAYER_REMOVED:
                    DB::table('known_teams')
                        ->where('id', $teamId)
                        ->where('players_count', '>', 0)
                        ->decrement('players_count');

                    DB::table('known_players')->where('id', $event->payload['player_id'])->update([
                        'active' => false,
                        'updated_at' => now(),
                    ]);
                    break;
                case EventType::PLAYER_TRANSFERRED:
                    DB::table('known_teams')
                        ->where('id', $event->payload['from_team_id'])
                        ->where('players_count', '>', 0)
                        ->decrement('players_count');

                    DB::table('known_teams')
                        ->where('id', $event->payload['to_team_id'])
                        ->increment('players_count');

                    DB::table('known_players')->where('id', $event->payload['player_id'])->update([
                        'team_id' => $event->payload['to_team_id'],
                        'updated_at' => now(),
                    ]);
                    break;
                default:
                    return;
            }

            DB::table('processed_events')->insert([
                'consumer' => self::CONSUMER,
                'event_id' => $event->eventId,
                'processed_at' => now(),
            ]);
        });
    }
}
```

- [ ] **Step 4: Implementar o comando de consumo**

`match-service/app/Console/Commands/ConsumeTeamEventsCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Team\Handlers\SyncKnownTeamsHandler;
use Futsal\EventSourcing\Consumer\SqsEventConsumer;
use Illuminate\Console\Command;

final class ConsumeTeamEventsCommand extends Command
{
    protected $signature = 'events:consume-team {--once}';

    protected $description = 'Consome eventos de time para manter a projeção known_teams';

    public function handle(SqsEventConsumer $consumer, SyncKnownTeamsHandler $handler): int
    {
        $queueUrl = (string) env('TEAM_EVENTS_QUEUE_URL');

        do {
            $count = $consumer->consume($queueUrl, $handler);
            $this->info("Processed {$count} events");
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
```

- [ ] **Step 5: Rodar e ver passar**

```bash
cd match-service
php artisan test --filter=SyncKnownTeamsHandlerTest
```

Expected: 2 tests PASS.

- [ ] **Step 6: Adicionar o `match-service` ao Compose**

Adicionar um serviço `match-service` análogo ao `team-service`, com:
- Build `./match-service`
- Porta `8002:8002`
- `DB_DATABASE=match_db`
- `MATCH_EVENTS_TOPIC_ARN=arn:aws:sns:us-east-1:000000000000:futsal-match-events.fifo`
- `TEAM_EVENTS_QUEUE_URL=http://localstack:4566/000000000000/match-team-events`
- `CMD` com `php artisan serve --host=0.0.0.0 --port=8002`

- [ ] **Step 7: Commit**

```bash
git add match-service docker-compose.yml
git commit -m "feat(match-service): consume team events into known_teams projection"
```

---

### Task 14: Dockerfile, API e worker do `match-service`

**Files:**
- Create: `match-service/Dockerfile`
- Create: `match-service/docker/entrypoint.sh`
- Create: `match-service/docker/worker.sh`
- Modify: `docker-compose.yml`

**Interfaces:**
- Produces:
  - `match-service` (API) em `8002`.
  - `match-worker` sem porta HTTP, rodando em paralelo:
    - `outbox:relay --daemon` (publica eventos no SNS);
    - `events:consume-team` (consome `match-team-events`).

- [ ] **Step 1: Criar Dockerfile, entrypoint e worker**

Copiar `team-service/Dockerfile` e `team-service/docker/entrypoint.sh`, trocando a porta exposta para `8002`.

`match-service/docker/worker.sh`:

```bash
#!/usr/bin/env bash
set -e

until php -r "new PDO('pgsql:host='.getenv('DB_HOST').';dbname='.getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));" >/dev/null 2>&1; do
  echo "Waiting for database..."
  sleep 2
done

php artisan outbox:relay --daemon &
RELAY_PID=$!

php artisan events:consume-team &
CONSUMER_PID=$!

trap 'kill "$RELAY_PID" "$CONSUMER_PID" 2>/dev/null || true' TERM INT

wait -n

kill "$RELAY_PID" "$CONSUMER_PID" 2>/dev/null || true
exit 1
```

Adicionar ao Dockerfile:

```dockerfile
COPY docker/worker.sh /usr/local/bin/worker.sh
RUN chmod +x /usr/local/bin/worker.sh
```

- [ ] **Step 2: Adicionar API e worker ao Compose**

```yaml
  match-service:
    build:
      context: ./match-service
    container_name: futsal-match-service
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: match_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
      AWS_DEFAULT_REGION: us-east-1
      AWS_ENDPOINT_URL: http://localstack:4566
      MATCH_EVENTS_TOPIC_ARN: arn:aws:sns:us-east-1:000000000000:futsal-match-events.fifo
      TEAM_EVENTS_QUEUE_URL: http://localstack:4566/000000000000/match-team-events
      INTERNAL_HMAC_SECRET: local-secret
    ports:
      - "8002:8002"
    volumes:
      - ./match-service:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      localstack:
        condition: service_healthy

  match-worker:
    build:
      context: ./match-service
    container_name: futsal-match-worker
    entrypoint: ["/usr/local/bin/worker.sh"]
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: match_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
      AWS_DEFAULT_REGION: us-east-1
      AWS_ENDPOINT_URL: http://localstack:4566
      MATCH_EVENTS_TOPIC_ARN: arn:aws:sns:us-east-1:000000000000:futsal-match-events.fifo
      TEAM_EVENTS_QUEUE_URL: http://localstack:4566/000000000000/match-team-events
      INTERNAL_HMAC_SECRET: local-secret
    volumes:
      - ./match-service:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      localstack:
        condition: service_healthy
```

O `match-worker` **não tem `ports`**: ele só roda processos de fila/outbox.

- [ ] **Step 3: Subir e validar**

```bash
docker compose up -d --build match-service match-worker
docker compose ps
curl -s http://localhost:8002/health
docker compose logs --tail=20 match-worker
```

Expected: `{"status":"ok"}` e dois containers `running` (API + worker).

- [ ] **Step 4: Commit**

```bash
git add match-service docker-compose.yml
git commit -m "chore(match-service): add docker image, api and worker"
```

---

### Task 15: Verificação da Phase 2

**Files:**
- Create: `scripts/sign.php`

**Interfaces:**
- Produces: utilitário de assinatura para chamadas manuais.

- [ ] **Step 1: Criar `scripts/sign.php`**

```php
<?php

declare(strict_types=1);

require __DIR__.'/../packages/contracts/vendor/autoload.php';

[$script, $method, $path, $body, $timestamp] = $argv + [null, 'GET', '/', '', (string) time()];

$signer = new Futsal\Contracts\Internal\RequestSigner(getenv('INTERNAL_HMAC_SECRET') ?: 'local-secret');

echo $signer->sign($method, $path, $body, $timestamp), PHP_EOL;
echo $timestamp, PHP_EOL;
```

- [ ] **Step 2: Rodar todos os testes do `match-service`**

```bash
docker compose exec match-service php artisan test
```

Expected: todos PASS.

- [ ] **Step 3: Validar fluxo de partida via HTTP**

```bash
TS=$(date +%s)
SIG=$(php scripts/sign.php POST /matches '{"home_team_id":"<HOME>","away_team_id":"<AWAY>","scheduled_at":"2026-11-12T20:00:00+00:00"}' "$TS" | head -1)
curl -s -X POST http://localhost:8002/matches \
  -H 'Content-Type: application/json' \
  -H 'X-User-Id: 00000000-0000-0000-0000-000000000001' \
  -H 'X-Request-Id: 11111111-1111-4111-8111-111111111111' \
  -H 'X-Correlation-Id: 22222222-2222-4222-8222-222222222222' \
  -H "X-Internal-Timestamp: $TS" \
  -H "X-Signature: $SIG" \
  -d '{"home_team_id":"<HOME>","away_team_id":"<AWAY>","scheduled_at":"2026-11-12T20:00:00+00:00"}'
```

Repetir para `start`, `goals`, `finish` com os paths e corpos correspondentes.

- [ ] **Step 4: Verificar eventos, outbox e publicação**

```bash
docker compose exec postgres psql -U futsal -d match_db -c 'select aggregate_id, event_type, aggregate_version from domain_events order by global_position;'
docker compose exec postgres psql -U futsal -d match_db -c 'select status, topic from outbox_events;'
docker compose logs --tail=20 match-worker
docker compose exec localstack awslocal sqs receive-message --queue-url http://localhost:4566/000000000000/standings-match-events.fifo --max-number-of-messages 1
```

Expected:
- Eventos `match.scheduled`, `match.started`, `match.goal_scored`, `match.finished`.
- Outbox `published`.
- Mensagem `match.finished` na fila de classificação.

---

## Phase 3 — `standings-service`

### Task 16: Scaffold do `standings-service`

**Files:**
- Create: `standings-service/` (projeto Laravel)
- Create: `standings-service/database/migrations/2026_11_11_000001_create_standings_tables.php`
- Create: `standings-service/tests/TestCase.php`
- Modify: `standings-service/.env.example`

**Interfaces:**
- Produces:
  - Tabelas `team_standings`, `match_results` e `processed_events`.
  - Serviço de leitura sem event store próprio.

- [ ] **Step 1: Criar o projeto e dependências**

```bash
composer create-project laravel/laravel:^13.0 standings-service
cd standings-service
composer config repositories.contracts path ../packages/contracts
composer config repositories.event-sourcing path ../packages/event-sourcing
composer require futsal/contracts:@dev futsal/event-sourcing:@dev aws/aws-sdk-php:^3.0
```

- [ ] **Step 2: Criar a migration**

```bash
php artisan make:migration create_standings_tables
```

Conteúdo:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_standings', function (Blueprint $table): void {
            $table->uuid('team_id')->primary();
            $table->unsignedInteger('played')->default(0);
            $table->unsignedInteger('won')->default(0);
            $table->unsignedInteger('drawn')->default(0);
            $table->unsignedInteger('lost')->default(0);
            $table->unsignedInteger('goals_for')->default(0);
            $table->unsignedInteger('goals_against')->default(0);
            $table->integer('goal_difference')->default(0);
            $table->unsignedInteger('points')->default(0);
            $table->timestamps();
        });

        Schema::create('match_results', function (Blueprint $table): void {
            $table->uuid('match_id')->primary();
            $table->uuid('home_team_id');
            $table->uuid('away_team_id');
            $table->unsignedInteger('home_score');
            $table->unsignedInteger('away_score');
            $table->timestampTz('processed_at')->useCurrent();
        });

        Schema::create('processed_events', function (Blueprint $table): void {
            $table->string('consumer');
            $table->uuid('event_id');
            $table->timestampTz('processed_at')->useCurrent();

            $table->primary(['consumer', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_events');
        Schema::dropIfExists('match_results');
        Schema::dropIfExists('team_standings');
    }
};
```

- [ ] **Step 3: Configurar `.env.example`**

```dotenv
APP_NAME=standings-service
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=standings_db
DB_USERNAME=futsal
DB_PASSWORD=futsal

AWS_ACCESS_KEY_ID=test
AWS_SECRET_ACCESS_KEY=test
AWS_DEFAULT_REGION=us-east-1
AWS_ENDPOINT_URL=http://localstack:4566

STANDINGS_QUEUE_URL=http://localstack:4566/000000000000/standings-match-events.fifo
INTERNAL_HMAC_SECRET=local-secret
```

- [ ] **Step 4: Rodar migrations**

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh
```

- [ ] **Step 5: Commit**

```bash
git add standings-service
git commit -m "feat(standings-service): scaffold read model service"
```

---

### Task 17: Projeção de classificação com TDD

**Files:**
- Create: `standings-service/app/Application/Standings/StandingsProjector.php`
- Create: `standings-service/app/Application/Standings/Exceptions/StandingsException.php`
- Create: `standings-service/tests/Feature/StandingsProjectorTest.php`

**Interfaces:**
- Produces: `StandingsProjector::applyMatchResult(string $matchId, string $homeTeamId, string $awayTeamId, int $homeScore, int $awayScore): void`.

- [ ] **Step 1: Escrever os testes que falham**

`standings-service/tests/Feature/StandingsProjectorTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Standings\Exceptions\StandingsException;
use App\Application\Standings\StandingsProjector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StandingsProjectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_win_draw_and_loss_points(): void
    {
        $projector = $this->app->make(StandingsProjector::class);

        $projector->applyMatchResult((string) Str::uuid(), 'home', 'away', 3, 1);
        $projector->applyMatchResult((string) Str::uuid(), 'home', 'other', 2, 2);

        $home = DB::table('team_standings')->where('team_id', 'home')->first();
        $away = DB::table('team_standings')->where('team_id', 'away')->first();
        $other = DB::table('team_standings')->where('team_id', 'other')->first();

        $this->assertSame(4, (int) $home->points);
        $this->assertSame(2, (int) $home->played);
        $this->assertSame(1, (int) $home->won);
        $this->assertSame(1, (int) $home->drawn);
        $this->assertSame(5, (int) $home->goals_for);
        $this->assertSame(3, (int) $home->goals_against);
        $this->assertSame(2, (int) $home->goal_difference);

        $this->assertSame(0, (int) $away->points);
        $this->assertSame(1, (int) $away->lost);
        $this->assertSame(-2, (int) $away->goal_difference);

        $this->assertSame(1, (int) $other->points);
        $this->assertSame(1, (int) $other->drawn);
    }

    public function test_is_idempotent_by_match_id(): void
    {
        $projector = $this->app->make(StandingsProjector::class);
        $matchId = (string) Str::uuid();

        $projector->applyMatchResult($matchId, 'home', 'away', 1, 0);
        $projector->applyMatchResult($matchId, 'home', 'away', 1, 0);

        $home = DB::table('team_standings')->where('team_id', 'home')->first();

        $this->assertSame(1, (int) $home->played);
        $this->assertSame(3, (int) $home->points);
        $this->assertSame(1, DB::table('match_results')->count());
    }

    public function test_rejects_negative_score(): void
    {
        $this->expectException(StandingsException::class);

        $this->app->make(StandingsProjector::class)
            ->applyMatchResult((string) Str::uuid(), 'home', 'away', -1, 0);
    }
}
```

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd standings-service
php artisan test --filter=StandingsProjectorTest
```

Expected: FAIL — classe não existe.

- [ ] **Step 3: Implementar a projeção**

`standings-service/app/Application/Standings/Exceptions/StandingsException.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Standings\Exceptions;

use DomainException;

final class StandingsException extends DomainException {}
```

`standings-service/app/Application/Standings/StandingsProjector.php`:

```php
<?php

declare(strict_types=1);

namespace App\Application\Standings;

use App\Application\Standings\Exceptions\StandingsException;
use Illuminate\Support\Facades\DB;

final class StandingsProjector
{
    public function applyMatchResult(
        string $matchId,
        string $homeTeamId,
        string $awayTeamId,
        int $homeScore,
        int $awayScore,
    ): void {
        if ($homeScore < 0 || $awayScore < 0) {
            throw new StandingsException('Score cannot be negative');
        }

        if ($homeTeamId === $awayTeamId) {
            throw new StandingsException('Teams must be different');
        }

        DB::transaction(function () use ($matchId, $homeTeamId, $awayTeamId, $homeScore, $awayScore): void {
            $exists = DB::table('match_results')->where('match_id', $matchId)->exists();

            if ($exists) {
                return;
            }

            DB::table('match_results')->insert([
                'match_id' => $matchId,
                'home_team_id' => $homeTeamId,
                'away_team_id' => $awayTeamId,
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'processed_at' => now(),
            ]);

            $this->ensureTeam($homeTeamId);
            $this->ensureTeam($awayTeamId);

            $homeResult = $homeScore <=> $awayScore;
            $awayResult = $awayScore <=> $homeScore;

            $this->applyTeamResult($homeTeamId, $homeScore, $awayScore, $homeResult);
            $this->applyTeamResult($awayTeamId, $awayScore, $homeScore, $awayResult);
        });
    }

    private function ensureTeam(string $teamId): void
    {
        $exists = DB::table('team_standings')->where('team_id', $teamId)->exists();

        if (! $exists) {
            DB::table('team_standings')->insert([
                'team_id' => $teamId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function applyTeamResult(string $teamId, int $goalsFor, int $goalsAgainst, int $result): void
    {
        $row = DB::table('team_standings')->where('team_id', $teamId)->first();

        $won = $result === 1 ? 1 : 0;
        $drawn = $result === 0 ? 1 : 0;
        $lost = $result === -1 ? 1 : 0;

        DB::table('team_standings')->where('team_id', $teamId)->update([
            'played' => (int) $row->played + 1,
            'won' => (int) $row->won + $won,
            'drawn' => (int) $row->drawn + $drawn,
            'lost' => (int) $row->lost + $lost,
            'goals_for' => (int) $row->goals_for + $goalsFor,
            'goals_against' => (int) $row->goals_against + $goalsAgainst,
            'goal_difference' => (int) $row->goals_for + $goalsFor - ((int) $row->goals_against + $goalsAgainst),
            'points' => (int) $row->points + ($won * 3) + $drawn,
            'updated_at' => now(),
        ]);
    }
}
```

- [ ] **Step 4: Rodar e ver passar**

```bash
cd standings-service
php artisan test --filter=StandingsProjectorTest
```

Expected: 3 tests PASS.

- [ ] **Step 5: Commit**

```bash
git add standings-service
git commit -m "feat(standings-service): project standings from match results"
```

---

### Task 18: Consumo SQS, API de classificação e Docker do `standings-service`

**Files:**
- Create: `standings-service/app/Application/Standings/Handlers/SyncMatchResultsHandler.php`
- Create: `standings-service/app/Console/Commands/ConsumeMatchEventsCommand.php`
- Create: `standings-service/app/Http/Controllers/StandingsController.php`
- Create: `standings-service/app/Http/Middleware/VerifyInternalSignature.php`
- Create: `standings-service/tests/Feature/StandingsApiTest.php`
- Create: `standings-service/tests/Feature/SyncMatchResultsHandlerTest.php`
- Create: `standings-service/Dockerfile`
- Create: `standings-service/docker/entrypoint.sh`
- Create: `standings-service/docker/worker.sh`
- Modify: `standings-service/routes/api.php`
- Modify: `standings-service/bootstrap/app.php`
- Modify: `docker-compose.yml`

**Interfaces:**
- Consumes: `SqsEventConsumer`, `EventType::MATCH_FINISHED`, `StandingsProjector`.
- Produces:
  - `GET /standings` ordenado por pontos, saldo e gols pró.
  - `standings-worker` sem porta HTTP, executando `events:consume-match`.

- [ ] **Step 1: Escrever os testes que falham**

`standings-service/tests/Feature/SyncMatchResultsHandlerTest.php`:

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

final class SyncMatchResultsHandlerTest extends TestCase
{
    use RefreshDatabase;

    private function finishedEnvelope(string $matchId, string $eventId, int $homeScore = 3, int $awayScore = 1): EventEnvelope
    {
        return new EventEnvelope(
            eventId: $eventId,
            eventType: EventType::MATCH_FINISHED,
            eventVersion: 1,
            aggregateType: 'match',
            aggregateId: $matchId,
            aggregateVersion: 4,
            payload: [
                'match_id' => $matchId,
                'home_team_id' => 'home',
                'away_team_id' => 'away',
                'home_score' => $homeScore,
                'away_score' => $awayScore,
            ],
            metadata: [],
            occurredAt: new DateTimeImmutable(),
            producer: 'match-service',
        );
    }

    public function test_projects_finished_match(): void
    {
        $matchId = (string) Str::uuid();

        $this->app->make(SyncMatchResultsHandler::class)
            ->handle($this->finishedEnvelope($matchId, (string) Str::uuid()));

        $this->assertDatabaseHas('team_standings', ['team_id' => 'home', 'points' => 3, 'played' => 1]);
        $this->assertDatabaseHas('team_standings', ['team_id' => 'away', 'points' => 0, 'played' => 1]);
        $this->assertDatabaseHas('match_results', ['match_id' => $matchId]);
    }

    public function test_ignores_duplicate_event_id(): void
    {
        $matchId = (string) Str::uuid();
        $eventId = (string) Str::uuid();
        $handler = $this->app->make(SyncMatchResultsHandler::class);

        $handler->handle($this->finishedEnvelope($matchId, $eventId));
        $handler->handle($this->finishedEnvelope($matchId, $eventId));

        $this->assertSame(1, DB::table('match_results')->count());
        $this->assertSame(1, DB::table('processed_events')->where('event_id', $eventId)->count());

        $home = DB::table('team_standings')->where('team_id', 'home')->first();
        $this->assertSame(1, (int) $home->played);
    }
}
```

`standings-service/tests/Feature/StandingsApiTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class StandingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_standings_ordered_by_points_and_goal_difference(): void
    {
        DB::table('team_standings')->insert([
            ['team_id' => 'a', 'played' => 1, 'won' => 1, 'drawn' => 0, 'lost' => 0, 'goals_for' => 3, 'goals_against' => 1, 'goal_difference' => 2, 'points' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => 'b', 'played' => 1, 'won' => 1, 'drawn' => 0, 'lost' => 0, 'goals_for' => 2, 'goals_against' => 0, 'goal_difference' => 2, 'points' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => 'c', 'played' => 1, 'won' => 1, 'drawn' => 0, 'lost' => 0, 'goals_for' => 4, 'goals_against' => 2, 'goal_difference' => 2, 'points' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->getJson('/standings', $this->internalHeaders('GET', '/standings'))
            ->assertOk()
            ->assertJsonPath('0.team_id', 'c')
            ->assertJsonPath('1.team_id', 'a')
            ->assertJsonPath('2.team_id', 'b');
    }
}
```

Adicionar o helper `internalHeaders` ao `standings-service/tests/TestCase.php` como no Task 8.

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd standings-service
php artisan test --filter=SyncMatchResultsHandlerTest
```

Expected: FAIL — classes não existem.

- [ ] **Step 3: Implementar o handler de consumo**

`standings-service/app/Application/Standings/Handlers/SyncMatchResultsHandler.php`:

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

            DB::table('processed_events')->insert([
                'consumer' => self::CONSUMER,
                'event_id' => $event->eventId,
                'processed_at' => now(),
            ]);
        });
    }
}
```

- [ ] **Step 4: Implementar comando, controller, middleware e rotas**

`standings-service/app/Console/Commands/ConsumeMatchEventsCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Standings\Handlers\SyncMatchResultsHandler;
use Futsal\EventSourcing\Consumer\SqsEventConsumer;
use Illuminate\Console\Command;

final class ConsumeMatchEventsCommand extends Command
{
    protected $signature = 'events:consume-match {--once}';

    protected $description = 'Consome resultados de partidas e atualiza a classificação';

    public function handle(SqsEventConsumer $consumer, SyncMatchResultsHandler $handler): int
    {
        $queueUrl = (string) env('STANDINGS_QUEUE_URL');

        do {
            $count = $consumer->consume($queueUrl, $handler);
            $this->info("Processed {$count} events");
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
```

`standings-service/app/Http/Controllers/StandingsController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class StandingsController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = DB::table('team_standings')
            ->orderByDesc('points')
            ->orderByDesc('goal_difference')
            ->orderByDesc('goals_for')
            ->orderBy('team_id')
            ->get()
            ->map(fn ($row): array => [
                'team_id' => (string) $row->team_id,
                'played' => (int) $row->played,
                'won' => (int) $row->won,
                'drawn' => (int) $row->drawn,
                'lost' => (int) $row->lost,
                'goals_for' => (int) $row->goals_for,
                'goals_against' => (int) $row->goals_against,
                'goal_difference' => (int) $row->goal_difference,
                'points' => (int) $row->points,
            ]);

        return response()->json($rows);
    }
}
```

`standings-service/routes/api.php`:

```php
Route::get('/health', fn () => response()->json(['status' => 'ok']));

Route::middleware('internal')->group(function (): void {
    Route::get('/standings', [StandingsController::class, 'index']);
});
```

Registrar `VerifyInternalSignature`, binding do `RequestSigner` e render de `DomainException` como no Task 8. Registrar `EventSourcingServiceProvider` (SqsClient) como no Task 10.

- [ ] **Step 5: Rodar os testes**

```bash
cd standings-service
php artisan test
```

Expected: todos PASS.

- [ ] **Step 6: Criar Dockerfile, worker e adicionar ao Compose**

Copiar Dockerfile/entrypoint do `team-service` com porta `8003`.

`standings-service/docker/worker.sh`:

```bash
#!/usr/bin/env bash
set -e

until php -r "new PDO('pgsql:host='.getenv('DB_HOST').';dbname='.getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));" >/dev/null 2>&1; do
  echo "Waiting for database..."
  sleep 2
done

exec php artisan events:consume-match
```

Adicionar ao Dockerfile:

```dockerfile
COPY docker/worker.sh /usr/local/bin/worker.sh
RUN chmod +x /usr/local/bin/worker.sh
```

Adicionar ao Compose:

```yaml
  standings-service:
    build:
      context: ./standings-service
    container_name: futsal-standings-service
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: standings_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
      AWS_DEFAULT_REGION: us-east-1
      AWS_ENDPOINT_URL: http://localstack:4566
      STANDINGS_QUEUE_URL: http://localstack:4566/000000000000/standings-match-events.fifo
      INTERNAL_HMAC_SECRET: local-secret
    ports:
      - "8003:8003"
    volumes:
      - ./standings-service:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      localstack:
        condition: service_healthy

  standings-worker:
    build:
      context: ./standings-service
    container_name: futsal-standings-worker
    entrypoint: ["/usr/local/bin/worker.sh"]
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: standings_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      AWS_ACCESS_KEY_ID: test
      AWS_SECRET_ACCESS_KEY: test
      AWS_DEFAULT_REGION: us-east-1
      AWS_ENDPOINT_URL: http://localstack:4566
      STANDINGS_QUEUE_URL: http://localstack:4566/000000000000/standings-match-events.fifo
      INTERNAL_HMAC_SECRET: local-secret
    volumes:
      - ./standings-service:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      localstack:
        condition: service_healthy
```

O `standings-worker` **não tem `ports`**: ele só consome a fila SQS.

- [ ] **Step 7: Subir e validar**

```bash
docker compose up -d --build standings-service standings-worker
curl -s http://localhost:8003/health
```

Expected: `{"status":"ok"}`.

- [ ] **Step 8: Commit**

```bash
git add standings-service docker-compose.yml
git commit -m "feat(standings-service): consume match results and expose standings api"
```

---

### Task 18b: Exportação de eventos e `standings:rebuild`

**Files:**
- Create: `match-service/app/Http/Controllers/InternalEventExportController.php`
- Modify: `match-service/routes/api.php`
- Create: `standings-service/app/Console/Commands/RebuildStandingsCommand.php`
- Create: `standings-service/tests/Feature/RebuildStandingsCommandTest.php`
- Modify: `standings-service/config/services.php`
- Modify: `standings-service/.env.example`

**Interfaces:**
- Consumes: `GET /internal/events?after=<position>&limit=1000` do `match-service`.
- Produces: `php artisan standings:rebuild`.

- [ ] **Step 1: Criar o endpoint de exportação no `match-service`**

`match-service/app/Http/Controllers/InternalEventExportController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InternalEventExportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $after = (int) $request->query('after', 0);
        $limit = min(1000, max(1, (int) $request->query('limit', 1000)));

        $events = DB::table('domain_events')
            ->where('global_position', '>', $after)
            ->orderBy('global_position')
            ->limit($limit)
            ->get()
            ->map(fn ($row): array => [
                'global_position' => (int) $row->global_position,
                'event_id' => (string) $row->id,
                'event_type' => (string) $row->event_type,
                'event_version' => (int) $row->event_version,
                'aggregate_type' => (string) $row->aggregate_type,
                'aggregate_id' => (string) $row->aggregate_id,
                'aggregate_version' => (int) $row->aggregate_version,
                'payload' => json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR),
                'metadata' => json_decode((string) $row->metadata, true, 512, JSON_THROW_ON_ERROR),
                'occurred_at' => (string) $row->occurred_at,
                'producer' => (string) $row->producer,
            ]);

        return response()->json(['events' => $events]);
    }
}
```

Adicionar em `match-service/routes/api.php`, dentro do grupo `internal`:

```php
Route::get('/internal/events', [InternalEventExportController::class, 'index']);
```

- [ ] **Step 2: Escrever o teste do rebuild**

`standings-service/tests/Feature/RebuildStandingsCommandTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RebuildStandingsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_rebuilds_from_match_service_event_export(): void
    {
        DB::table('team_standings')->insert([
            'team_id' => 'stale',
            'points' => 99,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            '*match-service:8002/internal/events*' => Http::response([
                'events' => [
                    [
                        'global_position' => 1,
                        'event_id' => 'e1',
                        'event_type' => 'match.finished',
                        'event_version' => 1,
                        'aggregate_type' => 'match',
                        'aggregate_id' => 'm1',
                        'aggregate_version' => 4,
                        'payload' => [
                            'match_id' => 'm1',
                            'home_team_id' => 'home',
                            'away_team_id' => 'away',
                            'home_score' => 2,
                            'away_score' => 0,
                        ],
                        'metadata' => [],
                        'occurred_at' => '2026-11-11T10:00:00+00:00',
                        'producer' => 'match-service',
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('standings:rebuild')->assertExitCode(0);

        $this->assertDatabaseMissing('team_standings', ['team_id' => 'stale']);
        $this->assertDatabaseHas('team_standings', ['team_id' => 'home', 'points' => 3]);
        $this->assertDatabaseHas('team_standings', ['team_id' => 'away', 'points' => 0]);
    }
}
```

- [ ] **Step 3: Implementar o comando de rebuild**

Configurar `standings-service/config/services.php`:

```php
'match' => [
    'url' => env('MATCH_SERVICE_URL', 'http://match-service:8002'),
],
```

Adicionar `MATCH_SERVICE_URL=http://match-service:8002` ao `.env.example`.

`standings-service/app/Console/Commands/RebuildStandingsCommand.php`:

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Standings\StandingsProjector;
use Futsal\Contracts\Internal\RequestSigner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class RebuildStandingsCommand extends Command
{
    protected $signature = 'standings:rebuild';

    protected $description = 'Reconstrói a classificação a partir do event store de partidas';

    public function handle(StandingsProjector $projector, RequestSigner $signer): int
    {
        DB::transaction(function (): void {
            DB::table('match_results')->delete();
            DB::table('team_standings')->delete();
        });

        $after = 0;

        do {
            $path = '/internal/events';
            $timestamp = (string) time();
            $signature = $signer->sign('GET', $path, '', $timestamp);

            $response = Http::withHeaders([
                'X-User-Id' => '00000000-0000-0000-0000-000000000000',
                'X-Request-Id' => (string) \Illuminate\Support\Str::uuid(),
                'X-Correlation-Id' => (string) \Illuminate\Support\Str::uuid(),
                'X-Internal-Timestamp' => $timestamp,
                'X-Signature' => $signature,
            ])->get(rtrim((string) config('services.match.url'), '/').$path, [
                'after' => $after,
                'limit' => 1000,
            ]);

            $response->throw();

            $events = $response->json('events', []);

            foreach ($events as $event) {
                $after = (int) $event['global_position'];

                if ($event['event_type'] !== 'match.finished') {
                    continue;
                }

                $projector->applyMatchResult(
                    (string) $event['payload']['match_id'],
                    (string) $event['payload']['home_team_id'],
                    (string) $event['payload']['away_team_id'],
                    (int) $event['payload']['home_score'],
                    (int) $event['payload']['away_score'],
                );
            }
        } while (count($events) === 1000);

        $this->info('Standings rebuilt');

        return self::SUCCESS;
    }
}
```

Registrar o binding do `RequestSigner` no `standings-service/app/Providers/AppServiceProvider.php` como no Task 8.

- [ ] **Step 4: Rodar o teste**

```bash
cd standings-service
php artisan test --filter=RebuildStandingsCommandTest
```

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add match-service standings-service
git commit -m "feat(standings): export events and rebuild projection"
```

---

### Task 19: Verificação da Phase 3

- [ ] **Step 1: Publicar um evento `match.finished` no SNS**

```bash
NOW=$(date -u +%Y-%m-%dT%H:%M:%S.000000+00:00)
MATCH_ID=$(cat /proc/sys/kernel/random/uuid)
EVENT_ID=$(cat /proc/sys/kernel/random/uuid)

docker compose exec localstack awslocal sns publish \
  --topic-arn arn:aws:sns:us-east-1:000000000000:futsal-match-events.fifo \
  --message "{\"event_id\":\"$EVENT_ID\",\"event_type\":\"match.finished\",\"event_version\":1,\"aggregate_type\":\"match\",\"aggregate_id\":\"$MATCH_ID\",\"aggregate_version\":4,\"payload\":{\"match_id\":\"$MATCH_ID\",\"home_team_id\":\"team-home\",\"away_team_id\":\"team-away\",\"home_score\":2,\"away_score\":1},\"metadata\":{},\"occurred_at\":\"$NOW\",\"producer\":\"manual\"}" \
  --message-group-id "$MATCH_ID" \
  --message-deduplication-id "$EVENT_ID"
```

- [ ] **Step 2: Confirmar o consumo**

```bash
sleep 5
docker compose logs --tail=20 standings-worker
docker compose exec postgres psql -U futsal -d standings_db -c 'select team_id, played, points, goal_difference from team_standings order by points desc;'
```

Expected: `team-home` com 3 pontos e `team-away` com 0.

- [ ] **Step 3: Validar a API**

```bash
TS=$(date +%s)
SIG=$(php scripts/sign.php GET /standings '' "$TS" | head -1)
curl -s http://localhost:8003/standings \
  -H 'X-User-Id: 00000000-0000-0000-0000-000000000001' \
  -H 'X-Request-Id: 11111111-1111-4111-8111-111111111111' \
  -H 'X-Correlation-Id: 22222222-2222-4222-8222-222222222222' \
  -H "X-Internal-Timestamp: $TS" \
  -H "X-Signature: $SIG"
```

Expected: JSON com `team-home` em primeiro.

- [ ] **Step 4: Verificar idempotência**

```bash
docker compose exec localstack awslocal sqs receive-message --queue-url http://localhost:4566/000000000000/standings-match-events.fifo --max-number-of-messages 0
docker compose exec postgres psql -U futsal -d standings_db -c 'select count(*) from match_results;'
```

Expected: `match_results` com 1 registro; reprocessar o mesmo `event_id` não altera pontos.

---

## Phase 4 — BFF

### Task 20: Cliente HTTP interno assinado no BFF

**Files:**
- Modify: `bff/composer.json`
- Modify: `bff/config/services.php`
- Create: `bff/app/Services/InternalClient.php`
- Create: `bff/app/Services/TeamServiceClient.php`
- Create: `bff/app/Services/MatchServiceClient.php`
- Create: `bff/app/Services/StandingsServiceClient.php`
- Create: `bff/tests/Feature/InternalClientTest.php`

**Interfaces:**
- Consumes: `Futsal\Contracts\Internal\RequestSigner`, `config('services.*')`.
- Produces:
  - `InternalClient::get/post/put/delete(string $service, string $path, array $payload = [], ?object $user = null)`.
  - Clients tipados por serviço.

- [ ] **Step 1: Adicionar o pacote de contratos ao BFF**

```bash
cd bff
composer config repositories.contracts path ../packages/contracts
composer require futsal/contracts:@dev
```

- [ ] **Step 2: Configurar os serviços**

Em `bff/config/services.php`:

```php
'internal' => [
    'secret' => env('INTERNAL_HMAC_SECRET', 'local-secret'),
    'team_url' => env('TEAM_SERVICE_URL', 'http://team-service:8001'),
    'match_url' => env('MATCH_SERVICE_URL', 'http://match-service:8002'),
    'standings_url' => env('STANDINGS_SERVICE_URL', 'http://standings-service:8003'),
],
```

Adicionar ao `bff/.env.example`:

```dotenv
TEAM_SERVICE_URL=http://team-service:8001
MATCH_SERVICE_URL=http://match-service:8002
STANDINGS_SERVICE_URL=http://standings-service:8003
INTERNAL_HMAC_SECRET=local-secret
```

- [ ] **Step 3: Escrever o teste que falha**

`bff/tests/Feature/InternalClientTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\InternalClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InternalClientTest extends TestCase
{
    public function test_signs_internal_request_with_identity_headers(): void
    {
        Http::fake(['*team-service:8001/*' => Http::response(['id' => 't1'], 200)]);

        $user = new class {
            public string $id = '00000000-0000-0000-0000-000000000001';
        };

        $response = $this->app->make(InternalClient::class)->get('team', '/teams', [], $user);

        $response->assertOk()->assertJsonPath('id', 't1');

        Http::assertSent(function ($request): bool {
            return $request->hasHeader('X-User-Id')
                && $request->hasHeader('X-Request-Id')
                && $request->hasHeader('X-Correlation-Id')
                && $request->hasHeader('X-Internal-Timestamp')
                && $request->hasHeader('X-Signature');
        });
    }
}
```

- [ ] **Step 4: Implementar `InternalClient` e clients**

`bff/app/Services/InternalClient.php`:

```php
<?php

declare(strict_types=1);

namespace App\Services;

use Futsal\Contracts\Internal\RequestSigner;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class InternalClient
{
    public function __construct(private readonly RequestSigner $signer) {}

    public function get(string $service, string $path, array $query = [], ?object $user = null): Response
    {
        return $this->request('GET', $service, $path, $query, $user, true);
    }

    public function post(string $service, string $path, array $payload = [], ?object $user = null): Response
    {
        return $this->request('POST', $service, $path, $payload, $user);
    }

    public function put(string $service, string $path, array $payload = [], ?object $user = null): Response
    {
        return $this->request('PUT', $service, $path, $payload, $user);
    }

    public function delete(string $service, string $path, ?object $user = null): Response
    {
        return $this->request('DELETE', $service, $path, [], $user);
    }

    private function request(string $method, string $service, string $path, array $data, ?object $user, bool $asQuery = false): Response
    {
        $base = (string) config("services.internal.{$service}_url");
        $timestamp = (string) time();
        $body = $method === 'GET' || $method === 'DELETE' ? '' : json_encode($data, JSON_THROW_ON_ERROR);
        $signature = $this->signer->sign($method, $path, $body, $timestamp);

        $request = Http::withHeaders([
            'X-User-Id' => $user?->id ?? '00000000-0000-0000-0000-000000000000',
            'X-Request-Id' => (string) Str::uuid(),
            'X-Correlation-Id' => (string) Str::uuid(),
            'X-Internal-Timestamp' => $timestamp,
            'X-Signature' => $signature,
            'Accept' => 'application/json',
        ]);

        if ($asQuery) {
            return $request->get($base.$path, $data);
        }

        return $request
            ->withHeaders(['Content-Type' => 'application/json'])
            ->send($method, $base.$path, $body === '' ? [] : ['body' => $body]);
    }
}
```

Registrar o binding do `RequestSigner` no `bff/app/Providers/AppServiceProvider.php`:

```php
$this->app->singleton(\Futsal\Contracts\Internal\RequestSigner::class, fn () => new \Futsal\Contracts\Internal\RequestSigner(
    (string) config('services.internal.secret'),
));
```

`TeamServiceClient`, `MatchServiceClient` e `StandingsServiceClient` expõem métodos finos que chamam `InternalClient` com o serviço correto.

- [ ] **Step 5: Rodar o teste**

```bash
cd bff
php artisan test --filter=InternalClientTest
```

Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add bff
git commit -m "feat(bff): add signed internal http client"
```

---

### Task 21: Rotas públicas do BFF, aliases e agregação de classificação

**Files:**
- Modify: `bff/routes/api.php`
- Modify: `bff/app/Http/Controllers/TeamController.php`
- Modify: `bff/app/Http/Controllers/PlayersController.php`
- Modify: `bff/app/Http/Controllers/TeamMatchController.php`
- Modify: `bff/app/Http/Controllers/TeamClassificationController.php`
- Create: `bff/tests/Feature/BffTeamsTest.php`
- Create: `bff/tests/Feature/BffStandingsTest.php`

**Interfaces:**
- Consumes: `TeamServiceClient`, `MatchServiceClient`, `StandingsServiceClient`, `auth:api`.
- Produces:
  - Rotas canônicas `/api/teams`, `/api/players`, `/api/matches`, `/api/standings`.
  - Aliases somente leitura `/api/team`, `/api/teamMatch`, `/api/teamClassification`.

- [ ] **Step 1: Escrever os testes que falham**

`bff/tests/Feature/BffTeamsTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class BffTeamsTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_teams_through_team_service(): void
    {
        Passport::actingAs(User::factory()->create());

        Http::fake([
            '*team-service:8001/teams*' => Http::response([
                'data' => [['id' => 't1', 'name' => 'Tigers', 'active' => true]],
            ], 200),
        ]);

        $this->getJson('/api/teams')
            ->assertOk()
            ->assertJsonPath('data.0.id', 't1');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/teams'));
    }

    public function test_creates_team_through_team_service(): void
    {
        Passport::actingAs(User::factory()->create());

        Http::fake([
            '*team-service:8001/teams' => Http::response(['id' => 't1', 'name' => 'Tigers', 'active' => true], 201),
        ]);

        $this->postJson('/api/teams', ['name' => 'Tigers'])
            ->assertCreated()
            ->assertJsonPath('name', 'Tigers');
    }

    public function test_legacy_team_alias_is_read_only(): void
    {
        Passport::actingAs(User::factory()->create());

        Http::fake([
            '*team-service:8001/teams*' => Http::response(['data' => []], 200),
        ]);

        $this->getJson('/api/team')->assertOk();
        $this->postJson('/api/team', ['name' => 'Tigers'])->assertStatus(405);
    }
}
```

`bff/tests/Feature/BffStandingsTest.php`:

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class BffStandingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_enriches_standings_with_team_names(): void
    {
        Passport::actingAs(User::factory()->create());

        Http::fake([
            '*standings-service:8003/standings' => Http::response([
                ['team_id' => 't1', 'played' => 1, 'won' => 1, 'drawn' => 0, 'lost' => 0, 'goals_for' => 2, 'goals_against' => 0, 'goal_difference' => 2, 'points' => 3],
            ], 200),
            '*team-service:8001/teams*' => Http::response([
                'data' => [['id' => 't1', 'name' => 'Tigers']],
            ], 200),
        ]);

        $this->getJson('/api/standings')
            ->assertOk()
            ->assertJsonPath('0.team_id', 't1')
            ->assertJsonPath('0.team_name', 'Tigers');
    }

    public function test_legacy_classification_alias_is_read_only(): void
    {
        Passport::actingAs(User::factory()->create());

        Http::fake([
            '*standings-service:8003/standings' => Http::response([], 200),
            '*team-service:8001/teams*' => Http::response(['data' => []], 200),
        ]);

        $this->getJson('/api/teamClassification')->assertOk();
        $this->postJson('/api/teamClassification', [])->assertStatus(405);
        $this->putJson('/api/teamClassification/t1', [])->assertStatus(405);
        $this->deleteJson('/api/teamClassification/t1')->assertStatus(405);
    }
}
```

- [ ] **Step 2: Rodar e ver falhar**

```bash
cd bff
php artisan test --filter=BffTeamsTest
php artisan test --filter=BffStandingsTest
```

Expected: FAIL — rotas/controllers ainda usam os serviços antigos.

- [ ] **Step 3: Reescrever os controllers como adaptadores finos**

Cada controller passa a receber `InternalClient` no construtor:

```php
public function __construct(private readonly \App\Services\InternalClient $client) {}
```

`TeamController`:

```php
public function index(Request $request): JsonResponse
{
    $response = $this->client->get('team', '/teams', $request->only(['per_page', 'page']), $request->user());

    return response()->json($response->json(), $response->status());
}

public function show(Request $request, string $id): JsonResponse
{
    $response = $this->client->get('team', "/teams/{$id}", [], $request->user());

    return response()->json($response->json(), $response->status());
}

public function store(Request $request): JsonResponse
{
    $data = $request->validate(['name' => 'required|string|max:255']);
    $response = $this->client->post('team', '/teams', $data, $request->user());

    return response()->json($response->json(), $response->status());
}

public function update(Request $request, string $id): JsonResponse
{
    $data = $request->validate(['name' => 'required|string|max:255']);
    $response = $this->client->put('team', "/teams/{$id}", $data, $request->user());

    return response()->json($response->json(), $response->status());
}

public function destroy(Request $request, string $id): JsonResponse
{
    $response = $this->client->delete('team', "/teams/{$id}", $request->user());

    return response()->json($response->json(), $response->status());
}
```

`PlayersController`: adaptar para `/players` e `/players/{id}`. O `store` envia `team_id` no corpo, que o `team-service` aceita na rota plana (ver seção de conformidade no fim do plano).

`TeamMatchController`: `index`/`show` chamam `/matches`; `store`/`update`/`destroy` são removidos da API pública (aliases antigos somente leitura).

`TeamClassificationController`: apenas `index` e `show`; `index` chama `/standings` e enriquece com nomes dos times obtidos de `/teams`; `show` filtra por `team_id`.

- [ ] **Step 4: Atualizar as rotas**

`bff/routes/api.php`, dentro de `auth:api`:

```php
Route::get('teams', [TeamController::class, 'index']);
Route::get('teams/{id}', [TeamController::class, 'show']);
Route::post('teams', [TeamController::class, 'store']);
Route::put('teams/{id}', [TeamController::class, 'update']);
Route::delete('teams/{id}', [TeamController::class, 'destroy']);

Route::get('players', [PlayersController::class, 'index']);
Route::get('players/{id}', [PlayersController::class, 'show']);
Route::post('players', [PlayersController::class, 'store']);
Route::put('players/{id}', [PlayersController::class, 'update']);
Route::delete('players/{id}', [PlayersController::class, 'destroy']);

Route::get('matches', [TeamMatchController::class, 'index']);
Route::get('matches/{id}', [TeamMatchController::class, 'show']);
Route::post('matches', [TeamMatchController::class, 'store']);
Route::post('matches/{id}/start', [TeamMatchController::class, 'start']);
Route::post('matches/{id}/goals', [TeamMatchController::class, 'goal']);
Route::post('matches/{id}/finish', [TeamMatchController::class, 'finish']);
Route::post('matches/{id}/cancel', [TeamMatchController::class, 'cancel']);

Route::get('standings', [TeamClassificationController::class, 'index']);
Route::get('standings/{teamId}', [TeamClassificationController::class, 'show']);

Route::get('team', [TeamController::class, 'index']);
Route::get('team/{id}', [TeamController::class, 'show']);
Route::get('teamMatch', [TeamMatchController::class, 'index']);
Route::get('teamMatch/{id}', [TeamMatchController::class, 'show']);
Route::get('teamClassification', [TeamClassificationController::class, 'index']);
Route::get('teamClassification/{id}', [TeamClassificationController::class, 'show']);
```

- [ ] **Step 4b: Adicionar o BFF ao Compose**

Em `docker-compose.yml`:

```yaml
  bff:
    build:
      context: ./bff
    container_name: futsal-bff
    environment:
      APP_ENV: local
      APP_KEY: base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
      DB_CONNECTION: pgsql
      DB_HOST: postgres
      DB_PORT: 5432
      DB_DATABASE: bff_db
      DB_USERNAME: futsal
      DB_PASSWORD: futsal
      TEAM_SERVICE_URL: http://team-service:8001
      MATCH_SERVICE_URL: http://match-service:8002
      STANDINGS_SERVICE_URL: http://standings-service:8003
      INTERNAL_HMAC_SECRET: local-secret
      RUN_SEED: "true"
    ports:
      - "8000:80"
    volumes:
      - ./bff:/var/www/html
    depends_on:
      postgres:
        condition: service_healthy
      team-service:
        condition: service_started
      match-service:
        condition: service_started
      standings-service:
        condition: service_started
```

- [ ] **Step 5: Rodar os testes do BFF**

```bash
cd bff
php artisan test --filter=BffTeamsTest
php artisan test --filter=BffStandingsTest
php artisan test --filter=InternalClientTest
```

Expected: todos PASS.

- [ ] **Step 6: Commit**

```bash
git add bff
git commit -m "feat(bff): proxy domain services and expose read-only aliases"
```

---

### Task 22: Verificação da Phase 4

- [ ] **Step 1: Subir a stack completa**

```bash
docker compose up -d --build
docker compose ps
```

Expected: `bff`, `team-service`, `match-service`, `standings-service` e workers `running`.

- [ ] **Step 2: Autenticar no BFF**

```bash
TOKEN=$(curl -s -X POST http://localhost:8000/api/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"password"}' | jq -r '.access_token')
```

Expected: token não vazio.

- [ ] **Step 3: Validar proxy de times**

```bash
curl -s http://localhost:8000/api/teams -H "Authorization: Bearer $TOKEN"
curl -s http://localhost:8000/api/team -H "Authorization: Bearer $TOKEN"
```

Expected: ambos retornam a lista do `team-service`.

- [ ] **Step 4: Validar escrita removida na classificação**

```bash
curl -s -o /dev/null -w '%{http_code}\n' -X POST http://localhost:8000/api/teamClassification \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{}'
```

Expected: `405`.

- [ ] **Step 5: Commit**

```bash
git add .
git commit -m "test(bff): verify phase 4 integration"
```

---

## Phase 5 — E2E, documentação e limpeza

### Task 23: Teste E2E do fluxo completo

**Files:**
- Create: `tests/e2e/full-flow.sh`

**Interfaces:**
- Consumes: BFF em `http://localhost:8000`, serviços internos.
- Produces: script reprodutível que valida o fluxo ponta a ponta.

- [ ] **Step 1: Criar `tests/e2e/full-flow.sh`**

```bash
#!/usr/bin/env bash
set -euo pipefail

BASE=http://localhost:8000/api
TOKEN=$(curl -s -X POST "$BASE/login" \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"password"}' | jq -r '.access_token')

AUTH=(-H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json')

HOME_ID=$(curl -s -X POST "$BASE/teams" "${AUTH[@]}" -d '{"name":"Home FC"}' | jq -r '.id')
AWAY_ID=$(curl -s -X POST "$BASE/teams" "${AUTH[@]}" -d '{"name":"Away FC"}' | jq -r '.id')

HOME_PLAYER=$(curl -s -X POST "$BASE/players" "${AUTH[@]}" \
  -d "{\"team_id\":\"$HOME_ID\",\"name\":\"Home Player\",\"jersey_number\":10}" | jq -r '.id')

MATCH_ID=$(curl -s -X POST "$BASE/matches" "${AUTH[@]}" \
  -d "{\"home_team_id\":\"$HOME_ID\",\"away_team_id\":\"$AWAY_ID\",\"scheduled_date\":\"2026-11-20\",\"start_time\":\"20:00\",\"end_time\":\"21:00\"}" | jq -r '.id')

curl -s -X POST "$BASE/matches/$MATCH_ID/start" "${AUTH[@]}" > /dev/null
curl -s -X POST "$BASE/matches/$MATCH_ID/goals" "${AUTH[@]}" \
  -d "{\"team_id\":\"$HOME_ID\",\"player_id\":\"$HOME_PLAYER\",\"minute\":5,\"own_goal\":false}" > /dev/null
curl -s -X POST "$BASE/matches/$MATCH_ID/goals" "${AUTH[@]}" \
  -d "{\"team_id\":\"$HOME_ID\",\"player_id\":\"$HOME_PLAYER\",\"minute\":12,\"own_goal\":false}" > /dev/null
curl -s -X POST "$BASE/matches/$MATCH_ID/finish" "${AUTH[@]}" > /dev/null

for i in $(seq 1 30); do
  POINTS=$(curl -s "$BASE/standings" -H "Authorization: Bearer $TOKEN" | jq -r ".[] | select(.team_id==\"$HOME_ID\") | .points // 0")
  if [ "$POINTS" = "3" ]; then
    echo "OK: standings updated"
    exit 0
  fi
  sleep 2
done

echo "FAIL: standings not updated"
exit 1
```

- [ ] **Step 2: Rodar o E2E**

```bash
chmod +x tests/e2e/full-flow.sh
docker compose up -d
./tests/e2e/full-flow.sh
```

Expected: `OK: standings updated`.

- [ ] **Step 3: Validar estados intermediários**

```bash
docker compose exec postgres psql -U futsal -d team_db -c 'select count(*) from domain_events;'
docker compose exec postgres psql -U futsal -d match_db -c 'select event_type, count(*) from domain_events group by event_type;'
docker compose exec postgres psql -U futsal -d standings_db -c 'select * from team_standings;'
```

Expected: eventos de time, eventos de partida (`match.scheduled`, `match.started`, `match.goal_scored` x2, `match.finished`) e classificação com `Home FC` em primeiro.

- [ ] **Step 4: Commit**

```bash
git add tests/e2e/full-flow.sh
git commit -m "test(e2e): add full flow script"
```

---

### Task 24: README e documentação operacional

**Files:**
- Modify: `README.md`

**Interfaces:**
- Produces: documentação de arquitetura, setup, endpoints, testes e operação.

- [ ] **Step 1: Substituir o README raiz**

```markdown
# Futsal API

Monorepo event-sourced com BFF fino e três serviços de domínio.

## Arquitetura

- `bff/`: autenticação Passport, rotas públicas e agregação de leitura (somente API).
- `team-service/`: times e jogadores (event store + projeção) + `team-worker` de outbox.
- `match-service/`: partidas e regras de jogo + `match-worker` de outbox e consumo de times.
- `standings-service/`: classificação como projeção somente leitura + `standings-worker` de consumo de partidas.
- `packages/contracts/`: envelope de eventos e assinatura interna.
- `packages/event-sourcing/`: agregados, event store, outbox e consumo SQS.

Cada serviço de domínio usa a mesma imagem para dois containers:

- **API**: expõe HTTP e roda migrations.
- **Worker**: não expõe porta; roda apenas comandos de outbox/consumo de fila.

Fluxo de escrita:

1. BFF valida o token e assina a chamada interna.
2. Serviço de domínio valida a assinatura, carrega o agregado, grava eventos e outbox na mesma transação.
3. Worker de outbox publica no SNS.
4. SNS entrega no SQS.
5. `standings-worker` consome `match.finished` e atualiza `team_standings`.

## Requisitos

- Docker e Docker Compose
- PHP 8.5 e Composer (para rodar testes fora do container)

## Subir a stack

```bash
docker compose up -d --build
```

Serviços:

- BFF: `http://localhost:8000`
- team-service: `http://localhost:8001`
- match-service: `http://localhost:8002`
- standings-service: `http://localhost:8003`
- LocalStack: `http://localhost:4566`

Workers `team-worker`, `match-worker` e `standings-worker` não expõem portas.

## Bancos

`bff_db`, `team_db`, `match_db`, `standings_db`, `futsal_test_db` no PostgreSQL local.

## Endpoints públicos

- `POST /api/login`, `POST /api/logout`, `POST /api/user`
- `GET/POST /api/teams`, `GET/PUT/DELETE /api/teams/{id}`
- `GET/POST /api/players`, `GET/PUT/DELETE /api/players/{id}`
- `GET/POST /api/matches`, `GET /api/matches/{id}`
- `POST /api/matches/{id}/start`, `/goals`, `/finish`, `/cancel`
- `GET /api/standings`, `GET /api/standings/{team_id}`
- Aliases somente leitura: `/api/team`, `/api/teamMatch`, `/api/teamClassification`

## Testes

```bash
docker compose exec bff php artisan test
docker compose exec team-service php artisan test
docker compose exec match-service php artisan test
docker compose exec standings-service php artisan test
```

E2E:

```bash
./tests/e2e/full-flow.sh
```

## Operação

- Containers de worker (sem porta HTTP):
  - `team-worker`: `php artisan outbox:relay --daemon`.
  - `match-worker`: `outbox:relay --daemon` + `events:consume-team`.
  - `standings-worker`: `events:consume-match`.
- Reprojeção: `php artisan standings:rebuild`.
```

- [ ] **Step 2: Validar links e comandos**

```bash
docker compose config --quiet
php -l scripts/sign.php
```

Expected: sem erros.

- [ ] **Step 3: Commit**

```bash
git add README.md
git commit -m "docs: document monorepo architecture and operations"
```

---

### Task 25: Limpeza do legado e verificação final

**Files:**
- Delete: `bff/app/Services/Implementations/TeamService.php`
- Delete: `bff/app/Services/Implementations/TeamMatchService.php`
- Delete: `bff/app/Services/Implementations/TeamClassificationService.php`
- Delete: `bff/app/Services/Implementations/PlayersService.php`
- Delete: `bff/app/Services/Contracts/TeamServiceInterface.php`
- Delete: `bff/app/Services/Contracts/TeamMatchServiceInterface.php`
- Delete: `bff/app/Services/Contracts/TeamClassificationServiceInterface.php`
- Delete: `bff/app/Services/Contracts/PlayersServiceInterface.php`
- Delete: `bff/app/Models/Team.php`, `bff/app/Models/Players.php`, `bff/app/Models/TeamMatch.php`, `bff/app/Models/TeamClassification.php`
- Create: `bff/database/migrations/2026_11_11_000001_drop_legacy_domain_tables.php`
- Modify: `bff/app/Providers/AppServiceProvider.php`
- Modify: `bff/app/Http/Resources/*` (apenas se referenciarem models removidos)

**Interfaces:**
- Produces: BFF sem lógica de domínio; banco `bff_db` apenas com usuários/tokens.

- [ ] **Step 1: Remover serviços e models de domínio do BFF**

```bash
rm bff/app/Services/Implementations/TeamService.php \
   bff/app/Services/Implementations/TeamMatchService.php \
   bff/app/Services/Implementations/TeamClassificationService.php \
   bff/app/Services/Implementations/PlayersService.php \
   bff/app/Services/Contracts/TeamServiceInterface.php \
   bff/app/Services/Contracts/TeamMatchServiceInterface.php \
   bff/app/Services/Contracts/TeamClassificationServiceInterface.php \
   bff/app/Services/Contracts/PlayersServiceInterface.php

rm -f bff/app/Models/Team.php bff/app/Models/Players.php bff/app/Models/TeamMatch.php bff/app/Models/TeamClassification.php
```

- [ ] **Step 2: Criar migration para dropar tabelas legadas**

```bash
cd bff
php artisan make:migration drop_legacy_domain_tables
```

Conteúdo:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('team_classification');
        Schema::dropIfExists('team_match');
        Schema::dropIfExists('players');
        Schema::dropIfExists('teams');
    }

    public function down(): void
    {
        // Tabelas de domínio agora pertencem aos serviços; não recriar no BFF.
    }
};
```

- [ ] **Step 3: Ajustar bindings e imports**

Remover do `bff/app/Providers/AppServiceProvider.php` qualquer binding dos serviços/interfaces removidos. Remover imports nos controllers e resources que apontem para models/services apagados. Rodar:

```bash
cd bff
composer dump-autoload
php artisan test
```

Expected: suíte do BFF PASS.

- [ ] **Step 4: Rodar Pint em todo o monorepo**

```bash
cd packages/contracts && vendor/bin/pint --test
cd ../event-sourcing && vendor/bin/pint --test
cd ../../bff && vendor/bin/pint --test
cd ../team-service && vendor/bin/pint --test
cd ../match-service && vendor/bin/pint --test
cd ../standings-service && vendor/bin/pint --test
```

Expected: sem alterações pendentes.

- [ ] **Step 5: Rodar todas as suítes**

```bash
docker compose exec bff php artisan test
docker compose exec team-service php artisan test
docker compose exec match-service php artisan test
docker compose exec standings-service php artisan test
cd packages/contracts && vendor/bin/phpunit
cd ../event-sourcing && vendor/bin/phpunit
```

Expected: todas PASS.

- [ ] **Step 6: Validar E2E novamente**

```bash
./tests/e2e/full-flow.sh
```

Expected: `OK: standings updated`.

- [ ] **Step 7: Commit final**

```bash
git add .
git commit -m "refactor(bff): remove legacy domain logic and finalize event-sourced monorepo"
```

---

## Ajustes de conformidade com o spec

Itens já refletidos no plano:

- [x] `match-service`: status `in_progress` e `started_at` no payload de `match.started`.
- [x] `match-service`: `known_players` (id, team_id, active) alimentado pelos eventos `player.*`.
- [x] `match-service`: endpoint interno `GET /internal/events?after=<global_position>&limit=1000` (Task 18b).
- [x] `standings-service`: `php artisan standings:rebuild` (Task 18b).

Itens a aplicar durante a execução:

- [ ] `match-service`: `match.scheduled` deve carregar `scheduled_date`, `start_time` e `end_time`; validar `start_time < end_time` e sobreposição por time (configurável).
- [ ] `match-service`: `ScoreGoalHandler` valida que o jogador pertence ao time e está ativo em `known_players`.
- [ ] `team-service`: expor rotas planas `GET/POST /players`, `GET/PUT/DELETE /players/{id}` para o BFF, mantendo as aninhadas como alias.
- [ ] `standings-service`: adicionar `last_event_id` em `team_standings` e ordenar por `points`, `won`, `goal_difference`, `goals_for`.
- [ ] BFF: propagar `X-Correlation-Id` recebido do cliente; se ausente, gerar um novo.
- [ ] BFF: mapear `409` de conflito de estado/versão e `502/503` de indisponibilidade dos serviços.
- [ ] Times ainda não projetados no `match-service` devem retornar `409` com mensagem de sincronização pendente.

## Self-Review

- [ ] Cobertura das fases: fundação, infra, team, match, standings, BFF, E2E/documentação/limpeza.
- [ ] Todos os comandos usam caminhos relativos à raiz `futsal-api`.
- [ ] Nenhum passo depende de código não definido em task anterior.
- [ ] Nomes de eventos alinhados com `EventType`.
- [ ] Assinatura interna alinhada com `RequestSigner::sign(method, path, body, timestamp)`.
- [ ] Event store append-only e projeções reconstruíveis.
- [ ] Consumidores idempotentes via `processed_events`.
- [ ] Nenhuma regra de domínio no BFF.
