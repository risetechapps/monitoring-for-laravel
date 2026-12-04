# Monitoring for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/risetechapps/monitoring-for-laravel.svg?style=flat-square)](https://packagist.org/packages/risetechapps/monitoring-for-laravel)
[![PHP Version](https://img.shields.io/badge/php-%5E8.3-blue)](https://www.php.net)
[![Laravel Version](https://img.shields.io/badge/laravel-%5E12.0-red)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)

**Monitoring for Laravel** é um pacote de monitoramento completo para aplicações Laravel, desenvolvido pela [RiseTechApps](https://github.com/risetechapps). Ele captura automaticamente eventos da aplicação — requisições HTTP, exceções, jobs, comandos, notificações, e-mails, gates de autorização, eventos e muito mais — com suporte a múltiplos drivers de armazenamento.

---

## Requisitos

- PHP `^8.3`
- Laravel `^12.0`
- Laravel Sanctum `^4.0` (middleware padrão das rotas: `auth:sanctum`)
- `risetechapps/risetools` `^1.0` (Repman privado da RiseTech)
- Banco: PostgreSQL (recomendado — partições por dia), MySQL/MariaDB ou SQLite
- Recomendado: Redis como `monitoring.cache_store` (contadores, métricas, alertas)
  e um worker de fila (envio de alertas)

---

## Instalação

O `risetools` vem do Repman da RiseTech — a aplicação precisa do repositório e
da autenticação configurados no Composer:

```bash
composer config repositories.risetechapps composer https://risetechapps-repo-repman.risetech.app.br
composer require risetechapps/monitoring-for-laravel:^1.0
```

O pacote se registra automaticamente via _auto-discovery_ do Laravel. O `ServiceProvider` e o alias `Logs` são configurados automaticamente.

### Publicar a configuração

```bash
php artisan vendor:publish --tag=monitoring-config
```

Isso criará o arquivo `config/monitoring.php` na sua aplicação.

### Executar as migrações (drivers MySQL / PostgreSQL)

```bash
php artisan migrate
```

As migrações criam:
- A tabela `monitoring` com os campos padrão
- Índices para otimização de consultas
- **Campos de resolução de exceções** (`resolved_at`, `resolved_by`) — úteis para marcar exceções como "resolvidas"

No PostgreSQL, depois de instalar, converta a tabela em particionada por dia
(`php artisan monitoring:partition`) — ver [Partições por dia](#partições-por-dia-postgresql).

---

## Configuração

O arquivo `config/monitoring.php` centraliza todas as opções do pacote.

### Opções principais

```php
return [
    // Habilita ou desabilita o monitoramento globalmente
    'enabled' => env('MONITORING_ENABLED', true),

    // Driver de armazenamento: 'single' ou 'database'
    'driver' => env('MONITORING_DRIVER', 'single'),

    // Quantidade de entradas acumuladas antes de persistir (buffer)
    'buffer_size' => (int) env('MONITORING_BUFFER_SIZE', 5),

    'watchers' => [ ... ],

    'drivers' => [ ... ],
];
```

### Variáveis de ambiente

| Variável | Padrão | Descrição |
|---|---|---|
| `MONITORING_ENABLED` | `true` | Liga/desliga o monitoramento |
| `MONITORING_DRIVER` | `database` | Driver de armazenamento |
| `MONITORING_BUFFER_SIZE` | `5` | Entradas acumuladas antes de persistir |
| `MONITORING_WATCH_QUERIES` | `false` | Liga o QueryWatcher |
| `MONITORING_WATCH_CACHE` | `false` | Liga o CacheWatcher |
| `MONITORING_WATCH_CACHE_HITS` | `false` | Registra cache hits (exige o CacheWatcher ligado) |
| `MONITORING_WATCH_CACHE_MISSES` | `false` | Registra cache misses (exige o CacheWatcher ligado) |
| `MONITORING_WATCH_EVENTS` | `false` | Liga o EventWatcher |
| `MONITORING_WATCH_GATES` | `false` | Liga o GateWatcher |
| `MONITORING_SLOW_QUERY_MS` | `500` | Threshold de query lenta (ms) |
| `MONITORING_RETENTION_DISK` | `local` | Disco do Storage para os backups da retenção |
| `MONITORING_RETENTION_AUTO_SCHEDULE` | `true` | Agenda a limpeza automática |
| `MONITORING_RETENTION_DAYS` | `30` | Retenção padrão (fallback por tipo) |
| `MONITORING_COUNT_LIMIT` | `10000` | Teto do total da listagem com filtro (`0` = count exato sempre) — ver [Total da listagem](#total-da-listagem) |

---

## Volume de dados — leia antes de ligar tudo

Cada evento capturado é uma linha no banco. Três watchers geram um volume
desproporcional ao valor que entregam e por isso vêm **desligados por padrão**:

| Watcher | Por que é opt-in |
|---|---|
| `CacheWatcher` | Uma linha **por operação de cache**. Uma request com Redis faz centenas delas. |
| `QueryWatcher` | Uma linha por query acima do threshold. Volume alto em qualquer app com tráfego. |
| `EventWatcher` | Escuta `*` e faz reflection do payload de todo evento emitido. |
| `GateWatcher` | Uma linha **por checagem de permissão**, cada uma resolvendo um backtrace. Uma listagem com policy por item gera uma entrada por item. |

Ligue-os pontualmente, para investigar um problema específico, e desligue depois:

```env
MONITORING_WATCH_QUERIES=true
MONITORING_SLOW_QUERY_MS=500
```

Cache e gate, quando ligados, vêm em **modo contador** (`mode=counters`): cada
operação soma num contador por hora no cache (Redis: um `HINCRBY` em pipeline
no fim do request), sem linha no banco. Consulte em
`GET /monitoring/counters/{cache|gate}?hours=24`. No gate, checagem **negada**
continua virando linha (`record_denied`). `mode=entries` volta a uma linha por
operação.

Mesmo ligado, o `EventWatcher` só grava evento com listener da aplicação
(`ignore_without_listeners`), até `max_per_batch` (100) por request/job e com
payload até `max_payload_kb` (8).

Outras travas de volume (todas ligadas por padrão):

| Opção | O que faz |
|---|---|
| `dedupe_batch_context` | `user`, `device` e `hostname` só na primeira entrada do batch; a API preenche as demais. |
| `exceptions.dedupe_window_minutes` | Exceção repetida (mesmo `fingerprint`) na janela grava só `occurrence_of`, sem trace. |
| `max_field_kb` | Teto por campo do `content` (16 KB): payload, context, input... |
| RequestWatcher `sample_rate` | Fração dos requests de **sucesso** gravados (padrão 1). Sempre grava erro (≥ 400), lento (`always_record_slower_than_ms`, 1000) e request com log/exceção no batch. Métricas e taxa de erro dos alertas contam todos. |

Para ver quanto ocupa e quem gera o volume:

```bash
php artisan monitoring:stats            # tamanho, por tipo (24h), por dia, índices, avisos
php artisan monitoring:stats --all      # por tipo na tabela inteira (lento)
php artisan monitoring:diagnose         # avisa watchers de alto volume ligados
```

### Workers de fila

Em `queue:work`, `queue:listen`, `horizon`, `horizon:work`,
`horizon:supervisor` e `schedule:work` o monitoramento roda em **modo worker**:

- só os watchers de `monitoring.workers.watchers` (padrão: `ExceptionWatcher` e
  `JobWatcher`) + o Loggly (`logglyError()` etc. dentro do job);
- o `JobWatcher` grava só **jobs que falharam** (`record_pending` e
  `record_processed` desligados; ajuste em `monitoring.workers.job_options`);
- cada job tem o **próprio batch** e o buffer é gravado ao fim de cada job.

Queries, eventos e cache de cada job continuam de fora — eles inundariam a
tabela sem gerar sinal útil. Para não monitorar nada em worker (inclusive o
Loggly), use `MONITORING_WORKERS_ENABLED=false`.

`schedule:run` (execução pontual do cron) continua monitorado normalmente. Octane
(`octane:start`) também: seus workers atendem requisições HTTP normais.

### Retenção

A limpeza automática vem **ligada** (`MONITORING_RETENTION_AUTO_SCHEDULE=true`).
Sem ela a tabela `monitoring` cresce indefinidamente.

Antes de apagar, cada lote é exportado para `MONITORING_RETENTION_DISK`
(`local` por padrão). Em container o disco `local` some no redeploy e cresce a
cada execução: aponte para um disco persistente (ex.: `s3`) ou desligue a
exportação com `MONITORING_RETENTION_EXPORT=false`.

> ⚠️ A retenção usa o Scheduler do Laravel. Confirme que existe um container
> rodando `schedule:work` (ou um cron chamando `schedule:run`) — sem isso ela
> nunca dispara e a tabela cresce em silêncio.

Tipos de alto volume (`retention.no_export_types`: event, cache, gate, query,
metric) são apagados **sem exportar**, lendo só o `id`, em lotes de
`retention.delete_chunk_size` (5000).

### Partições por dia (PostgreSQL)

No PostgreSQL, linha apagada não devolve espaço ao disco (só `VACUUM FULL`, que
trava a tabela). Convertida em particionada por dia, partição que a retenção
esvaziou é apagada com `DROP` (espaço volta na hora) e as antigas com sobra
ganham `VACUUM FULL` só delas. As colunas JSON viram `jsonb`.

```bash
php artisan monitoring:partition --dry-run       # plano: tamanho, o que copia
php artisan monitoring:partition                 # converte (pede confirmação)
php artisan monitoring:partition --drop-legacy   # apaga a tabela antiga, depois de conferir
php artisan monitoring:partition --abort         # desfaz uma conversão interrompida no meio
```

A conversão é manual (não roda no deploy). Copia só o que está dentro da maior
retenção, com a aplicação gravando normalmente (um trigger temporário espelha
na nova o que chega durante a cópia); no fim trava só a **escrita**, pelo
tempo da troca de nomes. A tabela antiga fica como
`monitoring_legacy_*` até você apagar — precisa de espaço em disco para a
cópia. A manutenção (`monitoring:partition --maintain`) é agendada às 03:00.

Durante a conversão o autovacuum da tabela antiga fica desligado, e os passos
que pedem lock forte (criar o trigger, trocar as tabelas, renomear partições)
desistem após 2 s e tentam de novo (até 30 vezes) — uma consulta longa ou um
autovacuum segurando a tabela não deixa a escrita da aplicação parada na fila.
O progresso mostra `Troca feita em Xs` e `Tabela ocupada…` a cada nova tentativa.

Se o processo morrer no meio, a `monitoring` continua intacta, mas o trigger
segue duplicando cada escrita na `monitoring_partitioned` (o
`monitoring:diagnose` avisa). Rode a conversão de novo para concluir, ou
`--abort` para desfazer.

---

## Drivers de Armazenamento

Dois drivers, configuráveis via `MONITORING_DRIVER`: `database` (padrão) e `single`.

### `database` — Tabela `monitoring`

Grava na tabela `monitoring` da conexão configurada. É o único driver com
**leitura**: API REST, busca, timeline, métricas, relatórios, retenção e export.

```env
MONITORING_DRIVER=database
```

A conexão é `drivers.database.connection` em `config/monitoring.php` (padrão: `DB_CONNECTION`).

Bancos suportados — o SQL de JSON é gerado por dialeto (`Support\JsonSql`) e
testado em cada um:

| Banco | Observações |
|---|---|
| PostgreSQL | Recomendado. Busca por tags via índice GIN (`tags::jsonb @>`), busca textual via índice trigram (`pg_trgm`). |
| MySQL 8 / MariaDB | Coluna gerada `tags_user_id` indexada para `user_id`; demais tags e a busca textual varrem a janela de datas. |
| SQLite | Para testes e desenvolvimento. |

### `single` — Arquivo de log (só escrita)

Escreve cada entrada em `storage/logs/monitoring.log`. **Não tem leitura**: todas
as rotas da API respondem vazio, e métricas, relatórios, retenção e export não
têm dados. Use para desenvolvimento ou quando só o arquivo interessa.

```env
MONITORING_DRIVER=single
```

---

## Watchers

Os _watchers_ são os componentes responsáveis por interceptar e registrar cada categoria de evento. Todos podem ser habilitados/desabilitados individualmente no arquivo de configuração.

### RequestWatcher — Requisições HTTP

Monitora todas as requisições HTTP recebidas pela aplicação.

**Dados coletados:** IP do cliente, URI, método HTTP, controller/action, middlewares, headers, payload, sessão, resposta, duração (ms) e uso de memória (MB).

**Opções de filtro:**

```php
\RiseTechApps\Monitoring\Watchers\RequestWatcher::class => [
    'enabled' => true,
    'options' => [
        'ignore_http_methods' => ['options'],   // Ignora métodos HTTP específicos
        'ignore_status_codes' => [404],         // Ignora códigos de status HTTP
        'ignore_paths' => ['up', 'telescope*'], // Padrões GLOB (ver abaixo)
        'size_limit' => 64,                     // Limite de tamanho da resposta em KB
    ],
],
```

> **`ignore_paths` usa glob, não substring.** `'up'` casa apenas com `/up`;
> para prefixo use `'up*'`. Até a v3 o casamento era por substring, e o padrão
> `'up'` silenciosamente excluía do monitoramento qualquer rota que contivesse
> "up" — `/api/upload`, `/signup`, `/support`, `/groups`. Se você tinha padrões
> curtos no `ignore_paths`, revise-os: eles podem estar excluindo mais do que
> você imagina.

> **Segurança:** Os campos `password`, `password_confirmation`, `authorization` e `php-auth-pw` são automaticamente mascarados como `********`.

> **Redação do corpo da resposta:** por padrão o corpo da resposta é
> gravado como veio. Para mascarar segredos no corpo (ex.: `access_token` numa
> resposta de login), declare as chaves em `hidden_response_parameters` — suporta
> dot-notation para chaves aninhadas:
>
> ```php
> // config/monitoring.php
> 'hidden_response_parameters' => ['data.access_token', 'data.token', 'token'],
> ```
>
> Ou em runtime: `Monitoring::$hiddenResponseParameters = ['data.access_token'];`.
> Vale também para o `ClientRequestWatcher` (respostas de HTTP de saída).

---

### ExceptionWatcher — Exceções

Captura exceções registradas via `Log::error()`, `Log::critical()` e similares que passem uma instância de `Throwable` no contexto.

**Dados coletados:** classe da exceção, arquivo, linha, mensagem, contexto adicional, stack trace e preview de código (linhas ao redor da exceção).

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\ExceptionWatcher::class => [
    'enabled' => true,
    'options' => [
        // Ignorar classes de exceção específicas
        'ignore_exceptions' => [
            \Illuminate\Validation\ValidationException::class,
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
        ],
        // Ignorar exceções cujas mensagens contenham estes textos
        'ignore_messages_containing' => ['password', 'sensitive_data'],
        // Ignorar exceções de arquivos que contenham estes caminhos
        'ignore_files_containing' => ['/vendor/'],
    ],
],
```

---

### EventWatcher — Eventos

Registra os eventos disparados na aplicação, excluindo eventos internos do framework por padrão.

> **Desligado por padrão** (`MONITORING_WATCH_EVENTS`). Ver [Volume de dados](#volume-de-dados--leia-antes-de-ligar-tudo).

**Dados coletados:** nome do evento, payload formatado, lista de listeners e indicação se o evento é broadcast.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\EventWatcher::class => [
    'enabled' => env('MONITORING_WATCH_EVENTS', false),
    'options' => [
        'ignore' => [
            'App\Events\MeuEventoInterno',
        ],
    ],
],
```

---

### CommandWatcher — Artisan Commands

Monitora comandos Artisan executados.

**Dados coletados:** nome do comando, código de saída (`exit_code`), argumentos e opções.

> Os comandos `schedule:run`, `schedule:finish`, `package:discover`, `horizon:*`, `migrate:*` e outros comandos internos são ignorados automaticamente.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\CommandWatcher::class => [
    'enabled' => true,
    'options' => [
        'ignore' => ['meu:comando-interno'],
    ],
],
```

---

### ScheduleWatcher — Tarefas Agendadas

Registra a execução das tarefas agendadas do Laravel Scheduler.

**Dados coletados:** comando ou closure, descrição, expressão cron, timezone, usuário e saída do comando.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\ScheduleWatcher::class => [
    'enabled' => true,
    'options' => [
        // Ignorar comandos agendados específicos
        'ignore_commands' => ['my:scheduled-command'],
        // Ignorar closures (tarefas agendadas como closures)
        'ignore_closures' => false,
    ],
],
```

---

### JobWatcher — Jobs de Fila

Monitora o ciclo de vida completo de jobs, incluindo pendente, processado e falho.

**Dados coletados:**
- **Pendente:** nome, conexão, fila, tentativas, timeout, payload, `batch_id`
- **Processado:** status, nome do job, tentativas, hostname
- **Falho:** status, nome do job, mensagem de exceção, trace, preview de código, hostname

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\JobWatcher::class => [
    'enabled' => true,
    'options' => [
        // Ignorar namespaces de jobs
        'ignore_namespaces' => [
            'App\Jobs\Internal\',
        ],
        // Ignorar jobs específicos
        'ignore_jobs' => [
            \App\Jobs\HeavyLoggingJob::class,
        ],
    ],
],
```

> Jobs do próprio pacote, Telescope, Horizon e Pulse são ignorados automaticamente.

---

### QueueWatcher — Worker de Fila

Detecta parada e retomada do worker de fila. Cria um arquivo `storage/framework/queue_stopping` ao parar e o remove ao retomar.

---

### GateWatcher — Autorização

Monitora todas as verificações de autorização (Gates e Policies).

**Dados coletados:** ability verificada, resultado (`allowed`/`denied`), argumentos e arquivo/linha de origem da chamada.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\GateWatcher::class => [
    'enabled' => true,
    'options' => [
        'ignore_abilities' => ['viewNova'],
    ],
],
```

---

### NotificationWatcher — Notificações

Captura notificações enviadas pela aplicação.

**Dados coletados:** classe da notificação, se é queued, notifiable, canal, resposta e UUID da notificação.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\NotificationWatcher::class => [
    'enabled' => true,
    'options' => [
        // Ignorar classes de notificação específicas
        'ignore_notifications' => [
            \App\Notifications\TestNotification::class,
        ],
        // Ignorar canais específicos
        'ignore_channels' => ['broadcast', 'slack'],
        // Ignorar notificações anônimas (AnonymousNotifiable)
        'ignore_anonymous' => false,
    ],
],
```

---

### MailWatcher — E-mails

Registra todos os e-mails enviados.

**Dados coletados:** classe mailable, se é queued, remetente, reply-to, destinatários (to, cc, bcc), assunto, corpo HTML e e-mail bruto.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\MailWatcher::class => [
    'enabled' => true,
    'options' => [
        // Ignorar classes Mailable específicas
        'ignore_mailables' => [
            \App\Mail\TestMail::class,
        ],
        // Ignorar e-mails cujo assunto contenha estes textos
        'ignore_subjects_containing' => ['[Test]', '[Local]'],
        // Ignorar e-mails de remetentes específicos
        'ignore_from_addresses' => ['noreply@example.com'],
        // Ignorar e-mails para destinatários específicos
        'ignore_to_addresses' => ['test@example.com'],
    ],
],
```

---

### ClientRequestWatcher — HTTP Client (Saída)

Monitora requisições HTTP feitas _pela_ aplicação usando o `Http::` facade do Laravel.

**Dados coletados:** método, URI, headers, payload, status da resposta, headers da resposta, corpo da resposta e duração (ms).

> Requisições para os hosts da própria plataforma de monitoramento são ignoradas automaticamente para evitar loops.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\ClientRequestWatcher::class => [
    'enabled' => true,
    'options' => [
        'ignore_hosts' => ['api.interna.com'],
        'size_limit' => 64,
    ],
],

---

### QueryWatcher — Queries Lentas

Monitora automaticamente queries SQL que excedem um tempo limite configurado.

> **Desligado por padrão** (`MONITORING_WATCH_QUERIES`). Ver [Volume de dados](#volume-de-dados--leia-antes-de-ligar-tudo).

**Dados coletados:** SQL completo, bindings, tempo de execução, conexão utilizada, arquivo e linha de origem.

As queries do próprio monitoring são ignoradas automaticamente.

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\QueryWatcher::class => [
    'enabled' => env('MONITORING_WATCH_QUERIES', false),
    'options' => [
        // Threshold em ms para considerar query lenta
        'slow_query_threshold_ms' => 500,
        // Padrões de SQL que devem ser ignorados
        'ignore_patterns' => ['information_schema', 'migrations', 'telescope'],
        // Logar bindings das queries
        'log_bindings' => true,
        // Tamanho máximo do SQL antes de truncar
        'max_sql_length' => 5000,
    ],
],
```

**Exemplo de uso:**

```bash
# Ver queries lentas
GET /monitoring/type/query

# Buscar queries específicas
GET /monitoring/search?q=SELECT * FROM orders
```

---

### CacheWatcher — Operações de Cache

Monitora hits, misses, escritas e deleções no cache da aplicação.

> **Desligado por padrão** (`MONITORING_WATCH_CACHE`) — é o watcher de maior
> volume do pacote. Ver [Volume de dados](#volume-de-dados--leia-antes-de-ligar-tudo).

**Dados coletados:** operação (hit/miss/write/delete), key, store (redis/memcached/file), TTL (para writes).

**Opções:**

```php
\RiseTechApps\Monitoring\Watchers\CacheWatcher::class => [
    'enabled' => env('MONITORING_WATCH_CACHE', false),
    'options' => [
        // Registrar cache hits — os de maior volume e menor valor individual
        'track_hits' => env('MONITORING_WATCH_CACHE_HITS', false),
        // Registrar cache misses
        'track_misses' => env('MONITORING_WATCH_CACHE_MISSES', false),
        // Chaves de cache que devem ser ignoradas
        'ignore_keys' => ['config', 'routes', 'telescope', 'monitoring'],
    ],
],
```

**Casos de uso:**
- Identificar keys com baixo hit rate
- Detectar cache thrashing (misses excessivos)
- Analisar TTL efetivo das keys
```

---

## Loggly — Logger Estruturado

O `Loggly` é o componente de log manual do pacote, acessível via função helper global. Ele oferece uma API fluente para registrar logs ricos e estruturados.

### Helpers disponíveis

```php
loggly()          // Info (padrão)
logglyInfo()      // Nível INFO
logglyDebug()     // Nível DEBUG
logglyWarning()   // Nível WARNING
logglyNotice()    // Nível NOTICE
logglyError()     // Nível ERROR
logglyCritical()  // Nível CRITICAL
logglyAlert()     // Nível ALERT
logglyEmergency() // Nível EMERGENCY
logglyModel()     // Nível MODEL
```

### API fluente

```php
loggly()
    ->level('error')                        // Define o nível
    ->performedOn($user)                    // Modelo ou string do contexto
    ->exception($exception)                 // Captura dados da exceção
    ->withProperties(['key' => 'value'])    // Propriedades extras
    ->withContext(['request_id' => '123'])  // Contexto adicional
    ->withTags(['pagamento', 'critico'])    // Tags para categorização
    ->withRequest($request->all())          // Dados da requisição
    ->withResponse($response->json())       // Dados da resposta
    ->at(new DateTime())                    // Timestamp personalizado
    ->encrypt()                             // Encripta a mensagem
    ->to('loggly')                          // Destino: 'loggly' ou 'file'
    ->log('Mensagem do log');
```

### Exemplos de uso

**Log simples:**
```php
logglyInfo()->log('Usuário autenticado com sucesso.');
```

**Log de exceção com contexto:**
```php
try {
    // ...
} catch (Exception $e) {
    logglyError()
        ->performedOn(PaymentService::class)
        ->exception($e)
        ->withProperties(['order_id' => $orderId])
        ->log('Falha ao processar pagamento.');
}
```

**Log de modelo:**
```php
logglyModel()
    ->performedOn($produto)
    ->withContext(['acao' => 'preco_atualizado'])
    ->log('Preço do produto foi alterado.');
```

**Salvar em arquivo (sem enviar para o driver principal):**
```php
loggly()->to('file')->log('Debug local.');
```

---

## Trait `HasLoggly` — Auditoria de Models

Adicione a trait `HasLoggly` a qualquer Model Eloquent para registrar automaticamente as operações de criação, atualização, exclusão e restauração.

```php
use RiseTechApps\Monitoring\Traits\HasLoggly\HasLoggly;

class Produto extends Model
{
    use HasLoggly;
}
```

### Eventos monitorados

| Evento Eloquent | Ação registrada |
|---|---|
| `created` | `Created record.` |
| `updated` | `Updated record.` (com diff dos campos alterados) |
| `deleted` | `Deleted record.` ou `Force deleted record.` |
| `restored` | `Restored record.` (apenas com SoftDeletes) |

### Dados coletados

- **updated:** classe do model, valores antigos, valores novos e um diff com `old`/`new` para cada campo alterado.
- **created/deleted/restored:** classe do model e atributos atuais do model.

> Se o Model usar `SoftDeletes`, o evento `restored` é monitorado automaticamente.

---

## Métricas Customizáveis

Além dos watchers automáticos, você pode registrar métricas de negócio personalizadas usando o helper `monitoring()`.

### Tipos de Métricas

#### Gauge (Valor Pontual)

Registra um valor em um momento específico. Ideal para contagens, estados ou níveis.

```php
// Contagem de pedidos pendentes
monitoring()->gauge('pedidos_pendentes', Pedido::where('status', 'pendente')->count());

// Valor em estoque de um produto
monitoring()->gauge('estoque_produto', $produto->quantidade, ['produto_id' => $produto->id]);

// Usuários ativos no momento
monitoring()->gauge('usuarios_ativos', Cache::get('online_users', 0));
```

#### Counter (Contador)

Incrementa um contador. Ideal para eventos discretos.

```php
// Checkout concluído
monitoring()->increment('checkout_concluido');

// Incremento com valor personalizado
monitoring()->increment('itens_vendidos', $quantidade);

// Com tags adicionais
monitoring()->increment('pagamentos', 1, ['metodo' => 'cartao']);
monitoring()->increment('pagamentos', 1, ['metodo' => 'boleto']);
```

#### Histogram (Distribuição)

Registra valores em uma distribuição. Ideal para tempos e tamanhos.

```php
// Tempo de processamento em milissegundos
monitoring()->histogram('tempo_processamento', 250);

// Tamanho da resposta da API
monitoring()->histogram('tamanho_resposta_api', strlen($responseBody));

// Com tags para segmentação
monitoring()->histogram('tempo_db', $queryTime, ['tabela' => 'pedidos']);
```

#### Timer (Medidor de Tempo)

Executa um código e automaticamente registra o tempo de execução.

```php
// Medir tempo de uma operação
$resultado = monitoring()->timer('processar_pedido', function() use ($pedido) {
    return $this->processarPedido($pedido);
});

// Medir chamada de API externa
$dados = monitoring()->timer('api_pagamento', function() use ($payload) {
    return Http::post('https://api.pagamento.com', $payload)->json();
});

// Com tags
$relatorio = monitoring()->timer('gerar_relatorio', function() {
    return $this->gerarRelatorioVendas();
}, ['tipo' => 'vendas', 'periodo' => 'mensal']);
```

### Dados Coletados

Cada métrica registra:

| Campo | Descrição |
|---|---|
| `metric_type` | Tipo: `gauge`, `counter`, `histogram` |
| `metric_name` | Nome da métrica (ex: `checkout_concluido`) |
| `value` | Valor numérico registrado |
| `tags` | Tags adicionais para segmentação |
| `created_at` | Timestamp do registro |

### Exemplos de Uso na Prática

**Controller de Checkout:**
```php
class CheckoutController extends Controller
{
    public function processar(Request $request)
    {
        $resultado = monitoring()->timer('checkout_total', function() use ($request) {
            // Validação
            $dados = $request->validate([...]);

            // Processamento do pagamento
            $pagamento = monitoring()->timer('processar_pagamento', function() use ($dados) {
                return $this->pagamentoService->processar($dados);
            }, ['gateway' => $dados['gateway']]);

            // Criar pedido
            $pedido = Pedido::create([...]);

            // Atualizar estoque
            monitoring()->gauge('estoque_reduzido', $this->atualizarEstoque($pedido));

            return $pedido;
        });

        monitoring()->increment('pedidos_criados', 1, [
            'metodo_pagamento' => $resultado->metodo
        ]);

        return response()->json($resultado);
    }
}
```

**Job de Processamento:**
```php
class ProcessarImportacaoJob implements ShouldQueue
{
    public function handle()
    {
        monitoring()->gauge('registros_a_processar', $this->totalRegistros);

        foreach ($this->registros as $registro) {
            $processado = monitoring()->timer('processar_registro', function() use ($registro) {
                return $this->processar($registro);
            });

            if ($processado) {
                monitoring()->increment('registros_sucesso');
            } else {
                monitoring()->increment('registros_falha');
            }
        }

        monitoring()->gauge('registros_restantes', 0);
    }
}
```

**Comando Artisan:**
```php
class LimparCacheCommand extends Command
{
    public function handle()
    {
        $chavesRemovidas = monitoring()->timer('limpar_cache', function() {
            return Cache::flush();
        });

        monitoring()->increment('cache_limpo', $chavesRemovidas);
        monitoring()->gauge('cache_tamanho', Cache::getMemoryUsage());

        $this->info("Cache limpo: {$chavesRemovidas} chaves removidas.");
    }
}
```

### Consultando Métricas

As métricas são registradas com `type = 'metric'` e podem ser consultadas via API ou repositório:

```php
use RiseTechApps\Monitoring\Entry\EntryType;

// Todas as métricas
$metricas = $monitoring->getEventsByTypes(EntryType::METRIC);

// Filtrar por nome de métrica
$checkouts = $metricas->filter(fn($m) => $m['content']['metric_name'] === 'checkout_concluido');

// Calcular estatísticas
$totalCheckouts = $checkouts->sum('content.value');
$tempoMedio = $checkouts->where('content.metric_type', 'histogram')->avg('content.value');
```

---

## Middleware `monitoring.disable`

Use o middleware para desabilitar o monitoramento em rotas específicas, como painéis administrativos ou endpoints de health check.

### Registrando nas rotas

```php
// routes/web.php ou routes/api.php

Route::middleware('monitoring.disable')->group(function () {
    Route::get('/health', fn () => response()->json(['status' => 'ok']));
    Route::get('/admin/dashboard', [AdminController::class, 'index']);
});
```

### Aplicando em um controller

```php
public function __construct()
{
    $this->middleware('monitoring.disable');
}
```

---

## Controle Programático

### Desabilitar o monitoramento

```php
use RiseTechApps\Monitoring\Monitoring;

Monitoring::disable();
```

### Verificar se está habilitado

```php
if (Monitoring::isEnabled()) {
    // ...
}
```

### Adicionar tags globais a todas as entradas

```php
// Em um ServiceProvider (boot)
Monitoring::registerTagResolver(function ($entry) {
    return ['ambiente' => app()->environment()];
});
```

A função é registrada uma vez, mas roda **a cada entrada registrada**, lendo o
contexto daquele instante. As tags são livres — o package não interpreta
nenhuma chave. Filtre com:

- `GET /monitoring?tags[ambiente]=production&tags[outra]=x` (listagem paginada);
- `POST /monitoring/tags` (`{"tags": {"ambiente": "production"}}`).

Chaves de tag aceitas nos filtros: letras, números, `_`, `-` e `:`.

> `Monitoring::tag()` continua funcionando, mas está obsoleto: até a 4.0 ele
> criava uma instância por baixo, o que religava o monitoring desligado e
> quebrava onde ele não sobe (ex.: `migrate`).

### Ocultar parâmetros sensíveis

**Toda** entrada (watchers e Loggly) passa pelo `Support\Redactor` antes de ser
gravada: o valor de qualquer chave — em qualquer nível — que case com os padrões
abaixo vira `********`, e parâmetros de query sensíveis em URLs também
(`?token=...`, `?signature=...`).

Padrões padrão (fnmatch, sem diferenciar maiúsculas): `*password*`, `*token*`,
`*secret*`, `*signature*`, `authorization`, `proxy-authorization`, `cookie`,
`set-cookie`, `php-auth-pw`, `x-api-key`, `api_key`, `apikey`, `api-key`,
`private_key`, `recovery_code(s)`, `two_factor_*`, `otp`, `cvv`, `card_number`.

```php
// config/monitoring.php
'redact' => [
    'keys' => null,                 // null = padrões acima; um array SUBSTITUI a lista
    'extra_keys' => ['cpf', 'rg'],  // somados à lista
],
```

O `Loggly::withRequest($request)` grava só método, URI e input (ocultado).

> O que a ocultação por chave **não** pega: segredo em texto livre (ex.:
> "seu código é 123456" no corpo de um e-mail). Por isso o `MailWatcher` não
> grava o corpo por padrão (`MONITORING_MAIL_RECORD_HTML=false`).

As listas por caminho continuam valendo, somadas às regras acima:

```php
// Em um ServiceProvider
Monitoring::$hiddenRequestParameters = ['cartao_numero', 'cvv'];
Monitoring::$hiddenResponseParameters = ['token_acesso', 'secret'];
```

#### Limpar registros gravados antes da ocultação

```bash
php artisan monitoring:redact --dry-run   # só conta
php artisan monitoring:redact --force     # reescreve (irreversível)
php artisan monitoring:redact --days=30 --force
```

### Registrar rotas do pacote

```php
Monitoring::routes();
```

---

## Estrutura da Tabela (`monitoring`)

Quando usando os drivers `mysql` ou `pgsql`, os eventos são armazenados na tabela `monitoring`:

| Coluna | Tipo | Descrição |
|---|---|---|
| `id` | UUID (PK) | Identificador primário |
| `uuid` | UUID (unique) | Identificador único da entrada |
| `batch_id` | UUID | Agrupa entradas de uma mesma requisição/job |
| `type` | string(20) | Tipo da entrada (veja abaixo) |
| `content` | JSON | Dados específicos do evento |
| `tags` | JSON | Tags associadas à entrada |
| `user` | JSON | Dados do usuário autenticado |
| `device` | JSON | Dados do dispositivo/browser |
| `resolved_at` | timestamp (nullable) | Quando a exceção foi marcada como resolvida |
| `resolved_by` | string (nullable) | Identificador de quem resolveu (email/user_id) |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

### Tipos de entrada (`type`)

| Constante | Valor | Descrição |
|---|---|---|
| `EntryType::REQUEST` | `request` | Requisição HTTP recebida |
| `EntryType::EXCEPTION` | `exception` | Exceção capturada |
| `EntryType::EVENT` | `event` | Evento da aplicação |
| `EntryType::COMMAND` | `command` | Comando Artisan |
| `EntryType::SCHEDULED_TASK` | `schedule` | Tarefa agendada |
| `EntryType::JOB` | `job` | Job de fila |
| `EntryType::GATE` | `gate` | Verificação de autorização |
| `EntryType::NOTIFICATION` | `notification` | Notificação enviada |
| `EntryType::MAIL` | `mail` | E-mail enviado |
| `EntryType::CLIENT_REQUEST` | `client_request` | Requisição HTTP de saída |
| `EntryType::LOG` | `log` | Log manual via Loggly |
| `EntryType::MODEL` | `model` | Operação em Model Eloquent |
| `EntryType::QUERY` | `query` | Query no banco de dados |
| `EntryType::METRIC` | `metric` | Métrica de negócio customizada |

---

## Buffer de Entradas

O pacote utiliza um buffer em memória para otimizar a performance, evitando uma escrita no storage para cada evento individualmente.

- **Requisição HTTP:** nada é gravado durante o request. O buffer vai para o banco no `terminating()`, depois que a resposta foi entregue (no PHP-FPM o `Response::send()` já chamou `fastcgi_finish_request()`), em INSERTs de `MONITORING_INSERT_CHUNK` linhas (padrão `200`). Só grava antes se o buffer chegar a `MONITORING_HTTP_MAX_BUFFER` (padrão `1000`), para não estourar memória.
- **Console e worker:** acumulam até `buffer_size` (padrão `20`) e gravam ao fim de cada job (modo worker) e no encerramento do processo.
- Quem decide entre os dois é `app()->runningInConsole()`. Se num servidor de longa duração (ex.: Octane) ele voltar `true` para requests HTTP, vale o caminho de console (flush por tamanho).
- O teto de memória do HTTP é o primeiro entre `MONITORING_HTTP_MAX_BUFFER` (entradas) e `MONITORING_HTTP_MAX_BUFFER_MB` (padrão `8`).

### Rascunho em disco — nenhum log perdido

Guardar no buffer até o fim do request tira o banco do tempo de resposta, mas
um processo morto antes do flush levaria tudo junto. Por isso cada entrada
também é anexada, **no ato do registro**, a um arquivo `.jsonl` do processo
(`storage/monitoring/spool`, ou `MONITORING_SPOOL_PATH`):

| Situação | O que acontece |
|---|---|
| Gravou no banco | o arquivo é zerado |
| Banco fora do ar no flush | o arquivo fica (com `fsync`) |
| Processo morto (SIGKILL, OOM, timeout do PHP-FPM, deploy) | o arquivo fica — a trava (`flock`) some com o processo |

O `monitoring:spool-recover`, agendado **a cada minuto**, grava no banco todo
arquivo sem dono (trava livre) e o apaga. Arquivo de processo vivo é pulado.
Reprocessar não duplica: a gravação ignora `uuid` repetido. Linha incompleta
(processo morto no meio da escrita) é descartada.

Custo no request: uma escrita local (`fwrite` + `fflush`) por entrada — sem rede.

> **Docker:** a pasta precisa ser um **volume** montado em todos os containers
> do serviço (app, worker, orchestrator e o **scheduler**, que roda o recover).
> Sem volume, os órfãos de um container recriado num deploy se perdem.

O que ainda pode se perder: entrada escrita nos milissegundos antes de uma queda
da **máquina** (antes de o sistema operacional levar ao disco) e o disco em si.

```env
MONITORING_SPOOL_ENABLED=true
MONITORING_SPOOL_PATH=            # vazio = storage/monitoring/spool
MONITORING_SPOOL_AUTO_RECOVER=true
MONITORING_SPOOL_MAX_FILE_MB=50   # por processo; atingido, segue só na memória
```
- **Nunca no meio de uma transação** aberta na conexão do monitoring: o flush é adiado até ela fechar — senão um rollback apagaria justamente os logs do que deu errado. (Só passa por cima se o buffer chegar a 10× o `buffer_size`.)
- Em console, também a cada `MONITORING_FLUSH_INTERVAL` segundos (padrão `10`), para processos longos (listeners, daemons).
- Batch gerado automaticamente expira após `MONITORING_BATCH_MAX_AGE` segundos (padrão `300`): um processo longo não grava tudo num batch só.

Configure o tamanho do buffer:

```env
MONITORING_BUFFER_SIZE=10
```

---

## Consultando os Registros de Monitoramento

O pacote fornece um repositório com métodos padronizados para leitura dos eventos, disponíveis para o driver `database`. O driver `single` (arquivo) **não suporta leitura** — seus métodos retornam coleções vazias.

### Injetando o Repositório

Você pode injetar o `MonitoringRepositoryInterface` em qualquer controller, service ou job:

```php
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;

class MonitoringDashboardController extends Controller
{
    public function __construct(
        protected MonitoringRepositoryInterface $monitoring
    ) {}
}
```

Ou resolver diretamente via container:

```php
$monitoring = app(MonitoringRepositoryInterface::class);
```

---

### Métodos de Consulta

Todos os métodos retornam uma `Illuminate\Support\Collection`.

#### Todos os eventos

```php
$events = $monitoring->getAllEvents();
// Retorna todos os registros ordenados por created_at DESC
```

#### Evento por ID

Retorna o evento específico **e todos os eventos relacionados do mesmo `batch_id`** no campo `related_events`.

```php
$event = $monitoring->getEventById('uuid-ou-id-aqui');

// Estrutura de retorno:
// [
//   'id'             => '...',
//   'uuid'           => '...',
//   'batch_id'       => '...',
//   'type'           => 'request',
//   'content'        => [...],
//   'tags'           => [...],
//   'user'           => [...],
//   'device'         => [...],
//   'created_at'     => '...',
//   'updated_at'     => '...',
//   'related_events' => [...],  // outros eventos do mesmo batch
// ]
```

#### Eventos por tipo

Filtra por um dos tipos definidos em `EntryType`. Retorna cada evento com seu `related_events`.

```php
use RiseTechApps\Monitoring\Entry\EntryType;

$requests    = $monitoring->getEventsByTypes(EntryType::REQUEST);
$exceptions  = $monitoring->getEventsByTypes(EntryType::EXCEPTION);
$jobs        = $monitoring->getEventsByTypes(EntryType::JOB);
$commands    = $monitoring->getEventsByTypes(EntryType::COMMAND);
$mails       = $monitoring->getEventsByTypes(EntryType::MAIL);
$logs        = $monitoring->getEventsByTypes(EntryType::LOG);
$models      = $monitoring->getEventsByTypes(EntryType::MODEL);
$gates       = $monitoring->getEventsByTypes(EntryType::GATE);
$events      = $monitoring->getEventsByTypes(EntryType::EVENT);
$schedules   = $monitoring->getEventsByTypes(EntryType::SCHEDULED_TASK);
$notifs      = $monitoring->getEventsByTypes(EntryType::NOTIFICATION);
$outbound    = $monitoring->getEventsByTypes(EntryType::CLIENT_REQUEST);
```

#### Eventos por batch

Retorna todos os eventos que pertencem a um mesmo ciclo de requisição ou job, agrupados pelo `batch_id`.

```php
$batchEvents = $monitoring->getByBatch('batch-uuid-aqui');
```

#### Lista de tipos disponíveis

```php
$types = $monitoring->getEventsByTags();
// Retorna: ['command', 'event', 'exception', 'job', 'log', 'mail',
//           'model', 'notification', 'query', 'request',
//           'schedule', 'client_request', 'gate']
```

---

### Consulta por Período

Filtra eventos pelos períodos pré-definidos:

```php
$monitoring->getLast24Hours();  // Últimas 24 horas
$monitoring->getLast7Days();    // Últimos 7 dias
$monitoring->getLast15Days();   // Últimos 15 dias
$monitoring->getLast30Days();   // Últimos 30 dias
$monitoring->getLast60Days();   // Últimos 60 dias
$monitoring->getLast90Days();   // Últimos 90 dias
```

---

### Suporte por Driver

| Método | `database` | `single` |
|---|:----------:|:--------:|
| `getAllEvents()` |     ✅      | ❌ |
| `getEventById()` |     ✅      | ❌ |
| `getEventsByTypes()` |     ✅      | ❌ |
| `getEventsByTags()` |     ✅      | ✅* |
| `getByBatch()` |     ✅      | ❌ |
| `getTimelineByTag()` |     ✅      | ❌ |
| `gauge()` |     ✅      | ✅ |
| `increment()` |     ✅      | ✅ |
| `histogram()` |     ✅      | ✅ |
| `timer()` |     ✅      | ✅ |
| `getLast24Hours()` |     ✅      | ❌ |
| `getLast7Days()` |     ✅      | ❌ |
| `getLast15Days()` |     ✅      | ❌ |
| `getLast30Days()` |     ✅      | ❌ |
| `getLast60Days()` |     ✅      | ❌ |
| `getLast90Days()` |     ✅      | ❌ |
| `resolveEvent()` |     ✅      | ❌ |
| `resolveExceptionType()` |     ✅      | ❌ |
| `unresolveEvent()` |     ✅      | ❌ |
| `getUnresolvedExceptions()` |     ✅      | ❌ |

> *`getEventsByTags()` no driver `single` retorna apenas a lista de tipos disponíveis.

---

### Rotas HTTP de Consulta

O pacote disponibiliza rotas prontas para expor os eventos via API. Registre-as no `AppServiceProvider` ou `RouteServiceProvider`:

```php
use RiseTechApps\Monitoring\Monitoring;

// Registro básico: middleware ['api', 'auth:sanctum'] e ability `viewMonitoring`.
Monitoring::routes();
```

**Acesso fechado por padrão.** Sem `authorize`, todas as rotas exigem a ability
`viewMonitoring`, que o package define **negando todos** — as rotas expõem
payloads, e-mails, IPs e stack traces de toda a aplicação. Libere de um dos jeitos:

```php
// 1) redefinindo o Gate (ex.: no AppServiceProvider::boot)
Gate::define('viewMonitoring', fn ($user) => $user->is_admin);

// 2) ou passando abilities próprias (ver "Autorização por ação" abaixo)
Monitoring::routes(['authorize' => 'minha-permissao']);
```

Esquecer de configurar resulta em **403 para todos**, nunca em acesso aberto.
Rotas sem autenticação (`'middleware' => ['api']`) só passam se o Gate aceitar
visitante: `fn ($user = null) => ...`.

**Opções disponíveis:**

```php
Monitoring::routes([
    'middleware'        => ['api', 'auth:sanctum'], // middlewares customizados
    'authorize'         => 'view-monitoring',        // Gate/Policy de autorização
    'rate_limit'        => '120,1',                  // todas as rotas: 120 req/min
    'rate_limit_export' => '10,1',                   // + limite próprio do /export
    'rate_limit_search' => '30,1',                   // + limite próprio do /search
    'as'                => 'monitoring.',            // prefixo dos nomes das rotas
]);
```

**Limite de requisições (ligado por padrão).** As rotas consultam a mesma tabela que
a aplicação grava, e `/export` e `/search` são as consultas mais caras. Por isso:

| Limite | Padrão | Env | Rotas |
|---|---|---|---|
| `rate_limit` | 120/min | `MONITORING_RATE_LIMIT` | todas |
| `rate_limit_export` | 10/min | `MONITORING_RATE_LIMIT_EXPORT` | `POST /export` |
| `rate_limit_search` | 30/min | `MONITORING_RATE_LIMIT_SEARCH` | `GET /search` |

- Formato `"max,minutos"`; contagem por usuário (por IP sem login).
- Export e search contam no limite geral **e** no próprio — cada um com contador separado, então esgotar o export não bloqueia a leitura.
- Passou do limite: **429** com header `Retry-After`.
- `null` (na opção de `routes()` ou em `config/monitoring.php` → `routes`) desliga o limite.

**Autorização por ação.** `authorize` como string vale para todas as rotas. Como mapa,
cada ação tem a sua ability (Gate/Policy):

```php
Monitoring::routes(['authorize' => [
    'view'    => 'monitoring',          // leitura: listagem, busca, show, timeline, tags...
    'resolve' => 'monitoring.resolve',  // resolve, unresolve, resolve-exception
    'export'  => 'monitoring.export',   // POST /export
]]);
```

- `view` é obrigatória no mapa; `resolve`/`export` ausentes usam a de `view`.
- Chave desconhecida ou mapa sem `view` lança `InvalidArgumentException` no boot.
- O package não cria essas abilities: defina-as no app (`Gate::define`, policy ou o seu sistema de permissões). A única que ele define é a `viewMonitoring` do padrão, negando todos.

**Endpoints registrados:**

| Método | URI | Nome | Descrição |
|---|---|---|---|
| `GET` | `/monitoring` | `monitoring.index` | Lista todos os eventos |
| `GET` | `/monitoring/{id}` | `monitoring.show` | Detalhe de um evento + relacionados |
| `GET` | `/monitoring/type/{type}` | `monitoring.type` | Filtra por tipo |
| `POST` | `/monitoring/tags` | `monitoring.tags` | Eventos com as tags do body (`{"tags": {...}}`, obrigatório) |
| `GET` | `/monitoring/timeline/{tag}/{value}` | `monitoring.timeline` | Timeline cronológico por tag |

**Rotas de Health Check:**

| Método | URI | Nome | Descrição |
|---|---|---|---|
| `GET` | `/monitoring/health` | `monitoring.health` | Verifica saúde da aplicação (DB, Cache, Queue, Storage) |

**Rotas de Busca e Comparação:**

| Método | URI | Nome | Descrição |
|---|---|---|---|
| `GET` | `/monitoring/search` | `monitoring.search` | Busca por substring (parâmetro `days` limita a janela, padrão 30) |
| `GET` | `/monitoring/compare` | `monitoring.compare` | Compara métricas entre dois períodos |
| `GET` | `/monitoring/metrics/{name}` | `monitoring.metrics` | Agregados de uma métrica: count, avg, min, max, sum, p50/p95/p99 (`?period=1 hour`) |

**Rotas de Resolução de Exceções:**

| Método | URI | Nome | Descrição |
|---|---|---|---|
| `GET` | `/monitoring/exceptions/unresolved` | `monitoring.exceptions.unresolved` | Lista exceções não resolvidas agrupadas por tipo |
| `POST` | `/monitoring/resolve-exception` | `monitoring.exceptions.resolve-type` | Marca todas as exceções de um tipo como resolvidas |
| `POST` | `/monitoring/{id}/resolve` | `monitoring.resolve` | Marca um evento específico como resolvido |
| `POST` | `/monitoring/{id}/unresolve` | `monitoring.unresolve` | Remove o status de resolvido de um evento |

Parâmetros inválidos respondem **422 JSON** (`message` + `errors`), com ou sem `Accept: application/json`.
Datas `from`/`to` são dias (`Y-m-d`) e o dia de `to` entra inteiro. `{id}` que não é UUID responde 404.
`/compare` aceita `last_24_hours`, `last_7_days`, `last_30_days` (ou `24h`, `7d`, `30d`) e `previous_24_hours`, `previous_7_days`, `previous_30_days`.

> As rotas do painel de monitoramento usam automaticamente o middleware `monitoring.disable` para não serem monitoradas.

---

### Timeline por Tag

Visualize o fluxo completo de eventos relacionados a uma tag específica em ordem cronológica. Útil para rastrear o ciclo de vida de um pedido, usuário, ou qualquer entidade monitorada.

#### Endpoint

```bash
GET /monitoring/timeline/{tag}/{value}?period=24%20hours
```

**Parâmetros:**

| Parâmetro | Tipo | Obrigatório | Descrição |
|-----------|------|-------------|-----------|
| `tag` | string | Sim | Nome da tag (ex: `pedido_id`) |
| `value` | string | Sim | Valor da tag (ex: `123`) |
| `period` | string | Não | Período de busca. Padrão: `24 hours`. Opções: `1 hour`, `6 hours`, `12 hours`, `24 hours`, `7 days`, `30 days`, `90 days` |

#### Exemplos de uso

**Timeline de um pedido:**

```bash
GET /monitoring/timeline/pedido_id/123?period=24%20hours
```

**Timeline de um usuário específico:**

```bash
GET /monitoring/timeline/user_id/550e8400-e29b-41d4-a716-446655440000?period=7%20days
```

#### Resposta

```json
{
  "tag": "pedido_id",
  "value": "123",
  "period": "24 hours",
  "total_batches": 2,
  "timeline": [
    {
      "batch_id": "abc-123-uuid",
      "started_at": "2025-01-15 10:23:15",
      "timeline": [
        {
          "id": "...",
          "type": "request",
          "type_label": "Requisição HTTP",
          "icon": "🌐",
          "content": { "method": "POST", "uri": "/api/pedidos", ... },
          "tags": { "pedido_id": "123" },
          "created_at": "2025-01-15 10:23:15"
        },
        {
          "id": "...",
          "type": "query",
          "type_label": "Query SQL",
          "icon": "🗄️",
          "content": { "sql": "INSERT INTO pedidos...", "time_ms": 45 },
          "tags": { "pedido_id": "123" },
          "created_at": "2025-01-15 10:23:15"
        },
        {
          "id": "...",
          "type": "job",
          "type_label": "Job",
          "icon": "⚙️",
          "content": { "displayName": "ProcessarPedidoJob", ... },
          "tags": { "pedido_id": "123" },
          "created_at": "2025-01-15 10:23:16"
        },
        {
          "id": "...",
          "type": "mail",
          "type_label": "E-mail",
          "icon": "📧",
          "content": { "subject": "Pedido #123 recebido", ... },
          "tags": { "pedido_id": "123" },
          "created_at": "2025-01-15 10:23:18"
        }
      ],
      "duration_ms": 3000,
      "event_count": 4
    },
    {
      "batch_id": "def-456-uuid",
      "started_at": "2025-01-15 14:45:22",
      "timeline": [
        {
          "id": "...",
          "type": "request",
          "type_label": "Requisição HTTP",
          "icon": "🌐",
          "content": { "method": "PUT", "uri": "/api/pedidos/123", ... },
          "tags": { "pedido_id": "123" },
          "created_at": "2025-01-15 14:45:22"
        },
        {
          "id": "...",
          "type": "query",
          "type_label": "Query SQL",
          "icon": "🗄️",
          "content": { "sql": "UPDATE pedidos...", "time_ms": 23 },
          "tags": { "pedido_id": "123" },
          "created_at": "2025-01-15 14:45:22"
        }
      ],
      "duration_ms": 800,
      "event_count": 2
    }
  ]
}

> **Nota:** Os eventos são agrupados por `batch_id` único. Se múltiplos eventos 
> compartilharem o mesmo batch_id, você recebe apenas uma entrada na timeline 
> contendo todos os eventos relacionados.
```

#### Uso programático

```php
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;

class PedidoController extends Controller
{
    public function __construct(
        protected MonitoringRepositoryInterface $monitoring
    ) {}

    public function timeline(string $pedidoId)
    {
        // Busca todos os eventos relacionados ao pedido nas últimas 24h
        // Agrupados por batch_id único
        $timeline = $this->monitoring->getTimelineByTag('pedido_id', $pedidoId, '24 hours');

        return response()->json([
            'pedido_id' => $pedidoId,
            'total_operacoes' => $timeline->count(),
            'operacoes' => $timeline->map(function ($batch) {
                return [
                    'batch_id' => $batch['batch_id'],
                    'inicio' => $batch['started_at'],
                    'fim' => $batch['timeline']->last()['created_at'] ?? null,
                    'duracao_ms' => $batch['duration_ms'],
                    'eventos' => $batch['event_count'],
                    'passos' => $batch['timeline']->map(fn ($e) => [
                        'hora' => $e['created_at'],
                        'tipo' => $e['type_label'],
                        'icone' => $e['icon'],
                    ]),
                ];
            }),
        ]);
    }
}
```

---

### Gerenciamento de Exceções Resolvidas

O pacote permite marcar exceções como "resolvidas", facilitando o acompanhamento de bugs e evitando poluição visual no dashboard.

#### Campos adicionais na resposta

Quando um evento é resolvido, os seguintes campos são adicionados à resposta:

```php
[
  'id'             => '...',
  'uuid'           => '...',
  'type'           => 'exception',
  'content'        => [...],
  // ... outros campos ...
  'resolved_at'    => '2025-01-15 14:30:00',  // quando foi resolvido
  'resolved_by'    => 'user@example.com',     // quem resolveu
  'is_resolved'    => true,                   // flag booleana
]
```

#### Listar exceções não resolvidas

```bash
GET /monitoring/exceptions/unresolved
```

**Resposta:**
```json
[
  {
    "exception_class": "App\\Exceptions\\CustomException",
    "count": 15,
    "last_occurrence": "2025-01-15 10:23:00"
  },
  {
    "exception_class": "Illuminate\\Validation\\ValidationException",
    "count": 3,
    "last_occurrence": "2025-01-15 09:45:00"
  }
]
```

#### Marcar uma exceção como resolvida

```bash
POST /monitoring/{id}/resolve
```

`resolved_by` é preenchido com o ID do usuário autenticado no request (não é aceito no body).

#### Marcar múltiplas exceções do mesmo tipo como resolvidas

```bash
POST /monitoring/resolve-exception
Content-Type: application/json

{
  "exception_class": "App\\Exceptions\\CustomException"
}
```

**Resposta:**
```json
{
  "message": "15 exceções marcadas como resolvidas.",
  "exception_class": "App\\Exceptions\\CustomException",
  "count": 15
}
```

#### Desfazer a resolução

```bash
POST /monitoring/{id}/unresolve
```

#### Uso programático

```php
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;

class ExceptionController extends Controller
{
    public function __construct(
        protected MonitoringRepositoryInterface $monitoring
    ) {}

    // Marcar como resolvida
    public function resolve(string $id)
    {
        $success = $this->monitoring->resolveEvent(
            $id,
            auth()->user()?->email
        );

        return $success
            ? response()->json(['message' => 'Resolvido!'])
            : response()->json(['message' => 'Não encontrado'], 404);
    }

    // Listar não resolvidas
    public function unresolved()
    {
        $exceptions = $this->monitoring->getUnresolvedExceptions();

        return response()->json($exceptions);
    }
}
```

---

## Health Check

Endpoint para verificar a saúde da aplicação e suas dependências.

### Endpoint

```bash
GET /monitoring/health
```

### Resposta

```json
{
    "status": "healthy",
    "checks": {
        "database": { "status": "ok" },
        "cache": { "status": "ok", "driver": "redis" },
        "queue": { "status": "ok", "driver": "redis", "queue_size": 0 },
        "storage": { "status": "ok", "disk": "local" }
    },
    "performance": {
        "apdex_score": 0.94,
        "throughput_per_minute": 245,
        "error_rate_percent": 0.5
    },
    "timestamp": "2025-01-15T10:30:00Z"
}
```

### Status possíveis

| Status | Significado |
|---|---|
| `healthy` | Todos os sistemas OK |
| `degraded` | Algum sistema com problemas leves |
| `unhealthy` | Falha crítica em algum sistema |

### Uso em Load Balancers

```bash
# Health check para load balancer
GET /monitoring/health

# Retorna 200 se healthy/degraded
# Retorna 503 se unhealthy
```

---

## Auditoria (eventos)

As ações sensíveis disparam eventos do Laravel. O package **não grava auditoria**:
a aplicação ouve e registra onde quiser (tabela própria, log de atividades, Slack...).
Sem listener, nada muda.

| Evento | Quando | Propriedades |
|---|---|---|
| `MonitoringExported` | fim de um export (`POST /export` ou `monitoring:export`) | `user` (null no console), `filters`, `format`, `rows`, `source` (`http`/`console`) |
| `MonitoringEventResolved` | `POST /{id}/resolve` | `user`, `eventId` |
| `MonitoringEventUnresolved` | `POST /{id}/unresolve` | `user`, `eventId` |
| `MonitoringExceptionTypeResolved` | `POST /resolve-exception` | `user`, `exceptionClass`, `count` |
| `MonitoringEntriesRedacted` | `monitoring:redact` | `scanned`, `changed`, `days` (null = tudo), `dryRun` |

Todos em `RiseTechApps\Monitoring\Events`. Exemplo:

```php
use Illuminate\Support\Facades\Event;
use RiseTechApps\Monitoring\Events\MonitoringExported;

Event::listen(MonitoringExported::class, function (MonitoringExported $e) {
    Log::channel('audit')->info('Logs do monitoring exportados', [
        'user'    => $e->user?->getAuthIdentifier(),
        'filters' => $e->filters,
        'rows'    => $e->rows,
    ]);
});
```

Os eventos do próprio package (`RiseTechApps\Monitoring\Events\*`) nunca são
gravados pelo `EventWatcher` — seria log do log.

---

## Sistema de Alertas

Configure notificações automáticas para eventos críticos via Slack, Discord, Telegram, webhook genérico ou Email.

> **Envio assíncrono:** as notificações padrão (Slack/Discord/Telegram/Webhook/Email) são
> **enfileiradas** (`SendMonitoringAlertJob`, um job por canal, com retry), fora do
> caminho da request. **Requer um worker de fila ativo**; com `QUEUE_CONNECTION=sync`
> o envio roda inline.

### Configuração

```php
// config/monitoring.php
'alerts' => [
    'enabled' => env('MONITORING_ALERTS_ENABLED', true),

    // Webhooks
    'slack_webhook' => env('MONITORING_SLACK_WEBHOOK'),
    'discord_webhook' => env('MONITORING_DISCORD_WEBHOOK'),

    // Telegram
    'telegram' => [
        'bot_token' => env('MONITORING_TELEGRAM_BOT_TOKEN'),
        'chat_id'   => env('MONITORING_TELEGRAM_CHAT_ID'),
        'thread_id' => env('MONITORING_TELEGRAM_THREAD_ID'), // tópico (grupo fórum)
    ],

    // Webhook genérico (n8n, ntfy, sistema próprio)
    'webhook' => [
        'url'    => env('MONITORING_WEBHOOK_URL'),
        'format' => env('MONITORING_WEBHOOK_FORMAT', 'json'), // json | text
        'secret' => env('MONITORING_WEBHOOK_SECRET'),         // assina com HMAC
        'token'  => env('MONITORING_WEBHOOK_TOKEN'),          // Authorization: Bearer
    ],

    // Fuso do "Horário" nas mensagens (vazio = app.timezone)
    'timezone' => env('MONITORING_ALERTS_TIMEZONE'),

    // Nome do servidor, na 1ª linha de toda mensagem (vazio = sem a linha)
    'server_name' => env('MONITORING_SERVER_NAME'),

    // Email
    'email' => [
        'enabled' => true,
        'to' => ['devops@empresa.com'],
        'from' => 'monitoring@empresa.com',
    ],

    // Thresholds (0 desliga)
    'thresholds' => [
        'exceptions_per_minute' => 10,     // pico de exceções
        'failed_jobs_per_hour' => 5,       // pico de jobs falhos
        'slow_request_ms' => 5000,         // request lenta, por método + rota
        'slow_query_ms' => 1000,           // query lenta, por SQL
        'slow_queries_per_minute' => 10,   // pico de queries lentas
        'error_rate_percent' => 5.0,       // % de 5xx no minuto...
        'error_rate_min_requests' => 20,   // ...a partir de N requests no minuto
        'entries_per_hour' => 0,           // volume: linhas por tipo na hora
        'entries_per_hour_by_type' => ['event' => 20000],
    ],

    // Exceção: avisa a 1ª de cada fingerprint; de novo só após o prazo
    'notify_each_exception' => true,
    'exception_cooldown_minutes' => 60,

    // Demais alertas: cooldown por chave (mesma rota, job, query ou pico)
    'cooldown_minutes' => 5,
],
```

### Variáveis de ambiente

```env
MONITORING_ALERTS_ENABLED=true
MONITORING_SLACK_WEBHOOK=https://hooks.slack.com/services/...
MONITORING_DISCORD_WEBHOOK=https://discord.com/api/webhooks/...
MONITORING_TELEGRAM_BOT_TOKEN=123456:ABC...
MONITORING_TELEGRAM_CHAT_ID=-1001234567890
MONITORING_TELEGRAM_THREAD_ID=
MONITORING_WEBHOOK_URL=https://n8n.empresa.com/webhook/monitoring
MONITORING_WEBHOOK_SECRET=
MONITORING_ALERTS_TIMEZONE=America/Sao_Paulo
MONITORING_SERVER_NAME="Servidor de App's"
MONITORING_ALERTS_EMAIL_TO=devops@empresa.com,admin@empresa.com
MONITORING_ALERT_EXCEPTION_COOLDOWN=60
MONITORING_ALERT_ENTRIES_PER_HOUR=50000
```

### Telegram: tópicos e webhook genérico

**Telegram em tópicos.** Num grupo em modo fórum, cada sistema pode cair no seu
tópico: o mesmo `MONITORING_TELEGRAM_CHAT_ID` (do grupo, `-100…`) em todos e um
`MONITORING_TELEGRAM_THREAD_ID` por sistema. O id do tópico é o número no fim do
link de uma mensagem dele (`https://t.me/c/<grupo>/<tópico>/<mensagem>`).
O bot precisa estar no grupo com permissão para enviar mensagens.

**Webhook genérico.** Com `MONITORING_WEBHOOK_URL` cada alerta vira um POST:

```json
{
  "subject": "🚨 Exceção",
  "text": "*🚨 Exceção*\n\n*Classe:* RuntimeException\n...",
  "app": "orchestrator-server",
  "environment": "production",
  "host": "e4738a66229a",
  "sent_at": "2026-12-03T10:10:00+00:00"
}
```

`text` usa o markdown simples dos outros canais (`*negrito*`).

- **n8n / sistema próprio:** formato `json`. Com `MONITORING_WEBHOOK_SECRET`, valide
  o header `X-Monitoring-Signature`:
  ```php
  hash_equals('sha256=' . hash_hmac('sha256', $request->getContent(), $secret),
      $request->header('X-Monitoring-Signature'));
  ```
- **ntfy** (notificação no celular): `MONITORING_WEBHOOK_URL=https://ntfy.sh/<tópico>`
  e `MONITORING_WEBHOOK_FORMAT=text`. O assunto vira o título; num servidor ntfy
  com login, use `MONITORING_WEBHOOK_TOKEN`. No ntfy.sh público o nome do tópico
  é a única proteção: use um nome longo e aleatório.
- **Google Chat / Teams:** pedem um JSON próprio; passe pelo n8n.

### Alertas Disparados

| `type` | Quando | Uma vez por |
|---|---|---|
| `exception` | toda exceção nova | fingerprint, a cada `exception_cooldown_minutes` |
| `request` | request ≥ `slow_request_ms` | método + rota, a cada `cooldown_minutes` |
| `job` | job falhou | classe do job |
| `query` | query ≥ `slow_query_ms` | SQL normalizado |
| `exception_rate` | ≥ `exceptions_per_minute` no minuto | janela |
| `job_failure_rate` | ≥ `failed_jobs_per_hour` na hora | janela |
| `slow_query_rate` | ≥ `slow_queries_per_minute` no minuto | janela |
| `error_rate` | 5xx ≥ `error_rate_percent` no minuto (todo request, antes da amostragem) | janela |
| `volume` | um tipo ≥ `entries_per_hour` linhas na hora | tipo, a cada 60 min |

Nos alertas por taxa, `$entry->content` traz `count`, `limit` e `window`.
`AlertTriggered::$context` traz `key`, `subject` e `message` (o mesmo texto
enviado aos canais padrão, com app, ambiente e host).

### Cooldown

O cooldown é por **chave**, não por tipo: a mesma exceção repetindo não volta
a avisar (vira o alerta de pico), mas uma exceção diferente avisa na hora.
O controle é atômico (`Cache::add` no store do monitoring), então vários
workers não mandam o mesmo alerta.

---

## Relatórios Automáticos

Gere relatórios periódicos (diário, semanal, mensal) com métricas e estatísticas completas do sistema de monitoramento.

### Configuração

```php
// config/monitoring.php
'reports' => [
    'auto_schedule' => env('MONITORING_REPORTS_AUTO_SCHEDULE', false),
    'timezone' => 'America/Sao_Paulo',

    'daily' => [
        'enabled' => true,
        'send_at' => '08:00',
    ],
    'weekly' => [
        'enabled' => true,
        'send_at' => '08:00',
        'day' => 'monday',
    ],
    'monthly' => [
        'enabled' => true,
        'send_at' => '08:00',
    ],

    'channels' => [
        'email' => [
            'enabled' => true,
            'to' => ['devops@empresa.com'],
            'from' => 'monitoring@empresa.com',
        ],
        'slack' => ['enabled' => true],
        'discord' => ['enabled' => true],
    ],
],
```

### Variáveis de Ambiente

```env
MONITORING_REPORTS_AUTO_SCHEDULE=true
MONITORING_REPORT_EMAIL_TO=devops@empresa.com,admin@empresa.com
MONITORING_REPORT_EMAIL_FROM=monitoring@empresa.com

# Canais
MONITORING_REPORT_EMAIL_ENABLED=true
MONITORING_REPORT_SLACK_ENABLED=true
MONITORING_REPORT_DISCORD_ENABLED=false
```

### Comando Artisan

```bash
# Gerar relatório diário
php artisan monitoring:report daily

# Gerar e enviar automaticamente
php artisan monitoring:report daily --send

# Enviar para canais específicos
php artisan monitoring:report weekly --send --channels=email,slack

# Preview no console
php artisan monitoring:report monthly --preview

# Salvar HTML no storage
php artisan monitoring:report daily --save
```

### Conteúdo do Relatório

Cada relatório inclui:

**1. Resumo Executivo**
- Total de eventos
- Exceções, requisições, jobs
- Taxa de erro
- Tempo médio de resposta

**2. Métricas de Performance**
- Apdex Score
- Tempo mínimo, máximo e médio
- Queries lentas

**3. Eventos por Tipo**
- Distribuição percentual
- Gráficos de barras

**4. Top Erros**
- Exceções mais frequentes (não resolvidas)
- Contagem de ocorrências

**5. Tendências**
- Comparação com período anterior
- Indicadores de crescimento/queda

### Agendamento Automático

Com `MONITORING_REPORTS_AUTO_SCHEDULE=true`:

| Relatório | Frequência | Horário |
|-----------|-----------|---------|
| Diário | Todo dia | 08:00 |
| Semanal | Segundas-feiras | 08:00 |
| Mensal | Dia 1 de cada mês | 08:00 |

---

## Relatórios Customizáveis (100% Autônomo)

O sistema de relatórios permite **100% de autonomia** no envio. Você pode usar:

1. **Handlers Customizados** - Substituir canais específicos ou todos
2. **Event Listener** - Controle total via evento `ReportGenerated`
3. **Notificações Padrão** - Email, Slack, Discord (funciona sem configuração extra)

### Controle Total - Desabilitar Padrão

Para usar **apenas** suas notificações customizadas:

```php
// Em um ServiceProvider
use RiseTechApps\Monitoring\Services\Reporting\ReportService;

public function boot(): void
{
    // Desabilita notificações padrão
    ReportService::disableDefaultNotifications();
}
```

### Handler Customizado para Relatórios

Implemente `ReportHandlerInterface` para criar seu próprio envio:

```php
<?php

namespace App\Monitoring\Handlers;

use RiseTechApps\Monitoring\Contracts\ReportHandlerInterface;

class MinhaNotificacaoEmail implements ReportHandlerInterface
{
    public function send(array $report, string $html, array $config = []): bool
    {
        // Use sua própria lógica de envio
        return \Mail::send('minha-view-relatorio', [
            'relatorio' => $report,
        ], function ($message) use ($report, $config) {
            $message->to($config['to'] ?? 'admin@empresa.com')
                ->subject($report['period_label']);
        });
    }

    public function isConfigured(array $config = []): bool
    {
        return !empty($config['to']);
    }

    public function getName(): string
    {
        return 'minha_notificacao_email';
    }

    public function getSupportedChannels(): array
    {
        return ['email']; // Substitui só o email
        // return []; // Todos os canais
        // return ['email', 'slack']; // Email + Slack
    }
}
```

Registre o handler:

```php
use RiseTechApps\Monitoring\Services\Reporting\ReportService;
use App\Monitoring\Handlers\MinhaNotificacaoEmail;

public function boot(): void
{
    // Substitui apenas o canal de email
    ReportService::registerHandler('meu_email', new MinhaNotificacaoEmail());
    
    // Ou desabilita padrão e usa só o seu
    ReportService::disableDefaultNotifications();
}
```

Configure no `config/monitoring.php`:

```php
'reports' => [
    // ... outras configurações ...
    
    'custom_handlers' => [
        'meu_email' => [
            'to' => 'admin@empresa.com',
            'from' => 'monitoring@empresa.com',
        ],
    ],
],
```

### Evento ReportGenerated

Ouça o evento para controle total:

```php
<?php

namespace App\Listeners;

use RiseTechApps\Monitoring\Events\ReportGenerated;

class EnviarMeuRelatorio
{
    public function handle(ReportGenerated $event): void
    {
        // Acesso completo aos dados
        $period = $event->report['period'];      // 'daily', 'weekly', 'monthly'
        $summary = $event->report['summary'];    // Métricas
        $html = $event->html;                     // HTML renderizado
        $channels = $event->channels;            // Canais solicitados
        
        // Envio customizado
        foreach ($channels as $channel) {
            match($channel) {
                'email' => $this->enviarEmailCustom($event),
                'slack' => $this->enviarSlackCustom($event),
                default => null,
            };
        }
        
        // Suprime envio padrão (100% autônomo)
        $event->markAsHandled();
        $event->suppressDefaultNotifications();
    }
}
```

Registre no `EventServiceProvider`:

```php
protected $listen = [
    \RiseTechApps\Monitoring\Events\ReportGenerated::class => [
        \App\Listeners\EnviarMeuRelatorio::class,
    ],
];
```

### Comparativo: Alertas vs Relatórios

| Recurso | Alertas (runtime) | Relatórios (periódicos) |
|---------|-------------------|-------------------------|
| Interface | `AlertHandlerInterface` | `ReportHandlerInterface` |
| Evento | `AlertTriggered` | `ReportGenerated` |
| Service | `AlertService` | `ReportService` |
| Contexto | Evento individual (exceção, etc) | Dados agregados do período |
| Dados | `IncomingEntry` | `array $report` + `string $html` |
| Canais | Email, Slack, Discord | Email, Slack, Discord |

---

## Notificações Customizáveis (Alertas)

Além dos canais padrão (Slack, Discord, Email), você pode criar notificações customizadas usando **Handlers** ou ouvindo o evento `AlertTriggered`.

### Método 1: Handler Customizado (Recomendado)

Crie uma classe implementando `AlertHandlerInterface`:

```php
<?php

namespace App\Monitoring\Handlers;

use RiseTechApps\Monitoring\Contracts\AlertHandlerInterface;
use RiseTechApps\Monitoring\Entry\IncomingEntry;

class TelegramAlertHandler implements AlertHandlerInterface
{
    public function send(string $type, IncomingEntry $entry, array $config = []): bool
    {
        $botToken = $config['bot_token'] ?? config('services.telegram.bot_token');
        $chatId = $config['chat_id'] ?? config('services.telegram.chat_id');

        $message = $this->formatMessage($type, $entry);

        $response = Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'HTML',
        ]);

        return $response->successful();
    }

    public function isConfigured(array $config = []): bool
    {
        return !empty($config['bot_token']) && !empty($config['chat_id']);
    }

    public function getName(): string
    {
        return 'telegram';
    }

    private function formatMessage(string $type, IncomingEntry $entry): string
    {
        $content = $entry->content;

        return match ($type) {
            'exception' => "<b>🚨 Exceção</b>\n" .
                "Classe: {$content['class']}\n" .
                "Mensagem: {$content['message']}",
            'request' => "<b>⏱️ Requisição Lenta</b>\n" .
                "{$content['method']} {$content['uri']}\n" .
                "Duração: {$content['duration']}ms",
            default => "<b>Alerta:</b> {$type}",
        };
    }
}
```

Registre o handler em um `ServiceProvider`:

```php
<?php

namespace App\Providers;

use App\Monitoring\Handlers\TelegramAlertHandler;
use Illuminate\Support\ServiceProvider;
use RiseTechApps\Monitoring\Services\Alerts\AlertService;

class MonitoringServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Registra o handler customizado
        AlertService::registerHandler('telegram', new TelegramAlertHandler());
    }
}
```

Configure o handler no `config/monitoring.php`:

```php
'alerts' => [
    'enabled' => true,

    // ... configurações padrão ...

    // Handlers customizados
    'custom_handlers' => [
        'telegram' => [
            'bot_token' => env('TELEGRAM_BOT_TOKEN'),
            'chat_id' => env('TELEGRAM_CHAT_ID'),
        ],
    ],
],
```

### Método 2: Event Listener

Ouça o evento `AlertTriggered` para executar ações customizadas:

```php
<?php

namespace App\Listeners;

use RiseTechApps\Monitoring\Events\AlertTriggered;

class SendPagerDutyNotification
{
    public function handle(AlertTriggered $event): void
    {
        // Apenas para exceções críticas
        if ($event->type !== 'exception') {
            return;
        }

        $content = $event->entry->content;

        // Envia para PagerDuty
        Http::post(config('services.pagerduty.webhook'), [
            'routing_key' => config('services.pagerduty.key'),
            'event_action' => 'trigger',
            'payload' => [
                'summary' => $content['message'],
                'severity' => 'critical',
                'source' => $content['file'] ?? 'unknown',
            ],
        ]);

        // Marca como handled para pular notificações padrão (opcional)
        // $event->markAsHandled();
    }
}
```

Registre o listener no `EventServiceProvider`:

```php
protected $listen = [
    \RiseTechApps\Monitoring\Events\AlertTriggered::class => [
        \App\Listeners\SendPagerDutyNotification::class,
    ],
];
```

### Desabilitar Notificações Padrão

Para usar apenas notificações customizadas:

```php
use RiseTechApps\Monitoring\Services\Alerts\AlertService;

// Em um ServiceProvider::boot()
AlertService::disableDefaultNotifications();
```

Para reabilitar:

```php
AlertService::enableDefaultNotifications();
```

### Ordem de Processamento

1. Evento `AlertTriggered` é disparado → listeners podem processar
2. Se `$event->handled = true`, notificações padrão são ignoradas
3. Handlers customizados são executados
4. Notificações padrão (Slack/Discord/Email) são enviadas (se não desabilitadas)

### Exemplo: Notificação para Múltiplos Canais

```php
// Handler para Microsoft Teams
class TeamsAlertHandler implements AlertHandlerInterface
{
    public function send(string $type, IncomingEntry $entry, array $config = []): bool
    {
        $webhook = $config['webhook_url'];

        $card = [
            '@type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'themeColor' => $this->getColorForType($type),
            'summary' => "Alerta: {$type}",
            'sections' => [
                [
                    'activityTitle' => "Alerta de Monitoramento: {$type}",
                    'facts' => $this->buildFacts($entry),
                ],
            ],
        ];

        Http::post($webhook, $card);
        return true;
    }

    public function isConfigured(array $config = []): bool
    {
        return !empty($config['webhook_url']);
    }

    public function getName(): string
    {
        return 'teams';
    }
}
```

---

## Performance Monitoring

Métricas avançadas de performance calculadas automaticamente.

### Configuração

```php
'performance' => [
    'track_memory_peaks' => true,
    'track_db_connections' => true,
    'track_cache_hits' => true,

    'apdex' => [
        'threshold' => 500,   // ms - satisfatório
        'tolerable' => 2000,  // ms - tolerável
    ],
],
```

### Métricas Calculadas

#### Apdex Score

Mede satisfação do usuário (0.0 a 1.0):
- `1.0` = Perfeito
- `0.94-0.99` = Excelente
- `0.85-0.93` = Bom
- `0.70-0.84` = Justo
- `< 0.70` = Ruim

#### Throughput

Requisições por minuto processadas.

#### Latência Percentil

| Métrica | Significado |
|---|---|
| `p50` (mediana) | 50% das requisições são mais rápidas que isso |
| `p95` | 95% das requisições são mais rápidas |
| `p99` | 99% das requisições são mais rápidas |

#### Exemplo de resposta

```json
{
    "apdex_score": 0.94,
    "throughput_per_minute": 245,
    "error_rate_percent": 0.5,
    "latency": {
        "p50": 120,
        "p95": 450,
        "p99": 890,
        "avg": 180,
        "min": 45,
        "max": 1200
    },
    "memory": {
        "peak_avg_mb": 64,
        "peak_max_mb": 128
    }
}
```

---

## Filtros Avançados na API

### Parâmetros de busca

```bash
# Filtrar por tipo e período
GET /monitoring?type=exception&from=2025-01-01&to=2025-01-15

# Apenas exceções não resolvidas
GET /monitoring?type=exception&unresolved=true

# Ordenação personalizada
GET /monitoring?sort=created_at&order=asc&per_page=25

# Busca full-text
GET /monitoring/search?q=PaymentException

# Busca por tipo específico
GET /monitoring/search?q=TimeoutException&type=exception
```

### Total da listagem

`GET /monitoring` responde no formato da tabela do painel:

```json
{
    "data": [ ... ],
    "recordsTotal": 22215631,
    "recordsFiltered": 22215631,
    "totalIsExact": false,
    "totalPages": 888626,
    "perPage": 25,
    "current_page": 1
}
```

Um `count(*)` exato obriga o banco a ler a tabela inteira — numa tabela de
22 milhões de linhas, 50 segundos para uma página que sai em 10 ms. Por isso o
total é calculado assim:

| Situação | Total | `totalIsExact` |
|---|---|---|
| Sem filtro, tabela acima do teto | Estimativa das estatísticas do banco (PostgreSQL `pg_class.reltuples`, somando as partições; MySQL `information_schema`) — ~1 ms | `false` |
| Com filtro, mais linhas que o teto | O próprio teto (conta no máximo `count_limit + 1` linhas) | `false` |
| Abaixo do teto / SQLite / sem estatística | `count(*)` exato | `true` |

Com `totalIsExact: false`, mostre o total como aproximado (`~22 mi`) ou como
mínimo (`10.000+`). O teto fica em `config/monitoring.php`:

```php
'pagination' => [
    'count_limit' => (int) env('MONITORING_COUNT_LIMIT', 10000), // 0 = count exato sempre
],
```

A estimativa do PostgreSQL é atualizada pelo autovacuum/`ANALYZE` — pode
diferir alguns por cento do real. Páginas muito distantes (`page` alto) seguem
caras por causa do `OFFSET`: prefira filtrar por período (`from`/`to`).

### Comparação de Períodos

```bash
GET /monitoring/compare?period1=last_7_days&period2=previous_7_days
```

**Resposta:**

```json
{
    "period1": {
        "name": "last_7_days",
        "data": { "total": 1250, "by_type": {...} }
    },
    "period2": {
        "name": "previous_7_days",
        "data": { "total": 980, "by_type": {...} }
    },
    "changes": {
        "total_diff": 270,
        "total_percent": 27.55
    }
}
```

---

## Política de Retenção Inteligente

Configure retenção diferenciada por tipo de dado.

### Configuração

```php
'retention' => [
    'days' => 90,  // Padrão fallback

    // Políticas granulares
    'granular' => [
        'exceptions' => 90,   // Manter exceções por mais tempo
        'requests'   => 30,   // Requisições por menos tempo
        'jobs'       => 60,
        'queries'    => 7,    // Queries por pouco tempo
        'cache'      => 7,
        'metrics'    => 30,
    ],

    // Manter exceções não resolvidas além do prazo
    'keep_unresolved' => true,
],
```

### Comando de retenção

```bash
# Retenção padrão
php artisan monitoring:retention

# Com políticas granulares
php artisan monitoring:retention --granular

# Manter exceções não resolvidas
php artisan monitoring:retention --keep-unresolved

# Simular sem executar
php artisan monitoring:retention --dry-run
```

### Agendamento automático

```php
// App/Console/Kernel.php
protected function schedule(Schedule $schedule): void
{
    $schedule->command('monitoring:retention --granular --force')
        ->dailyAt('02:00');
}
```

---

**Exemplos de requisição:**

```bash
# Todos os eventos
GET /monitoring

# Evento específico com relacionados
GET /monitoring/018e4b2a-1234-7000-abcd-ef0123456789

# Filtrar por tipo
GET /monitoring/type/exception
GET /monitoring/type/request
GET /monitoring/type/job

# Listar tipos disponíveis
POST /monitoring/tags
```

---

### Exemplo Completo: Dashboard de Monitoramento

```php
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;
use RiseTechApps\Monitoring\Entry\EntryType;

class MonitoringDashboardController extends Controller
{
    public function __construct(
        protected MonitoringRepositoryInterface $monitoring
    ) {}

    public function index()
    {
        return response()->json([
            'resumo' => [
                'requisicoes'  => $this->monitoring->getEventsByTypes(EntryType::REQUEST)->count(),
                'excecoes'     => $this->monitoring->getEventsByTypes(EntryType::EXCEPTION)->count(),
                'jobs_falhos'  => $this->monitoring->getEventsByTypes(EntryType::JOB)
                                    ->where('content.status', 'failed')->count(),
            ],
            'ultimas_24h'  => $this->monitoring->getLast24Hours(),
            'ultimos_7d'   => $this->monitoring->getLast7Days(),
        ]);
    }

    public function show(string $id)
    {
        return response()->json(
            $this->monitoring->getEventById($id)
        );
    }

    public function byBatch(string $batchId)
    {
        // Útil para ver tudo que aconteceu em uma requisição específica:
        // request + events + jobs + gates disparados juntos
        return response()->json(
            $this->monitoring->getByBatch($batchId)
        );
    }
}
```

---

## Diagnóstico e Troubleshooting

### Testar Watchers (`monitoring:test-watchers)

Execute um diagnóstico completo para verificar se todos os watchers estão funcionando corretamente. O comando dispara eventos de teste e verifica se foram registrados no banco.

```bash
# Teste completo
php artisan monitoring:test-watchers

# Com detalhes
php artisan monitoring:test-watchers --verbose

# Aguardar mais tempo entre testes
php artisan monitoring:test-watchers --wait=3

# Não limpar registros de teste (para debug)
php artisan monitoring:test-watchers --no-cleanup
```

#### Testes executados

| Watcher | Evento de Teste | O que é verificado |
|---------|-----------------|-------------------|
| Exception | Exception de teste | Captura de exceções |
| Query | SELECT simples | Monitoramento de queries |
| Cache | Write, Hit, Miss, Delete | Operações de cache |
| Log | Log::info() | Mensagens de log |
| Event | Evento de locale | Eventos disparados |
| Gate | Gate de teste | Autorizações |
| Mail | Mailable de teste | Envio de e-mail |
| Notification | Notificação de teste | Notificações |
| HTTP Client | Request fake | Requisições HTTP |

#### Saída esperada

```
┌─────────────────────────────────────────────────┐
│     Monitoring — Teste de Watchers              │
└─────────────────────────────────────────────────┘

✓ Monitoramento habilitado

Testando: Exception Watcher
  ✓ Evento disparado

Testando: Query Watcher
  ✓ Evento disparado

...

Verificando registros no banco...

  ✓ Exception Watcher: 1 registro(s) encontrado(s)
  ✓ Query Watcher: 1 registro(s) encontrado(s)
  ✓ Cache Watcher: 4 registro(s) encontrado(s)
  ...

─────────────────────────────────────────────────
RESUMO DOS TESTES
─────────────────────────────────────────────────

Total: 9 | Eventos disparados: 9 | Registros no DB: 8

┌─────────────────────────┬───────────────────┬────────────┐
│ Watcher                 │ Status            │ Registros  │
├─────────────────────────┼───────────────────┼────────────┤
│ Exception Watcher       │ ✓ OK              │ 1          │
│ Query Watcher           │ ✓ OK              │ 1          │
│ Cache Watcher           │ ✓ OK              │ 4          │
│ Log Watcher             │ ✓ OK              │ 1          │
│ ...                     │ ...               │ ...        │
└─────────────────────────┴───────────────────┴────────────┘
```

#### Possíveis problemas

**"Monitoramento está DESABILITADO"**
```bash
# Verifique a configuração
cat .env | grep MONITORING_ENABLED

# Ou habilite temporariamente
php artisan tinker --execute="config(['monitoring.enabled' => true])"
```

**Watcher não registra no banco**
- Verifique se o watcher está habilitado em `config/monitoring.php`
- Confirme se o driver é `database` (não `single`)
- Execute com `--wait=5` para dar mais tempo ao buffer

**"0 registros encontrados"**
- Driver `single` grava em arquivo, não no banco — isso é normal
- Verifique `storage/logs/monitoring.log` para logs em arquivo

---

## Canal de Log `monitoring`

O pacote registra automaticamente um canal de log chamado `monitoring` no Laravel. Você pode usá-lo diretamente com a facade `Log`:

```php
use Illuminate\Support\Facades\Log;

Log::channel('monitoring')->info('Mensagem de log.');
```

Os logs são gravados em `storage/logs/monitoring.log`.

---

## Facade `Logs`

O pacote registra o alias `Logs` para a facade `MonitoringFacade`:

```php
use Logs; // alias para MonitoringFacade

Logs::disable();
Logs::isEnabled();
```

---

## Changelog

Veja o [CHANGELOG](CHANGELOG.md). A primeira versão oficial é a **1.0.0**; as
publicadas antes (até 5.0.1) eram de teste — o CHANGELOG explica como migrar.

## Testes

Suíte PHPUnit (Orchestra Testbench), Larastan nível 8 e Pint:

```bash
composer test            # vendor/bin/phpunit
composer analyse         # Larastan
composer format:check    # Pint (--test)
```

Dentro do monorepo, rode da pasta do package com o vendor da raiz
(`../../../vendor/bin/phpunit`) — o `tests/bootstrap.php` carrega o código deste
checkout (e do `risetools` irmão) por cima das cópias do `vendor` da raiz.

- A maior parte usa SQLite em memória.
- PostgreSQL, MySQL e Redis reais: os testes criam e apagam um banco próprio
  (`monitoring_test_<pid>`); o Redis usa o **db 15** (é esvaziado). Credenciais em
  `tests/.env.testing` (copie de `tests/.env.testing.example`). Sem o serviço, o
  teste é pulado.
- O CI (`.github/workflows/main.yml`) roda a suíte com PostgreSQL 16 e Redis, os
  testes de MySQL 8.4, Larastan e Pint.

## Contribuindo

Veja o [CONTRIBUTING](CONTRIBUTING.md) para detalhes sobre como contribuir com o projeto.

## Licença

Este pacote é open-source, licenciado sob a [MIT license](LICENSE.md).

---

Desenvolvido com ❤️ por [RiseTechApps](https://github.com/risetechapps) — [apps@risetech.com.br](mailto:apps@risetech.com.br)
