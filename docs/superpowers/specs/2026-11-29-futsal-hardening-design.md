# Spec: Endurecimento de concorrência, outbox, contratos e reprojeção

- Data: 2026-11-29
- Status: aprovado nos blocos A, B e C; aguardando revisão final
- Tipo: arquitetural (spec único para cinco melhorias correlatas)

## Contexto

O monorepo já possui BFF fino, três serviços de domínio, event sourcing com outbox transacional, SNS/SQS com DLQ e logs via OTel→Loki. O desenho cobre o fluxo feliz, mas cinco bordas ainda são frágeis: conflito otimista sem retry, relay de outbox sem claim exclusivo, `event_version` nunca validado, reprojeção parcial e ausência de CI/limpeza de legado.

Este spec resolve essas cinco bordas com mecanismos centralizados nos pacotes compartilhados, conforme decisão aprovada: retry, claim, versionamento e rebuild ficam em `packages/event-sourcing` (com a constante de versão em `packages/contracts`); cada serviço recebe apenas adapters e comandos finos.

## Objetivos

1. Transformar conflito de versão em retry transparente e, quando esgotado, em HTTP 409.
2. Garantir que duas instâncias do relay não publiquem a mesma linha da outbox, e dar saída às linhas `failed`.
3. Tornar `event_version` uma parte efetiva do contrato, com falha rápida e upcast.
4. Tornar a reprojeção atômica, retomável e disponível para os três serviços, sem dependência HTTP.
5. Estabelecer CI, remover código morto do BFF e impedir segredos de desenvolvimento em produção.

## Limites do spec

- Novas funcionalidades de domínio ou mudança de endpoints públicos.
- Prometheus, backend de tracing, rate limiting ou versionamento de API HTTP.
- Implementação de snapshots (a tabela órfã será removida, não preenchida).
- Sagas/compensação entre serviços e operação multi-região.

---

## 1. Retry otimista de comandos

**Problema.** `PostgresEventStore::append()` (`packages/event-sourcing/src/Store/PostgresEventStore.php:78-81`) converte SQLSTATE 23505 em `ConcurrencyException`, mas nenhum chamador captura. Os handlers carregam o agregado fora da transação (ex.: `match-service/app/Application/Match/Handlers/FinishMatchHandler.php:24`), então uma disputa termina em 500.

**Desenho.**

- Novo `Futsal\EventSourcing\Concurrency\RetryOnConcurrency` em `packages/event-sourcing/src/Concurrency/RetryOnConcurrency.php`:
  - `run(callable $operation, int $attempts = 3): mixed`
  - Captura apenas `ConcurrencyException`; backoff `usleep(random_int(20_000, 80_000) * $attempt)`; rethrow após a última tentativa. Outras exceções propagam imediatamente.
- Cada um dos 11 handlers de comando (5 em match-service: create/start/goal/finish/cancel; 6 em team-service: create/rename/deactivate team e register/transfer/remove player) passa a ter:
  - `handle(...)`: injeta `RetryOnConcurrency` e chama `$this->retry->run(fn () => $this->apply(...))`;
  - `apply(...)` privado: recomputa o agregado a partir do `EventStore` e chama `AggregateRepository::save()`. Como `apply()` recarrega o estado a cada execução, repeti-lo é seguro.
- Os handlers de consumo de eventos (`SyncKnownTeamsHandler`, `SyncMatchResultsHandler`) não recebem retry: já são idempotentes por `processed_events`.
- `bootstrap/app.php` de team-service e match-service registra `$exceptions->render(fn (ConcurrencyException $e) => response()->json(['message' => $e->getMessage()], 409));`. standings-service não escreve agregados e não precisa do mapeamento.
- O BFF já repassa `status` do downstream (ex.: `bff/app/Http/Controllers/TeamMatchController.php:19`), então o cliente final recebe 409 sem alteração adicional.

**Erro esgotado:** 409 com `{"message": "Aggregate version conflict"}`; o log mantém a exceção original como `previous` para depuração.

---

## 2. Claim exclusivo e replay da outbox

**Problema.** `OutboxRelay::relay()` (`packages/event-sourcing/src/Outbox/OutboxRelay.php:20-26`) usa `lockForUpdate()` fora de `DB::transaction`, então o lock é liberado ao fim do statement. Dois workers podem selecionar e publicar a mesma linha. O tópico `team` é standard e não tem `MessageDeduplicationId` (`packages/event-sourcing/src/Publisher/SnsPublisher.php:32-35`). Linhas que chegam a 10 tentativas viram `failed` sem comando de reprocessamento.

**Desenho.**

- Migration nova em team-service e match-service adicionando `locked_at timestampTz nullable` e `locked_by string nullable` a `outbox_events`, com índice em `(status, locked_at)`.
- `OutboxRelay::relay(int $limit = 100): int` passa a operar em duas fases:
  1. **Claim (transação curta):** selecionar até `$limit` linhas com `status = pending`, `available_at <= now()` e (`locked_at IS NULL` ou `locked_at < now()->subMinutes(2)`), ordenadas por `available_at`, com `lockForUpdate()->skipLocked()`. Atualizar as linhas selecionadas com `locked_at = now()` e `locked_by = $workerId` (UUID por processo) e commitar.
  2. **Publicação (fora da transação de DB):** para cada linha reivindicada, publicar via `EventPublisher`; no sucesso, `UPDATE ... SET status = 'published', published_at = now(), locked_at = NULL, locked_by = NULL WHERE id = ? AND locked_by = ?`. Na falha, incrementar `attempts`, definir `status = failed` se `>= 10`, senão `pending` com `available_at = now()->addSeconds(min(60, 2 ** $attempts))`, limpando o lock.
- Claim com `locked_by` na cláusula `WHERE` impede que um worker antigo marque uma linha já reivindicada por outro. O critério de 2 minutos recupera linhas de processos mortos sem intervenção manual.
- Publicação + marcação não são atômicas entre si: se o processo morrer após publicar, a linha volta ao status `pending` e é publicada de novo. Isso é at-least-once, compatível com os consumidores idempotentes atuais; FIFO já deduplica por `eventId`.
- Novo `Futsal\EventSourcing\Outbox\OutboxReplay::resetFailed(int $limit, int $attempts = 0): int` no pacote: volta linhas `failed` para `pending`, zera `attempts`, limpa locks e ajusta `available_at = now()`.
- Comandos finos `outbox:replay {--status=failed} {--limit=100}` em team-service e match-service delegam ao serviço do pacote. `outbox:relay` existente continua igual na interface.

**Erro:** publicação com falha continua sendo `report()`ada e contabilizada em `attempts`, sem alterar o contrato dos logs.

---

## 3. Versionamento efetivo de eventos

**Problema.** `event_version` é fixo em `1` na escrita (`PostgresEventStore.php:55` e `:72`) e nenhum consumidor o verifica. Mudança de payload quebra consumidores silenciosamente.

**Desenho.**

- `packages/contracts/src/EventVersion.php`: `final class EventVersion { public const CURRENT = 1; }`.
- `packages/event-sourcing/src/Versioning/EventUpcaster` (interface): `supports(EventEnvelope $event): bool` e `upcast(EventEnvelope $event): EventEnvelope`.
- `packages/event-sourcing/src/Versioning/EventUpcasterRegistry`:
  - `register(EventUpcaster $upcaster): void`;
  - `upcast(EventEnvelope $event): EventEnvelope`: aplica upcasters em loop enquanto algum `supports()`, atualizando `eventVersion`; a versão final deve ser igual a `EventVersion::CURRENT`, senão lança `UnsupportedEventVersionException` (tanto versões maiores quanto menores).
  - A validação de versão é feita pelo próprio registry; não há classe separada de validador.
- `PostgresEventStore::load()` passa cada envelope pelo registry antes de montar o array retornado.
- `SqsEventConsumer::consume()` passa o envelope pelo registry antes de `handler->handle()`, dentro do `try` existente; erro de versão cai no log e a mensagem volta para a fila (até DLQ).
- Escrita continua gerando `event_version = 1`; nenhuma mudança em `append()`.
- Registro de upcasters é feito no `EventSourcingServiceProvider` de cada serviço; não há upcasters na implementação inicial — o mecanismo existe para a primeira mudança de payload.

**Erro:** `UnsupportedEventVersionException` com `event_type`, `event_id` e `event_version` na mensagem.

---

## 4. Reprojeção genérica e atômica

**Problema.** `standings:rebuild` (`standings-service/app/Console/Commands/RebuildStandingsCommand.php:22-64`) apaga `match_results`/`team_standings` em uma transação e depois busca eventos por HTTP ao match-service fora dela; falha no meio deixa o read model vazio. Não há rebuild para team/match. A tabela `snapshots` existe nas migrations dos dois serviços e nunca é usada.

**Desenho.**

- Contratos no pacote:
  - `Futsal\EventSourcing\Projection\Projection`: `apply(EventEnvelope $event): void` e `reset(): void`.
  - `Futsal\EventSourcing\Projection\EventSource`: `stream(int $after, int $limit): EventPage`.
  - `Futsal\EventSourcing\Projection\EventPage`: `EventEnvelope[] $events` e `int $position` (último `global_position` da página, ou `id` do inbox).
  - `Futsal\EventSourcing\Projection\LocalEventStoreSource`: lê `domain_events` do banco local ordenado por `global_position`.
  - `Futsal\EventSourcing\Projection\InboxEventSource`: lê `inbox_events` ordenado por `id`.
- Adapters nos serviços: `TeamProjection` e `MatchProjection` delegam `apply()` a `project([$event])` dos projectors existentes e `reset()` limpa `teams`/`players` e `matches`/`match_goals`. `MatchResultsProjection` adapta o envelope para os cinco escalares de `StandingsProjector::applyMatchResult()` e ignora `match.cancelled`, e `reset()` limpa `match_results`/`team_standings`.
- Inbox do standings:
  - Migration nova criando `inbox_events` (`id bigserial PK`, `event_id uuid unique`, `event_type string`, `envelope jsonb`, `received_at timestampTz`).
  - `SyncMatchResultsHandler::handle()` grava o envelope no inbox dentro da mesma transação que já contém a projeção e o `processed_events` (`standings-service/app/Application/Standings/Handlers/SyncMatchResultsHandler.php:21`). Eventos repetidos já são barrados pela consulta ao `processed_events`; a constraint `unique` em `event_id` é a segunda barreira, transformando uma corrida em rollback e nova entrega, sem duplicar efeitos.
- `Futsal\EventSourcing\Projection\ProjectionRebuilder` no pacote:
  - `rebuild(?int $after = null, int $batchSize = 500): int` — uma única transação de DB envolvendo `reset()`, o loop de páginas e a atualização do checkpoint. Falha em qualquer ponto faz rollback integral, preservando o read model anterior.
  - Ordem de escrita do checkpoint: `status = 'running'` no início, `status = 'complete'`, `position` e `rebuilt_at` no fim. Como tudo está na mesma transação, um rebuild abortado não deixa status `running` persistido.
  - `EventUpcasterRegistry` é aplicado pelo `EventSource` antes de entregar cada envelope, reaproveitando o item 3.
- Migration nova em cada serviço criando `projection_checkpoints` (`projection string PK`, `position bigint`, `status string`, `rebuilt_at timestampTz nullable`, `updated_at timestampTz`).
- Comandos finais `team:rebuild`, `match:rebuild` e `standings:rebuild` são subclasses finas de uma classe base `Futsal\EventSourcing\Console\RebuildProjectionCommand` que recebe source + projection + nome via configuração do service provider; o comando base implementa `--after` e `--batch`.
- `standings:rebuild` deixa de chamar `Http::get()` e, portanto, de depender de `match-service/app/Http/Controllers/InternalEventExportController.php`. Esse endpoint permanece no código para inspeção, mas não é mais usado pelo rebuild.
- Migration nova em team-service e match-service removendo a tabela `snapshots` (as migrations antigas não são editadas).

**Erro:** falha de rebuild propaga a exceção, faz rollback e mantém o último checkpoint `complete`; o comando retorna código de erro não zero.

---

## 5. Higiene e entrega

**CI.** `.github/workflows/ci.yml` com matriz dos sete projetos Composer (`bff`, `team-service`, `match-service`, `standings-service`, `packages/contracts`, `packages/event-sourcing`, `packages/observability`). Por projeto: `composer install --no-interaction --prefer-dist` → `php artisan test` (apps) ou `vendor/bin/phpunit` (pacotes) → `vendor/bin/pint --test` → `vendor/bin/phpstan analyse`. Pint já é dependência dos quatro apps (`bff/composer.json:22` e equivalentes) e será adicionado aos três pacotes; PHPStan (com baseline inicial, nível 5) será adicionado a todos. Cada `composer.json` ganha scripts `test`, `lint` e `analyse`. Os pacotes usam repositórios `path`, então o workflow instala `contracts` antes de `event-sourcing` e `observability`.

**Docs.** `docs/superpowers/specs/2026-11-11-futsal-event-sourcing-design.md` e `docs/superpowers/plans/2026-11-11-futsal-event-sourcing.md` entram no controle de versão (hoje `docs/` está untracked e não é ignorado).

**Legado do BFF.** Remover: 8 FormRequests órfãs em `bff/app/Http/Requests/`, 4 Resources órfãs em `bff/app/Http/Resources/`, 4 factories de domínio em `bff/database/factories/`, e as migrations antigas que criam `players`, `teams`, `team_match` e `team_classification` (já descartadas por `2026_11_11_000001_drop_legacy_domain_tables.php`). Os aliases read-only em `bff/routes/api.php` são mantidos: são compatibilidade de API, não código morto. Nenhuma dessas classes é referenciada por controllers, rotas ou testes.

**Segredos.** `AppServiceProvider` de bff/team/match/standings e `bff/config/services.php` passam a falhar rápido quando `app()->environment('production')` e `INTERNAL_HMAC_SECRET` estiver vazio ou igual a `local-secret`, ou `APP_KEY` for o placeholder `base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=`. Os defaults do `docker-compose.yml` permanecem válidos apenas para desenvolvimento local, com comentário explícito nos `.env.example`.

---

## Mudanças de dados (resumo)

| Migration | Serviço | Efeito |
| --- | --- | --- |
| `add_outbox_claim_columns` | team, match | `locked_at`, `locked_by` + índice |
| `create_projection_checkpoints` | team, match, standings | tabela de checkpoint |
| `create_inbox_events` | standings | `event_id unique`, envelope bruto |
| `drop_snapshots` | team, match | remove tabela órfã |

Nenhuma migration existente é editada.

## Estratégia de testes

- `packages/event-sourcing/tests/`: `RetryOnConcurrencyTest` (sucesso após 2 conflitos, rethrow na 3ª, outras exceções propagam), `OutboxRelayClaimTest` (lock expirado recuperado, `locked_by` diferente não sobrescreve), `EventUpcasterRegistryTest` (upcast v0→v1 até `EventVersion::CURRENT`, versão desconhecida rejeitada), `ProjectionRebuilderTest` (rollback em falha no meio, retomada por `--after`).
- `team-service/tests/` e `match-service/tests/`: teste de handler com conflito simulado resultando em uma nova tentativa; teste de `outbox:replay` voltando `failed` → `pending`.
- `standings-service/tests/`: `SyncMatchResultsHandler` gravando no inbox na mesma transação; `standings:rebuild` sem HTTP e com `processed_events` preservado.
- CI é a verificação final dos blocos 1–5; `pint --test` e `phpstan analyse` rodam em todos os projetos.

## Sequência de aplicação

1. Migrations (claim, checkpoints, inbox, drop de snapshots).
2. Código dos pacotes (retry, claim/replay, upcaster, rebuild base), com `composer install` nos serviços por causa dos repositórios `path`.
3. Adapters e comandos finos nos serviços; mapeamento 409 no `bootstrap/app.php`.
4. Limpeza do BFF e fail-fast de segredos.
5. Workflow de CI e inclusão de `docs/` no git.

## Riscos e mitigação

- **Rebuild em transação única:** se o histórico crescer muito, a transação pode ficar longa. Para a escala atual isso é aceitável; a alternativa futura é tabela sombra + troca atômica, fora deste spec.
- **Claim com lock de 2 minutos:** um publish mais lento que isso pode ser reivindicado; o valor é configurável e a idempotência dos consumidores absorve duplicatas.
- **PHPStan com baseline:** esconde problemas pré-existentes; a baseline é temporária e deve ser reduzida em specs futuros.
- **Remoção de migrations antigas:** bancos já migrados não são afetados; `migrate:fresh` simplesmente não cria mais as tabelas legadas. O `down()` da migration de drop já era no-op.

## Fora de escopo (registrado para depois)

- Implementação de snapshots e leitura de agregados a partir deles.
- Versionamento da API pública e contratos OpenAPI por versão.
- Métricas Prometheus e backend de traces (o dashboard continua derivado dos logs).
- Redrive automático de DLQ e alertas operacionais.
