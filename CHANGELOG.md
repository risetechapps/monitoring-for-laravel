# Changelog — Monitoring for Laravel

Todas as mudanças notáveis deste projeto estão documentadas neste arquivo.
O formato segue o padrão [Keep a Changelog](https://keepachangelog.com/pt-BR/1.0.0/)
e o projeto usa [Versionamento Semântico](https://semver.org/lang/pt-BR/).

---

## [Não lançado]

### Adicionado
- `MONITORING_SERVER_NAME` (`monitoring.alerts.server_name`): nome do servidor
  na 1ª linha de toda mensagem (`🖥 Servidor de App's`), em todos os canais.
  Com mais de um servidor mandando para o mesmo chat, é o que diz de onde veio
  o alerta. Também vai no campo `server` do webhook JSON e no assunto do
  e-mail. Vazio = mensagem como antes.

## [1.2.1] - 2026-12-03

### Corrigido
- Telegram e webhook `text`: o `*negrito*` passa a valer só no início da linha
  (título e rótulos). Antes, um `*x*` dentro do valor — SQL, mensagem de
  exceção — virava negrito e os asteriscos sumiam.

## [1.2.0] - 2026-12-03

### Adicionado
- `MONITORING_TELEGRAM_THREAD_ID`: tópico de um grupo em modo fórum
  (`message_thread_id`). Ex.: um grupo só, um tópico por sistema.
- Canal **webhook genérico** (`monitoring.alerts.webhook`): POST para qualquer URL
  (n8n, ntfy, sistema próprio), também com um job por canal e retry.
  - `MONITORING_WEBHOOK_URL`; `MONITORING_WEBHOOK_FORMAT=json` (padrão) envia
    `{"subject","text","app","environment","host","sent_at"}`; `text` envia texto
    puro com o header `Title` (ntfy direto no tópico).
  - `MONITORING_WEBHOOK_SECRET`: assina o corpo em `X-Monitoring-Signature:
    sha256=<HMAC-SHA256>`. `MONITORING_WEBHOOK_TOKEN`: `Authorization: Bearer`.
  - A URL é removida das mensagens de erro (pode levar segredo na query).

### Atualizando
- Sem migration. Quem publicou `config/monitoring.php` precisa copiar
  `alerts.telegram.thread_id` e `alerts.webhook` do config do pacote.

## [1.1.0] - 2026-12-03

### Adicionado
- Canal **Telegram** nos alertas padrão, ao lado de Slack, Discord e e-mail:
  `MONITORING_TELEGRAM_BOT_TOKEN` e `MONITORING_TELEGRAM_CHAT_ID`
  (`monitoring.alerts.telegram`). Vai como um job por canal, com o mesmo retry
  dos outros. A mensagem é enviada em HTML (o Markdown do Telegram recusa
  mensagens com `_` ou `*` soltos, comuns em exceções) e o token é removido das
  mensagens de erro antes de ir para o log.
- `MONITORING_ALERTS_TIMEZONE` (`monitoring.alerts.timezone`): fuso do campo
  "Horário" das mensagens (ex.: `America/Sao_Paulo`). Vazio = o da aplicação,
  como antes. O horário passa a mostrar o fuso (`2026-12-03 07:10:00 -03`).

### Corrigido
- Larastan: `MonitoringQueryService::connection()` declarava `ConnectionInterface`,
  que não tem `query()` nem `getTablePrefix()` (usados pela contagem estimada da
  1.0.1). Agora declara `Connection`, que é o que `DB::connection()` devolve.

### CI
- `actions/checkout@v5` (a v4 roda em Node 20, descontinuado nos runners).

### Atualizando
- Sem migration. Quem publicou `config/monitoring.php` precisa copiar as chaves
  `alerts.telegram` e `alerts.timezone` do config do pacote. Para ligar: `MONITORING_ALERTS_ENABLED=true`
  + as duas variáveis do Telegram.

## [1.0.1] - 2026-11-18

### Corrigido
- Listagem (`GET /monitoring`) sem filtro levava ~53s numa tabela de 22 mi de
  linhas: o `paginate()` fazia `count(*)` exato da tabela inteira. Agora o total
  sem filtro vem das estatísticas do banco (`pg_class`, somando as partições;
  `information_schema` no MySQL) e, com filtro, é contado até
  `monitoring.pagination.count_limit` (10000, `MONITORING_COUNT_LIMIT`; 0 =
  exato sempre). A resposta traz `totalIsExact` — `false` quando o total é
  estimativa ou o teto. Tabela pequena (até o teto) continua com total exato.

### Atualizando
- Sem migration nem mudança obrigatória de config: sem a chave `pagination` no
  `config/monitoring.php` publicado, vale o teto padrão (10000).
- Painel: com `totalIsExact: false`, mostre o total como aproximado (`~22 mi`)
  ou mínimo (`10.000+`). Os demais campos da resposta não mudaram.

## [1.0.0] - 2026-10-21

Primeira versão oficial. As versões publicadas antes (até 5.0.1) eram de teste
e foram retiradas — veja "Vindo das versões de teste" abaixo.

### Captura
- Watchers de requisição HTTP, exceção, evento, comando, agendamento, job, fila,
  gate, notificação, e-mail, HTTP client (saída), query lenta e cache — cada um
  liga/desliga e tem opções em `monitoring.watchers`.
- Loggly: logger estruturado (`loggly()`, `logglyInfo()`, `logglyError()`...),
  trait `HasLoggly` para auditoria de models, métricas customizadas
  (`Monitoring::gauge/increment/histogram`).
- Entradas agrupadas por batch (request, job, comando); buffer gravado depois da
  resposta e rascunho em disco (`Support\Spool`, `monitoring:spool-recover`) —
  processo que morre não perde log.
- Workers de fila: só jobs que falharam, cada job com o próprio batch.
- Redação de parâmetros e de chaves do corpo da resposta (`hidden_*`,
  `monitoring:redact`).

### Volume de dados
- `user`, `device` e `hostname` gravados uma vez por batch
  (`dedupe_batch_context`); a API preenche as demais linhas.
- Exceção com `fingerprint`; repetida na janela
  (`exceptions.dedupe_window_minutes`, 1440) grava só `occurrence_of`, sem trace.
- Teto por campo do content (`max_field_kb`, 16).
- EventWatcher só grava evento com listener da aplicação, com teto por batch
  (`max_per_batch`) e por payload (`max_payload_kb`); ignora eventos do framework.
- Cache e gate como contadores por hora (`mode=counters`, Redis `HINCRBY`),
  sem linha no banco — `GET /monitoring/counters/{cache|gate}`. Gate negado
  continua gravado (`record_denied`).
- Amostragem de requests de sucesso (`sample_rate`); erro, lento
  (`always_record_slower_than_ms`) e request com outra entrada no batch sempre.

### Armazenamento e retenção
- Drivers `database` (MySQL, PostgreSQL, SQLite) e `single` (arquivo, só escrita).
- Retenção global e por tipo, com export antes de apagar (CSV/JSON, qualquer
  disco) e sem export para os tipos de alto volume (`no_export_types`);
  `keep_unresolved` preserva exceções não resolvidas.
- PostgreSQL: tabela particionada por dia (`monitoring:partition`) — conversão
  online com trigger de sincronização, troca com lock de milissegundos,
  `--dry-run`, `--abort`, `--drop-legacy`; manutenção diária (`--maintain`)
  cria partições, apaga as vazias (`DROP`, espaço volta ao disco) e roda
  `VACUUM FULL` nas antigas. JSON em `jsonb`.

### Consulta
- Rotas HTTP (`Monitoring::routes()`): listagem paginada, busca, filtros por tipo,
  usuário, tag e período, timeline por tag, comparação, métricas, contadores,
  export, health check.
- Exceções resolvidas/reabertas (por entrada ou por classe), com auditoria
  (`MonitoringEventResolved`, `MonitoringEventUnresolved`,
  `MonitoringExceptionTypeResolved`, `MonitoringExported`,
  `MonitoringEntriesRedacted`).

### Alertas e relatórios
- Slack, Discord e e-mail, enfileirados (um job por canal, com retry), handlers
  próprios (`AlertHandlerInterface`) e evento `AlertTriggered`.
- Por entrada, uma vez por chave: exceção nova (por fingerprint,
  `exception_cooldown_minutes`), request lenta (por rota), job que falhou (por
  classe), query lenta (por SQL, `slow_query_ms`).
- Por taxa: pico de exceções, de jobs falhos e de queries lentas, % de erro 5xx
  no minuto e volume de linhas por tipo na hora. `0` desliga cada limite.
  Cooldown atômico no cache do monitoring.
- Relatórios diário/semanal/mensal (`monitoring:report`, `ReportHandlerInterface`,
  evento `ReportGenerated`).

### Operação
- `monitoring:stats` (tamanho, volume por tipo e por dia, índices, avisos),
  `monitoring:diagnose`, `monitoring:test-watchers`, `monitoring:export`,
  `monitoring:retention`, `monitoring:report`.
- Middleware `monitoring.disable`, tags globais, desligamento programático.

### Qualidade
- PHPUnit com SQLite, PostgreSQL, MySQL e Redis reais; Larastan nível 8; Pint.

### Vindo das versões de teste (≤ 5.0.1)
- Atualize a dependência para `^1.0.0` e rode `php artisan migrate`.
- Config publicado com `--tag=monitoring-config` (a tag `config` continua valendo).
- Republique ou revise `config/monitoring.php`: opções novas (contadores,
  amostragem, dedupe, alertas por taxa, particionamento) só valem com o config
  novo; watchers de alto volume (`MONITORING_WATCH_EVENTS`, `_CACHE`, `_GATES`)
  ligados num config antigo continuam gravando — `monitoring:diagnose` avisa.
- Comportamentos que mudaram: evento sem listener não é mais gravado; cache e
  gate viram contadores; alertas por taxa passam a sair com os limites padrão;
  tabela particionada tem PK `(id, created_at)`.
- Tabela grande no PostgreSQL: `monitoring:stats`, depois
  `monitoring:partition --dry-run`.
