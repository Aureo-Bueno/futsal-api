# Futsal API — Event Sourcing e Serviços de Domínio

- **Data:** 2026-11-11
- **Status:** Aprovado para planejamento
- **Escopo:** Transformar o monólito Laravel atual em um monorepo com BFF fino, três serviços de domínio event-sourced e comunicação assíncrona via SNS/SQS.

## 1. Objetivo

Separar o domínio de futsal em serviços que conhecem apenas o próprio contexto, usando event sourcing como fonte da verdade. A classificação de times deixa de ser uma tabela editável e passa a ser uma projeção derivada dos eventos de partida.

## 2. Fora de escopo

- Aplicativo frontend.
- Autenticação federada (OAuth/SSO).
- Ranking histórico multi-temporada.
- Notificações em tempo real (serviço opcional para uma fase futura).
- Migração de dados legados além do necessário para inicializar o novo modelo.

## 3. Estado atual

O repositório é um monólito Laravel 13 com:

- `teams`, `players`, `team_match`, `team_classification`;
- `team_classification` editável via CRUD (`POST`, `PUT`, `DELETE`);
- `team_match` com `scoreboard` em string e times ligados por `teams.team_match_id`;
- autenticação com Laravel Passport;
- Docker Compose apenas com app + PostgreSQL.

O modelo atual mistura leitura e escrita, não preserva histórico e não possui regras de partida.

## 4. Decisões de arquitetura

### 4.1 Modelo de implantação

- Monorepo dentro de `futsal-api`.
- Três serviços de domínio independentes, cada um com banco e event store próprios.
- Um BFF fino para autenticação, roteamento e agregação.
- Comunicação assíncrona via SNS → SQS.
- Sincronização síncrona apenas do BFF para os serviços.
- LocalStack no ambiente local; AWS real em produção.

### 4.2 Serviços

| Deployable | Contexto | Banco | Responsabilidade |
|---|---|---|---|
| `bff` | Borda | `bff_db` | Autenticação Passport, rotas públicas, agregação de leitura, encaminhamento assinado |
| `team-service` | Times e elenco | `team_db` | Times, jogadores, transferências; publica eventos de time/elenco |
| `match-service` | Partidas | `match_db` | Agendamento, início, gols, encerramento e cancelamento; regras de partida |
| `standings-service` | Classificação | `standings_db` | Projeção `team_standings` a partir dos eventos de partida; somente leitura |

`packages/contracts` e `packages/event-sourcing` são bibliotecas compartilhadas, não serviços.

Serviço opcional futuro: `notification-service`, consumindo eventos de partida.

### 4.3 Estrutura do repositório

```
futsal-api/
├── bff/
├── team-service/
├── match-service/
├── standings-service/
├── packages/
│   ├── contracts/
│   └── event-sourcing/
├── infra/
│   └── localstack/
├── docs/
│   └── superpowers/
│       └── specs/
├── docker-compose.yml
└── README.md
```

O app Laravel atual é movido para `bff/`. Docker Compose e README permanecem na raiz.

## 5. Event sourcing e CQRS

Cada serviço de escrita mantém um event store append-only. O estado atual do agregado é obtido por replay dos eventos.

- **Fonte da verdade:** `domain_events` do serviço dono do agregado.
- **Projeções:** tabelas de leitura reconstruíveis, como `team_standings`.
- **Publicação:** transactional outbox na mesma transação do append.
- **Consumo:** inbox/idempotência por `event_id`.
- **Replay:** sempre a partir do event store, nunca a partir do SQS.

### 5.1 Tabelas do event store

`domain_events`:

| Coluna | Tipo | Observação |
|---|---|---|
| `id` | uuid | id do evento |
| `aggregate_type` | string | ex.: `match` |
| `aggregate_id` | uuid | id do agregado |
| `aggregate_version` | integer | versão sequencial do agregado |
| `event_type` | string | ex.: `match.goal_scored` |
| `event_version` | integer | versão do schema do evento |
| `payload` | jsonb | dados do evento |
| `metadata` | jsonb | correlation, causation, ator |
| `occurred_at` | timestamptz | quando o fato ocorreu |
| `recorded_at` | timestamptz | quando foi persistido |

Restrições:

- unique (`aggregate_id`, `aggregate_version`);
- append-only: sem update/delete;
- índice por (`aggregate_type`, `aggregate_id`, `aggregate_version`).

`outbox_events`:

| Coluna | Tipo |
|---|---|
| `id` | uuid |
| `event_id` | uuid |
| `topic` | string |
| `payload` | jsonb |
| `headers` | jsonb |
| `status` | string (`pending`, `published`, `failed`) |
| `attempts` | integer |
| `available_at` | timestamptz |
| `published_at` | timestamptz nullable |

`processed_events`:

- unique (`consumer`, `event_id`);
- registra o processamento na mesma transação da projeção.

`snapshots` (opcional):

- (`aggregate_id`, `aggregate_version`, `state`);
- usado apenas quando o replay ficar caro.

### 5.2 Concorrência

- Append com concorrência otimista: a versão esperada é a última versão do agregado.
- Violação de unique → conflito de concorrência → comando falha com `409` e pode ser reenviado.
- Comandos usam `command_id` para idempotência de ponta a ponta.

## 6. Contratos de eventos

Biblioteca `packages/contracts` com:

- classes/DTOs de eventos;
- constantes de `event_type`;
- JSON Schema versionado por evento;
- testes de contrato do envelope e de cada payload.

### 6.1 Envelope

```json
{
  "event_id": "uuid",
  "event_type": "match.goal_scored",
  "event_version": 1,
  "aggregate_type": "match",
  "aggregate_id": "uuid",
  "aggregate_version": 7,
  "occurred_at": "2026-11-11T18:00:00Z",
  "correlation_id": "uuid",
  "causation_id": "uuid",
  "producer": "futsal-match-service",
  "payload": {}
}
```

### 6.2 Eventos de `team-service`

| Evento | Payload mínimo |
|---|---|
| `team.created` | `team_id`, `name` |
| `team.updated` | `team_id`, `name` |
| `team.deactivated` | `team_id` |
| `player.registered` | `player_id`, `team_id`, `name`, `jersey_number` |
| `player.transferred` | `player_id`, `from_team_id`, `to_team_id` |
| `player.removed` | `player_id`, `team_id` |

### 6.3 Eventos de `match-service`

| Evento | Payload mínimo |
|---|---|
| `match.scheduled` | `match_id`, `home_team_id`, `away_team_id`, `scheduled_date`, `start_time`, `end_time`, `venue` |
| `match.started` | `match_id`, `started_at` |
| `match.goal_scored` | `match_id`, `team_id`, `player_id`, `minute`, `own_goal`, `home_score`, `away_score` |
| `match.finished` | `match_id`, `home_score`, `away_score`, `finished_at` |
| `match.cancelled` | `match_id`, `reason`, `cancelled_at` |

## 7. Mensageria SNS/SQS

### 7.1 Tópicos

| Tópico | Tipo | Chave de ordenação |
|---|---|---|
| `futsal-match-events.fifo` | FIFO | `MessageGroupId = match_id` |
| `futsal-team-events` | Standard | — |

FIFO é obrigatório para partidas porque a ordem dos eventos de um mesmo agregado importa. A deduplicação usa `event_id`.

### 7.2 Filas

| Fila | Assina | Consumidor | Filtro |
|---|---|---|---|
| `standings-match-events.fifo` | `futsal-match-events.fifo` | `standings-service` | `eventType` em `match.finished` e `match.cancelled` |
| `match-team-events` | `futsal-team-events` | `match-service` | `team.*` e `player.*` |
| `notification-match-events` (futuro) | `futsal-match-events.fifo` | `notification-service` | `match.*` |

Cada fila possui `<fila>-dlq` com redrive policy e `maxReceiveCount` configurável.

### 7.3 Garantias

- Entrega **at-least-once**; consumidores são idempotentes.
- Publicação via outbox: o evento e o registro de outbox são gravados na mesma transação.
- Relay lê outbox com `FOR UPDATE SKIP LOCKED`, publica no SNS e marca como publicado.
- Consumidor só confirma a mensagem após commit da projeção e do `processed_events`.
- Falha permanente vai para DLQ após o número máximo de tentativas.
- Headers da mensagem: `eventType`, `aggregateType`, `aggregateId`, `eventVersion`, `correlationId`, `causationId`.

## 8. BFF e autenticação

- O BFF é o único serviço exposto publicamente.
- Mantém Passport e o banco `bff_db` para usuários e tokens.
- Valida o token e encaminha a identidade aos serviços via headers internos:
  - `X-User-Id`;
  - `X-Request-Id`;
  - `X-Correlation-Id`;
  - `X-Signature` (HMAC do corpo + headers com segredo compartilhado por ambiente).
- Serviços rejeitam requisições sem assinatura válida e não são expostos fora da rede privada.
- O BFF não contém regras de domínio; apenas roteia, agrega leituras e adapta respostas.

### 8.1 Endpoints públicos

Autenticação:

- `POST /login`
- `POST /logout`
- `POST /user`

Times e jogadores (proxy para `team-service`):

- `GET/POST /teams`
- `GET/PUT/DELETE /teams/{id}`
- `GET/POST /players`
- `GET/PUT/DELETE /players/{id}`

Partidas (proxy para `match-service`):

- `GET/POST /matches`
- `GET /matches/{id}`
- `POST /matches/{id}/start`
- `POST /matches/{id}/goals`
- `POST /matches/{id}/finish`
- `POST /matches/{id}/cancel`

Classificação (leitura em `standings-service`):

- `GET /standings`
- `GET /standings/{team_id}`
- `GET /teamClassification` como alias temporário somente leitura, para compatibilidade.

Os endpoints de escrita de classificação são removidos.

## 9. Regras de domínio do `match-service`

### 9.1 Agendamento

- `home_team_id != away_team_id`.
- Ambos os times devem existir e estar ativos no snapshot local.
- `scheduled_date` válida.
- `start_time < end_time`.
- Não pode haver sobreposição de horário para o mesmo time (regra configurável).
- Estado inicial: `scheduled`.

### 9.2 Início

- Somente a partir de `scheduled`.
- `MatchStarted` registra `started_at`.
- Estado: `in_progress`.

### 9.3 Gol

- Somente em `in_progress`.
- `team_id` deve ser home ou away.
- `player_id` deve pertencer ao time no snapshot local.
- `minute` positivo e dentro da duração da partida.
- Placar nunca negativo.
- `home_score` e `away_score` são recalculados pelo agregado, não aceitos do cliente.
- `own_goal` conta para o time adversário.

### 9.4 Encerramento

- Somente a partir de `in_progress`.
- `MatchFinished` contém o placar final calculado pelo agregado.
- Estado: `finished`.

### 9.5 Cancelamento

- Permitido em `scheduled` ou `in_progress`.
- `MatchCancelled` registra motivo.
- Estado: `cancelled`.
- Partida cancelada não entra na classificação.

### 9.6 Invariantes gerais

- Nenhum evento após `finished` ou `cancelled`, exceto correções administrativas futuras.
- Transições inválidas retornam `409`.
- Conflito de versão retorna `409`.
- `command_id` repetido retorna o resultado anterior, sem duplicar evento.

## 10. Classificação

### 10.1 Projeção

`standings-service` mantém `team_standings`:

| Coluna | Tipo |
|---|---|
| `team_id` | uuid, PK |
| `played` | integer |
| `won` | integer |
| `drawn` | integer |
| `lost` | integer |
| `goals_for` | integer |
| `goals_against` | integer |
| `goal_difference` | integer |
| `points` | integer |
| `last_event_id` | uuid |
| `updated_at` | timestamptz |

### 10.2 Atualização

- Consome `match.finished` e `match.cancelled`.
- `match.finished`: incrementa `played`, vitórias/empates/derrotas, gols e pontos dos dois times.
- `match.cancelled`: não altera a projeção.
- Processamento idempotente por `event_id`; reprocessar não soma duas vezes.
- `GoalScored` é armazenado no event store para auditoria e futuro placar ao vivo, mas não altera a projeção final nesta fase.

### 10.3 Ordenação e desempate

1. pontos;
2. vitórias;
3. saldo de gols;
4. gols pró;
5. confronto direto entre os times empatados;
6. nome do time.

### 10.4 Reprojeção

- Comando administrativo `standings:rebuild` apaga a projeção e reproduz os eventos de `match-service`.
- A reprodução usa o event store do `match-service` via endpoint interno de exportação paginada ou snapshot de eventos; não depende do SQS.

## 11. Consistência e tratamento de erros

- Escritas nos serviços são síncronas para o BFF; projeções são eventualmente consistentes.
- A resposta de `POST /matches/{id}/finish` retorna imediatamente após o append e o outbox.
- `GET /standings` pode refletir a partida alguns segundos depois; o frontend deve permitir atualização.
- O BFF propaga `X-Correlation-Id` entre chamadas e mensagens.
- Erros de validação retornam `422`; conflitos de estado/versão retornam `409`; falhas internas retornam `502`/`503` no BFF.
- Times ainda não projetados no `match-service` geram `409` com mensagem de sincronização pendente.

## 12. Observabilidade

- Logs estruturados em JSON com `service`, `correlation_id`, `event_id`, `aggregate_id`.
- Métricas: eventos publicados, falhas de outbox, lag de fila, mensagens em DLQ, tempo de projeção.
- Alarmes em produção para DLQ > 0 e outbox pendente acima do limite.
- Cada serviço expõe `/health` e `/health/ready` (inclui banco e conectividade com SQS/SNS no ready).

## 13. Segurança

- Serviços em sub-rede privada; apenas o BFF é público.
- HMAC para chamadas internas; segredo por ambiente.
- IAM least privilege por serviço (publicar apenas no próprio tópico; consumir apenas da própria fila).
- Criptografia em repouso no SQS/SNS com KMS em produção.
- Sem segredos no repositório; uso de variáveis de ambiente/Secrets Manager.

## 14. Ambiente local

`docker-compose.yml` na raiz com:

- `bff`;
- `team-service`;
- `match-service`;
- `standings-service`;
- `postgres` com bancos `bff_db`, `team_db`, `match_db`, `standings_db`;
- `localstack` com SNS/SQS;
- `infra/localstack/init.sh` criando tópicos, filas, DLQs, subscriptions e filter policies via `awslocal`.

Cada serviço tem seu próprio Dockerfile e worker de fila.

Em produção, cada serviço usa um banco PostgreSQL dedicado e SNS/SQS reais.

## 15. Migração do modelo atual

- Mover o app atual para `bff/` em um commit isolado, ajustando caminhos, Docker e CI.
- Criar eventos de bootstrap a partir dos dados existentes:
  - `teams` → `team.created`;
  - `players` → `player.registered`;
  - `team_match` → `match.finished` apenas quando o placar puder ser interpretado com segurança;
  - `team_classification` não é migrada como fonte da verdade; é recalculada.
- Corrigir o modelo de partida: `match-service` passa a ter `home_team_id` e `away_team_id`; `teams.team_match_id` deixa de existir no novo modelo.
- Durante a transição, o BFF mantém aliases somente leitura para os endpoints antigos.

## 16. Estratégia de testes

- **Unitários:** agregados, máquina de estados, regras de pontuação e desempate.
- **Integração:** append concorrente, outbox, relay, consumidor idempotente, replay.
- **Contrato:** JSON Schema de cada evento e headers SNS.
- **E2E com LocalStack:** criar time/jogador → agendar partida → iniciar → gols → finalizar → classificação atualizada.
- **Resiliência:** mensagem duplicada, fora de ordem, veneno na DLQ, replay.
- **BFF:** autenticação, assinatura interna, propagação de correlation id.

## 17. Fases de implementação

1. Reestruturar o monorepo e mover o app para `bff/`.
2. Criar `packages/event-sourcing` e `packages/contracts`.
3. Configurar Postgres multi-banco, LocalStack e init de tópicos/filas.
4. Implementar `team-service` com event store, outbox e testes.
5. Implementar `match-service` com agregado e regras.
6. Implementar `standings-service` com projeção idempotente e rebuild.
7. Integrar BFF, remover escrita de classificação e criar aliases de compatibilidade.
8. Testes E2E, observabilidade, documentação e endurecimento de segurança.

## 18. Critérios de aceite

- É possível criar time e jogador e os eventos são publicados no SNS.
- É possível agendar, iniciar, registrar gols, finalizar e cancelar partidas com as regras acima.
- `GET /standings` reflete partidas finalizadas sem escrita manual.
- Reenviar a mesma mensagem não duplica pontos ou gols.
- Rebuild da projeção reproduz exatamente a classificação a partir dos eventos.
- Mensagens inválidas vão para DLQ sem travar o consumidor.
- Apenas o BFF está exposto publicamente.
- Testes unitários, de integração, contrato e E2E passam em CI com LocalStack.

## 19. Riscos e trade-offs

- **Complexidade operacional:** quatro deployables e mensageria exigem mais infraestrutura e observabilidade.
- **Consistência eventual:** a classificação pode atrasar alguns segundos; a UI precisa lidar com isso.
- **LocalStack:** pode divergir da AWS em detalhes de FIFO, IAM e filtros; manter testes de contrato e validar em ambiente AWS antes de produção.
- **Evolução de schema:** eventos são imutáveis; toda mudança exige `event_version` e compatibilidade dos consumidores.
- **Acoplamento por contrato:** o pacote compartilhado reduz duplicação, mas exige versionamento disciplinado.
- **Snapshots de times no `match-service`:** validações dependem de eventos já consumidos; pode haver janela de inconsistência logo após criar um time.
