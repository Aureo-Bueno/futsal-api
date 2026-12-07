# Futsal API

Monorepo event-sourced com BFF fino e três serviços de domínio.

## Arquitetura

- `bff/`: autenticação Passport, rotas públicas e agregação de leitura (somente API).
- `team-service/`: times e jogadores (event store + projeção) + `team-worker` de outbox.
- `match-service/`: partidas e regras de jogo + `match-worker` de outbox e consumo de times.
- `standings-service/`: classificação como projeção somente leitura + `standings-worker` de consumo de partidas.
- `packages/contracts/`: envelope/versão de eventos e assinatura/guard interno.
- `packages/event-sourcing/`: agregados, event store, outbox (claim/retry/replay), consumo SQS, upcast de versão e reprojeção.

Cada serviço de domínio usa a mesma imagem para dois containers:

- **API**: expõe HTTP e roda migrations.
- **Worker**: não expõe porta; roda apenas comandos de outbox/consumo de fila.

Fluxo de escrita:

1. BFF valida o token e assina a chamada interna.
2. Serviço de domínio valida a assinatura, carrega o agregado, grava eventos e outbox na mesma transação (`event_version = 1`); conflitos otimistas são retentados antes de falhar.
3. Worker de outbox faz claim exclusivo das mensagens pendentes, publica no SNS e marca como `published` (falhas voltam para retry/replay).
4. SNS entrega no SQS.
5. `standings-worker` consome idempotentemente, grava inbox e atualiza `team_standings` (reprojeção disponível a partir da inbox local).

## Diagramas

### Domínios por serviço

Cada serviço de domínio combina escrita event-sourced, projeção local e, quando necessário, consumo de eventos de outro serviço. O BFF não mantém agregados de negócio: apenas autentica, agrega e encaminha chamadas.

#### BFF

```mermaid
flowchart LR
    C[Cliente] -->|HTTP + JWT| AUTH[Passport\nauth:api]
    AUTH --> API[Rotas públicas /api]
    API --> TC[TeamServiceClient]
    API --> MC[MatchServiceClient]
    API --> SC[StandingsServiceClient]
    API --> U[(bff_db\nusers + OAuth)]
    TC -->|HMAC| TS[team-service]
    MC -->|HMAC| MS[match-service]
    SC -->|HMAC| SS[standings-service]
```

| Área | Responsabilidade | Estado |
| --- | --- | --- |
| Autenticação | Login, logout, usuário autenticado e emissão/validação de token Passport | `bff_db` (users/OAuth) |
| Agregação | Expõe a API pública, valida o JWT e assina chamadas internas com HMAC | Sem agregados de domínio |
| Clientes | Encaminha operações para team, match e standings | — |

#### team-service

```mermaid
flowchart LR
    API[API interna\n/teams /players] --> TH[Team commands]
    API --> PH[Player commands]
    TH --> TA[Team aggregate]
    PH --> PA[Player aggregate]
    TA --> ES[(domain_events)]
    PA --> ES
    TA --> OB[(outbox_events)]
    PA --> OB
    TH --> P[TeamProjector]
    PH --> P
    P --> RM[(teams\nplayers)]
    W[team-worker\noutbox:relay] --> OB
    W -->|publish| SNS[(SNS\nfutsal-team-events)]
```

| Agregado | Eventos | Read model |
| --- | --- | --- |
| `Team` | `team.created`, `team.updated`, `team.deactivated` | `teams` |
| `Player` | `player.registered`, `player.transferred`, `player.removed` | `players` |

O `team-worker` publica os eventos pendentes de `outbox_events` no tópico `futsal-team-events` com claim exclusivo (`locked_at/locked_by`) e marca cada registro como publicado; falhas fazem backoff e podem ser reprocessadas via `outbox:replay`.

#### match-service

```mermaid
flowchart LR
    API[API interna\n/matches] --> H[Match commands]
    H --> MA[MatchAggregate]
    MA --> ES[(domain_events)]
    MA --> OB[(outbox_events)]
    H --> P[MatchProjector]
    P --> RM[(matches\nmatch_goals)]
    Q[SQS\nmatch-team-events] --> C[events:consume-team]
    C --> SY[SyncKnownTeamsHandler]
    SY --> K[(known_teams\nknown_players)]
    W[match-worker\noutbox:relay] --> OB
    W -->|publish| SNS[(SNS\nfutsal-match-events.fifo)]
```

| Origem | Eventos | Read model |
| --- | --- | --- |
| `MatchAggregate` | `match.scheduled`, `match.started`, `match.goal_scored`, `match.finished`, `match.cancelled` | `matches`, `match_goals` |
| Consumo de `futsal-team-events` | `team.created`, `team.updated`, `team.deactivated`, `player.registered`, `player.transferred`, `player.removed` | `known_teams`, `known_players` |

O `match-worker` roda o relay da outbox (claim/retry) para `futsal-match-events.fifo` e o consumidor `events:consume-team`, que mantém a cópia local de times e jogadores.

#### standings-service

```mermaid
flowchart LR
    Q[SQS\nstandings-match-events.fifo] --> C[events:consume-match]
    C --> H[SyncMatchResultsHandler]
    H --> P[StandingsProjector]
    P --> RM[(match_results\nteam_standings)]
    API[API interna\n/standings] --> RM
```

| Origem | Evento processado | Read model |
| --- | --- | --- |
| Consumo de `futsal-match-events.fifo` | `match.finished` | `match_results`, `team_standings` |

O serviço não possui agregado próprio. O consumidor usa `processed_events` para idempotência, grava `inbox_events` (fonte do rebuild local) e aplica só `match.finished`; eventos `match.cancelled` chegam pela assinatura, mas não alteram a classificação.

### Comunicação síncrona

```mermaid
flowchart LR
    subgraph Clientes
        C[Cliente]
    end

    subgraph Borda
        BFF[BFF\nPassport\n:8000]
    end

    subgraph Dominio[Serviços de domínio]
        T[team-service\nAPI :8001]
        M[match-service\nAPI :8002]
        S[standings-service\nAPI :8003]
    end

    subgraph Dados[Bancos]
        BDB[(bff_db)]
        TDB[(team_db)]
        MDB[(match_db)]
        SDB[(standings_db)]
    end

    C -->|HTTP + JWT| BFF
    BFF --> BDB
    BFF -->|HTTP interno assinado HMAC| T
    BFF -->|HTTP interno assinado HMAC| M
    BFF -->|HTTP interno assinado HMAC| S

    T --> TDB
    M --> MDB
    S --> SDB
```

### Eventos, tópicos e filas

O BFF nunca publica eventos. Apenas `team-service` e `match-service` produzem eventos via outbox; `match-service` e `standings-service` consomem das filas.

```mermaid
flowchart LR
    subgraph Team[team-service]
        TW[team-worker\noutbox:relay]
    end

    subgraph Match[match-service]
        MW[match-worker\noutbox:relay]
        MC[events:consume-team]
    end

    subgraph Standings[standings-service]
        SC[events:consume-match]
    end

    TSN[(SNS\nfutsal-team-events\nstandard)]
    MSN[(SNS\nfutsal-match-events.fifo\nFIFO)]
    TQ[(SQS\nmatch-team-events\nstandard)]
    TQDLQ[(SQS\nmatch-team-events-dlq\nstandard)]
    SQ[(SQS\nstandings-match-events.fifo\nFIFO)]
    SQDLQ[(SQS\nstandings-match-events-dlq.fifo\nFIFO)]

    TW -->|publish| TSN
    TSN -->|filter: team.created/updated/deactivated\nplayer.registered/transferred/removed| TQ
    TQ -->|redrive após 5 recebimentos| TQDLQ
    TQ --> MC
    MW -->|publish| MSN
    MSN -->|filter: match.finished\nmatch.cancelled| SQ
    SQ -->|redrive após 5 recebimentos| SQDLQ
    SQ --> SC
```

| Recurso | Tipo | Produtor | Consumidor | Filtro | DLQ |
| --- | --- | --- | --- | --- | --- |
| `futsal-team-events` | SNS standard | `team-worker` | `match-worker` | `team.created`, `team.updated`, `team.deactivated`, `player.registered`, `player.transferred`, `player.removed` | — |
| `match-team-events` | SQS standard | SNS `futsal-team-events` | `match-worker` (`events:consume-team`) | — | `match-team-events-dlq` (5 recebimentos) |
| `futsal-match-events.fifo` | SNS FIFO | `match-worker` | `standings-worker` | `match.finished`, `match.cancelled` | — |
| `standings-match-events.fifo` | SQS FIFO | SNS `futsal-match-events.fifo` | `standings-worker` (`events:consume-match`) | — | `standings-match-events-dlq.fifo` (5 recebimentos) |

As assinaturas usam `RawMessageDelivery=true`; o payload entregue no SQS é o próprio envelope do evento.

#### Outbox transacional

```mermaid
flowchart LR
    subgraph Producer[Serviço produtor]
        API[API / Handler]
        ES[(domain_events)]
        OB[(outbox_events)]
        REL[Worker\noutbox:relay --daemon]
    end

    SNS[(SNS Topic)]

    API -->|mesma transação| ES
    API -->|mesma transação| OB
    REL -->|lê pendentes| OB
    REL -->|publish envelope| SNS
    REL -->|marca publicado| OB
```

#### Consumo idempotente

```mermaid
flowchart LR
    SNS[(SNS Topic)] -->|assinatura + filtro| SQS[(SQS Queue)]
    SQS -->|receive / long-poll| CW[Worker consumidor]
    CW -->|idempotência\nprocessed_events| PDB[(Read Model / DB)]
    CW -->|aplica projeção| PDB
    CW -->|delete message| SQS
```

### Arquitetura de infraestrutura

Os containers compartilham a rede padrão do Docker Compose. PostgreSQL, LocalStack, Loki e Grafana usam volumes nomeados para persistir dados entre reinícios.

```mermaid
flowchart TB
    C[Cliente] -->|HTTP + JWT| BFF[bff\n:8000]

    subgraph App[Rede Docker Compose]
        BFF
        TS[team-service\n:8001]
        TW[team-worker]
        MS[match-service\n:8002]
        MW[match-worker]
        SS[standings-service\n:8003]
        SW[standings-worker]
        PG[(PostgreSQL 17\n:5432\nbff_db + team_db\nmatch_db + standings_db\nfutsal_test_db)]
        LS[(LocalStack 3\n:4566\nSNS + SQS)]
        OTEL[otel-collector\n:4318 OTLP HTTP\n:4317 OTLP gRPC]
        LOKI[(Loki\n:3100)]
        GRAF[Grafana\n:3000]
    end

    BFF -->|HMAC| TS
    BFF -->|HMAC| MS
    BFF -->|HMAC| SS

    BFF --> PG
    TS --> PG
    MS --> PG
    SS --> PG

    TW -->|outbox:relay| LS
    MW -->|outbox:relay| LS
    MW -->|events:consume-team| LS
    SW -->|events:consume-match| LS

    BFF -.->|OTLP logs| OTEL
    TS -.->|OTLP logs| OTEL
    MS -.->|OTLP logs| OTEL
    SS -.->|OTLP logs| OTEL
    TW -.->|OTLP logs| OTEL
    MW -.->|OTLP logs| OTEL
    SW -.->|OTLP logs| OTEL
    OTEL --> LOKI --> GRAF
```

| Container | Imagem | Porta | Função | Volume |
| --- | --- | --- | --- | --- |
| `futsal-postgres` | `postgres:17` | `5432` | Bancos dos quatro serviços e banco de testes | `futsal_event_sourcing_postgres_data` |
| `futsal-localstack` | `localstack/localstack:3` | `4566` | SNS, SQS, DLQs e `init.sh` | `futsal_event_sourcing_localstack_data` |
| `futsal-bff` | imagem do BFF | `8000` | Autenticação, API pública e agregação | — |
| `futsal-team-service` | imagem do team-service | `8001` | API de times e jogadores | — |
| `futsal-team-worker` | imagem do team-service | — | Relay da outbox | — |
| `futsal-match-service` | imagem do match-service | `8002` | API de partidas | — |
| `futsal-match-worker` | imagem do match-service | — | Relay da outbox + consumo de times | — |
| `futsal-standings-service` | imagem do standings-service | `8003` | API de classificação | — |
| `futsal-standings-worker` | imagem do standings-service | — | Consumo de resultados | — |
| `futsal-otel-collector` | `otel/opentelemetry-collector-contrib:0.149.0` | `4317`, `4318` | Recebe logs OTLP e exporta para o Loki | — |
| `futsal-loki` | `grafana/loki:3.7.9` | `3100` | Armazena logs | `futsal_event_sourcing_loki_data` |
| `futsal-grafana` | `grafana/grafana:13.2.6` | `3000` | Dashboards provisionados | `futsal_event_sourcing_grafana_data` |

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
- OTel Collector: `http://localhost:4318` (OTLP HTTP) e `localhost:4317` (gRPC)
- Loki: `http://localhost:3100`
- Grafana: `http://localhost:3000` (`admin`/`admin`)

Workers `team-worker`, `match-worker` e `standings-worker` não expõem portas.

## Bancos

`bff_db`, `team_db`, `match_db`, `standings_db`, `futsal_test_db` no PostgreSQL local.

## Endpoints públicos

- `POST /api/login`, `POST /api/logout`, `POST /api/user`
- `GET/POST /api/teams`, `GET/PUT/DELETE /api/teams/{id}`
- `POST /api/teams/{teamId}/players`, `PUT/DELETE /api/players/{id}`
- `GET/POST /api/matches`, `GET /api/matches/{id}`
- `POST /api/matches/{id}/start`, `/goals`, `/finish`, `/cancel`
- `GET /api/standings`
- Aliases somente leitura: `/api/team`, `/api/teamMatch`, `/api/teamClassification`

## Qualidade e CI

- CI (`.github/workflows/ci.yml`): matriz com os 4 apps e 3 pacotes; serviços com Postgres 17 executam `pint --test`, `phpstan analyse --no-progress` e `phpunit`.
- Local por projeto: `composer lint`, `composer analyse`, `composer test` (Pint + Larastan/PHPStan + PHPUnit).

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
- Reprojeção: `php artisan standings:rebuild` (lê `inbox_events`) e, por serviço, `php artisan team:rebuild` / `php artisan match:rebuild` (lê `domain_events` local). `--after=` retoma por checkpoint; sem `--after` o read model é resetado.
- Outbox: `php artisan outbox:replay --limit=100 --attempts=0` para reencaminhar eventos `failed` (team/match).

## Segurança

- Comunicação interna assinada por HMAC (`X-Internal-*`) com segredo compartilhado; em `APP_ENV=production` o boot falha se `INTERNAL_HMAC_SECRET` ou `APP_KEY` estiverem no valor default (guard de produção).

## Observabilidade

Os serviços enviam logs via OTLP para o `otel-collector`, que exporta para o Loki usando o endpoint OTLP nativo. O Grafana é provisionado com o datasource Loki e o dashboard `Futsal - Observabilidade`.

- Canal de log: `otlp` em `config/logging.php` (pacote `futsal/observability`).
- `LOG_STACK=single,otlp`: mantém o arquivo local e envia a cópia via OTLP.
- Endpoint: `OTEL_EXPORTER_OTLP_ENDPOINT=http://otel-collector:4318`.
- Corpo em JSON com `message`, `level`, `channel`, `timestamp`, `request_id`, `correlation_id`, `trace_id`, `span_id`, `method`, `path`, `context` e `extra`.
- `request_id` e `correlation_id` são gerados no BFF (ou herdados de `X-Request-Id`/`X-Correlation-Id`) e propagados nas chamadas internas. Os serviços de domínio reutilizam esses headers.
- O middleware de observabilidade inicia um span por requisição, propaga `traceparent` para os serviços internos e registra `trace_id`/`span_id` em cada log.
- Workers registram `Outbox events relayed`, `Team events consumed` e `Match events consumed` quando processam eventos. Fora de requisições HTTP, `request_id`, `correlation_id` e `trace_id` ficam nulos.
- Labels no Loki: `service_name`, `service_namespace`, `deployment_environment`.
- O dashboard `Futsal - Observabilidade` atualiza automaticamente a cada 10s; use `Serviço = All` e o intervalo `Last 1 hour` para ver todos os serviços.
- Métricas da API são derivadas dos próprios logs HTTP (`message="HTTP request"`, `context.status` e `context.duration_ms`), sem Prometheus: requests/min, latência p95/p99, taxa de erro 5xx, status HTTP, erros 4xx/5xx, top endpoints e endpoints mais lentos.
- O dashboard também mostra volume de logs por nível e throughput dos workers por minuto.
- Retenção: 7 dias.

Abrir: `http://localhost:3000` e selecionar o dashboard `Futsal - Observabilidade`.

Smoke test:

```bash
docker compose exec -T team-service php artisan tinker \
  --execute="Illuminate\Support\Facades\Log::info('otel smoke test');"
```

Consulta direta no Loki:

```bash
curl -s -G http://localhost:3100/loki/api/v1/query_range \
  --data-urlencode 'query={service_name="team-service"} | json'
```
