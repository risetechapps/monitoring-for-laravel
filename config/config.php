<?php

/*
|--------------------------------------------------------------------------
| Monitoring for Laravel — Configuração
|--------------------------------------------------------------------------
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Habilitar / Desabilitar o monitoramento
    |--------------------------------------------------------------------------
    */
    'enabled' => env('MONITORING_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Driver de armazenamento: 'database' | 'single'
    |--------------------------------------------------------------------------
    | database: tabela `monitoring` (PostgreSQL, MySQL/MariaDB, SQLite) — o único
    |           com leitura (API, busca, métricas, relatórios, retenção, export).
    | single:   arquivo storage/logs/monitoring.log, SÓ ESCRITA — a API responde vazio.
    */
    'driver' => env('MONITORING_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Tamanho máximo do buffer antes de persistir
    |--------------------------------------------------------------------------
    */
    'buffer_size' => (int) env('MONITORING_BUFFER_SIZE', 20),

    // Requisição HTTP: o buffer só vai para o banco no fim (terminating(), depois
    // da resposta). Estes são só tetos de memória — o primeiro que for atingido
    // grava na hora. buffer_size passa a valer só para console/worker.
    'http_max_buffer' => (int) env('MONITORING_HTTP_MAX_BUFFER', 1000),
    'http_max_buffer_mb' => (int) env('MONITORING_HTTP_MAX_BUFFER_MB', 8),

    /*
    |--------------------------------------------------------------------------
    | Rascunho em disco (não perder log)
    |--------------------------------------------------------------------------
    |
    | Cada entrada é anexada, no ato, a um arquivo .jsonl do processo. Se o
    | processo morrer antes do flush (SIGKILL, OOM, timeout do PHP-FPM, deploy)
    | ou o banco estiver fora, o arquivo fica e o `monitoring:spool-recover`
    | (agendado a cada minuto) grava no banco depois.
    |
    | Em Docker, `path` precisa ser um VOLUME montado em todos os containers do
    | serviço (app, worker, orchestrator e scheduler — quem roda o recover).
    */
    'spool' => [
        'enabled'      => env('MONITORING_SPOOL_ENABLED', true),
        // null = storage/monitoring/spool
        'path'         => env('MONITORING_SPOOL_PATH'),
        'auto_recover' => env('MONITORING_SPOOL_AUTO_RECOVER', true),
        // Teto por arquivo de processo: atingido, segue só na memória.
        'max_file_mb'  => (int) env('MONITORING_SPOOL_MAX_FILE_MB', 50),
    ],

    // Teto por campo do content (payload do request, context/properties/input
    // do Loggly, payload de job e evento...). Acima: string truncada, array
    // cortado nos filhos ou trocado por {"_purged": "Too large (NKB)"}.
    // response tem o seu (size_limit do RequestWatcher); trace não é cortado.
    // 0 = só o teto de 100KB da entrada inteira.
    'max_field_kb' => (int) env('MONITORING_MAX_FIELD_KB', 16),

    // user e device só na primeira entrada de cada batch (request/job) — as
    // demais gravam null e a API preenche pelo batch_id. false = toda linha
    // leva os dois (comportamento antigo; era a maior parte do tamanho da tabela).
    'dedupe_batch_context' => (bool) env('MONITORING_DEDUPE_BATCH_CONTEXT', true),

    // Exceção repetida (mesma classe, local e trace — a mensagem não conta):
    // dentro da janela só a primeira ocorrência grava trace e line_preview; as
    // demais gravam `occurrence_of` e a API recupera o trace de lá. Vale para o
    // ExceptionWatcher e para logglyError()->exception($e). 0 = desliga.
    // A marca da primeira ocorrência fica no cache (cache_store, acima).
    'exceptions' => [
        'dedupe_window_minutes' => (int) env('MONITORING_EXCEPTION_DEDUPE_MINUTES', 1440),
    ],

    // Linhas por INSERT ao gravar o buffer.
    'insert_chunk_size' => (int) env('MONITORING_INSERT_CHUNK', 200),

    // Em processos de console (listener, daemon, worker) não há fim de request:
    // o buffer é gravado também a cada N segundos. 0 = só por tamanho.
    'flush_interval_seconds' => (int) env('MONITORING_FLUSH_INTERVAL', 10),

    // Batch gerado automaticamente (sem request/job que o encerre) é renovado
    // após N segundos — senão um processo longo grava tudo num batch só.
    'batch_max_age_seconds' => (int) env('MONITORING_BATCH_MAX_AGE', 300),

    // Store de cache das métricas de performance. null = padrão. É resolvido
    // sempre SEM o prefixo de contexto da aplicação (métrica é do serviço, não do usuário).
    'cache_store' => env('MONITORING_CACHE_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Ocultação de dados sensíveis
    |--------------------------------------------------------------------------
    |
    | Toda entrada passa pelo Support\Redactor antes de ser gravada: o valor de
    | qualquer chave (em qualquer nível) que case com um destes padrões vira
    | '********', e parâmetros de query sensíveis em URLs também.
    | Padrões fnmatch, sem diferenciar maiúsculas.
    |
    | keys: null = Redactor::DEFAULT_KEYS (*password*, *token*, *secret*,
    |       *signature*, authorization, cookie, api_key, recovery_code, ...).
    |       Definir aqui SUBSTITUI a lista padrão.
    | extra_keys: somados à lista (padrão ou a de keys).
    */
    'redact' => [
        'keys' => null,
        'extra_keys' => [],
    ],

    // Headers do request gravados com a entrada; os demais são descartados.
    // Acrescente os headers próprios da aplicação (ex.: de contexto/roteamento).
    // Limites das rotas da API ("max,minutos"), por usuário — ou IP sem login.
    // rate_limit vale para todas; export e search somam um limite próprio por
    // serem as consultas mais caras. null desliga. Monitoring::routes() aceita
    // as mesmas chaves para sobrescrever.
    'routes' => [
        'rate_limit'        => env('MONITORING_RATE_LIMIT', '120,1'),
        'rate_limit_export' => env('MONITORING_RATE_LIMIT_EXPORT', '10,1'),
        'rate_limit_search' => env('MONITORING_RATE_LIMIT_SEARCH', '30,1'),
    ],

    // Total da listagem (GET /monitoring). count(*) exato numa tabela de
    // dezenas de milhões de linhas leva dezenas de segundos. Sem filtro, o
    // total vem das estatísticas do banco; com filtro, conta até este teto e
    // responde `totalIsExact: false` além dele. 0 = count exato sempre.
    'pagination' => [
        'count_limit' => (int) env('MONITORING_COUNT_LIMIT', 10000),
    ],

    'kept_headers' => ['content-type', 'accept', 'user-agent', 'host', 'origin'],

    // Padrões dos watchers de alto volume quando `watchers` (abaixo) não tem a
    // chave — config publicado antigo. Lidos AQUI, não no código: env() fora do
    // config devolve null com `config:cache`, e o MONITORING_WATCH_* sumia.
    'watcher_defaults' => [
        'events'        => env('MONITORING_WATCH_EVENTS', false),
        'gates'         => env('MONITORING_WATCH_GATES', false),
        'queries'       => env('MONITORING_WATCH_QUERIES', false),
        'slow_query_ms' => (int) env('MONITORING_SLOW_QUERY_MS', 500),
        'cache'         => env('MONITORING_WATCH_CACHE', false),
        'cache_hits'    => env('MONITORING_WATCH_CACHE_HITS', false),
        'cache_misses'  => env('MONITORING_WATCH_CACHE_MISSES', false),
    ],

    // Geolocalização do IP em cada entrada. É uma chamada HTTP externa
    // (risetools Device), feita no caminho do request: desligada por padrão.
    'device' => [
        'geo_ip' => (bool) env('MONITORING_GEO_IP', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Workers de fila (queue:work, horizon, schedule:work)
    |--------------------------------------------------------------------------
    |
    | Em worker só rodam os watchers abaixo (+ Loggly), com batch e flush por
    | job. O JobWatcher grava só falhas (job_options sobrescreve).
    | enabled=false volta ao comportamento antigo: nada é gravado em worker —
    | inclusive logglyError() dentro de job.
    */
    'workers' => [
        'enabled' => env('MONITORING_WORKERS_ENABLED', true),
        'watchers' => [
            \RiseTechApps\Monitoring\Watchers\ExceptionWatcher::class,
            \RiseTechApps\Monitoring\Watchers\JobWatcher::class,
            // Ciclo de vida do worker (subiu / parou e por quê)
            \RiseTechApps\Monitoring\Watchers\QueueWatcher::class,
        ],
        'job_options' => [
            // 'record_processed' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Parâmetros ocultos no corpo da resposta
    |--------------------------------------------------------------------------
    |
    | Chaves redigidas ('********') do corpo da resposta HTTP antes de gravar no
    | monitoring — evita persistir segredos (ex.: token de login). Suporta
    | dot-notation para chaves aninhadas. Também aceita registro em runtime via
    | Monitoring::$hiddenResponseParameters. Vazio = nada redigido.
    |
    | Ex.: ['data.access_token', 'data.token', 'token']
    */
    'hidden_response_parameters' => [],

    /*
    |--------------------------------------------------------------------------
    | Watchers ativos
    |--------------------------------------------------------------------------
    */
    'watchers' => [
        \RiseTechApps\Monitoring\Watchers\RequestWatcher::class => [
            'enabled' => true,
            'options' => [
                'ignore_http_methods' => ['options'],
                'ignore_status_codes' => [],
                // Padrões glob, não substring. `up` casa só com /up (o health
                // check do Laravel); use `up*` se quiser prefixo.
                'ignore_paths'        => ['telescope*', 'telescope-api*', 'up'],
                'size_limit'          => (int) env('MONITORING_RESPONSE_SIZE_LIMIT_KB', 32),
                // Corpo da resposta: errors (só status >= 400) | always | never
                'record_response'     => env('MONITORING_RECORD_RESPONSE', 'errors'),
                // Fração (0–1) dos requests de SUCESSO gravados. Erro (>= 400),
                // lento e request com log/exceção no batch são gravados sempre.
                // Métricas de performance (/health) contam todos. 1 = todos.
                'sample_rate'                  => (float) env('MONITORING_REQUEST_SAMPLE_RATE', 1.0),
                'always_record_slower_than_ms' => (int) env('MONITORING_REQUEST_ALWAYS_SLOW_MS', 1000),
            ],
        ],
        // Escuta '*' — toda emissão de evento passa por reflection do payload e
        // resolução de listeners. Alto volume e alto custo por evento: opt-in.
        \RiseTechApps\Monitoring\Watchers\EventWatcher::class => [
            'enabled' => env('MONITORING_WATCH_EVENTS', false),
            'options' => [
                'ignore' => [],
                // Eventos do framework (Illuminate\*, eloquent.*, Sanctum, ...).
                'ignore_framework' => true,
                // Evento sem listener da aplicação não muda nada: não grava.
                'ignore_without_listeners' => true,
                // Teto por request/job; ao atingir, grava um aviso
                // (monitoring.events_limit_reached) e descarta o resto. 0 = sem teto.
                'max_per_batch' => (int) env('MONITORING_EVENTS_MAX_PER_BATCH', 100),
                // Payload maior vira só o tamanho. 0 = sem teto (ainda vale o de 100KB da entrada).
                'max_payload_kb' => (int) env('MONITORING_EVENTS_MAX_PAYLOAD_KB', 8),
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\ExceptionWatcher::class => [
            'enabled' => true,
            'options' => [
                // Ignorar exceções específicas (classes completas)
                'ignore_exceptions' => [
                    // \Illuminate\Validation\ValidationException::class,
                    // \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
                ],
                // Ignorar exceções cujas mensagens contenham estes textos
                'ignore_messages_containing' => [
                    // 'password',
                    // 'sensitive_data',
                ],
                // Ignorar exceções de arquivos que contenham estes caminhos
                'ignore_files_containing' => [
                    // '/vendor/',
                ],
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\CommandWatcher::class => [
            'enabled' => true,
            'options' => [
                // Comandos sempre ignorados (além dos defaults internos)
                'ignore' => [
                    // 'my:custom-command',
                ],
            ],
        ],
        // Uma linha por checagem de permissão. Uma listagem com policy por item
        // gera uma entrada por item, e cada uma resolve um backtrace: opt-in.
        \RiseTechApps\Monitoring\Watchers\GateWatcher::class => [
            'enabled' => env('MONITORING_WATCH_GATES', false),
            'options' => [
                'ignore_abilities' => [],
                // counters: toda checagem vira contador por hora no cache
                // (GET /monitoring/counters/gate) e só a NEGADA vira linha
                // (record_denied). entries: uma linha por checagem (antigo).
                'mode'          => env('MONITORING_GATES_MODE', 'counters'),
                'record_denied' => true,
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\JobWatcher::class => [
            'enabled' => true,
            'options' => [
                // Namespaces de jobs que devem ser ignorados
                'ignore_namespaces' => [
                    // 'App\Jobs\Internal\',
                ],
                // Jobs específicos que devem ser ignorados (classe completa)
                'ignore_jobs' => [
                    // \App\Jobs\HeavyLoggingJob::class,
                ],
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\QueueWatcher::class        => ['enabled' => true],
        \RiseTechApps\Monitoring\Watchers\ScheduleWatcher::class => [
            'enabled' => true,
            'options' => [
                // Tarefas agendadas específicas que devem ser ignoradas
                'ignore_commands' => [
                    // 'my:scheduled-command',
                ],
                // Ignorar closures (geralmente usadas para testes)
                'ignore_closures' => false,
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\NotificationWatcher::class => [
            'enabled' => true,
            'options' => [
                // Classes de notificação que devem ser ignoradas
                'ignore_notifications' => [
                    // \App\Notifications\TestNotification::class,
                ],
                // Canais que devem ser ignorados
                'ignore_channels' => [
                    // 'broadcast',
                ],
                // Ignorar notificações anônimas (AnonymousNotifiable)
                'ignore_anonymous' => false,
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\MailWatcher::class => [
            'enabled' => true,
            'options' => [
                // Classes Mailable que devem ser ignoradas
                'ignore_mailables' => [
                    // \App\Mail\TestMail::class,
                ],
                // Ignorar e-mails cujo assunto contenha estes textos
                'ignore_subjects_containing' => [
                    // '[Test]',
                    // '[Local]',
                ],
                // Ignorar e-mails de remetentes específicos
                'ignore_from_addresses' => [
                    // 'noreply@example.com',
                ],
                // Ignorar e-mails para destinatários específicos
                'ignore_to_addresses' => [
                    // 'test@example.com',
                ],
                // Gravar o corpo do e-mail. Desligado: e-mail de redefinição /
                // primeiro acesso leva link com token e código em texto livre.
                'record_html' => (bool) env('MONITORING_MAIL_RECORD_HTML', false),
            ],
        ],
        \RiseTechApps\Monitoring\Watchers\ClientRequestWatcher::class => [
            'enabled' => true,
            'options' => [
                'ignore_hosts' => [],
                'size_limit'   => 64,
            ],
        ],
        // Uma entrada por query lenta. Em app com tráfego o volume é enorme e o
        // threshold baixo captura queries que não são problema: opt-in.
        \RiseTechApps\Monitoring\Watchers\QueryWatcher::class => [
            'enabled' => env('MONITORING_WATCH_QUERIES', false),
            'options' => [
                // Threshold em ms para considerar query lenta
                'slow_query_threshold_ms' => (int) env('MONITORING_SLOW_QUERY_MS', 500),
                // Padrões de SQL que devem ser ignorados
                'ignore_patterns' => ['information_schema', 'migrations', 'telescope'],
                // Logar bindings das queries
                'log_bindings' => true,
                // Tamanho máximo do SQL antes de truncar
                'max_sql_length' => 5000,
            ],
        ],
        // Uma entrada POR OPERAÇÃO de cache. Uma request com Redis faz centenas
        // delas — é o watcher de maior volume do pacote: opt-in.
        \RiseTechApps\Monitoring\Watchers\CacheWatcher::class => [
            'enabled' => env('MONITORING_WATCH_CACHE', false),
            'options' => [
                // counters: cada operação soma num contador por hora no cache
                // (GET /monitoring/counters/cache), por operação e por chave
                // normalizada (pedido:123 → pedido:*) — nenhuma linha no banco.
                // entries: uma linha por operação (antigo; volume enorme).
                'mode' => env('MONITORING_CACHE_MODE', 'counters'),
                // Hits e misses são os de maior volume e menor valor individual —
                // em mode=entries, deixe desligados.
                'track_hits' => env('MONITORING_WATCH_CACHE_HITS', false),
                'track_misses' => env('MONITORING_WATCH_CACHE_MISSES', false),
                // Chaves de cache que devem ser ignoradas.
                // 'monitoring' evita que o próprio pacote gere entradas de cache
                // ao gravar suas métricas de performance.
                'ignore_keys' => ['config', 'routes', 'telescope', 'monitoring'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Drivers de armazenamento
    |--------------------------------------------------------------------------
    */
    'drivers' => [
        'database' => [
            'connection' => env('DB_CONNECTION', 'pgsql'),
        ],
        'single' => [
            'path' => storage_path('logs/monitoring.log'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Política de Retenção
    |--------------------------------------------------------------------------
    |
    | auto_schedule: Ativa o agendamento automático no Scheduler do Laravel.
    | days:          Logs mais antigos que este número de dias serão exportados
    |                e removidos do banco.
    | format:        Formato do arquivo de backup — 'json' ou 'csv'.
    | disk:          Disco do Storage configurado no filesystems.php.
    | time:          Horário de execução diária (formato HH:MM).
    | chunk_size:    Registros processados por lote (evita estouro de memória).
    |
    */
    'retention' => [
        // Ligado por padrão: sem isso a tabela `monitoring` cresce indefinidamente.
        // Requer um container rodando `schedule:work` (ou cron chamando schedule:run).
        'auto_schedule' => env('MONITORING_RETENTION_AUTO_SCHEDULE', true),
        'days'          => (int) env('MONITORING_RETENTION_DAYS', 30),
        'format'        => env('MONITORING_RETENTION_FORMAT', 'json'),
        'disk'          => env('MONITORING_RETENTION_DISK', 'local'),
        'time'          => env('MONITORING_RETENTION_TIME', '02:00'),
        'chunk_size'    => (int) env('MONITORING_RETENTION_CHUNK', 500),

        // Exportar antes de apagar. Em container, use um disco persistente
        // (ex.: s3) — o 'local' some no redeploy. false = só apaga.
        'export'        => env('MONITORING_RETENTION_EXPORT', true),

        // Tipos de alto volume apagados SEM exportar, mesmo com export=true:
        // ninguém consulta o backup deles, e exportar milhões de linhas lote a
        // lote fazia a retenção não terminar. Lê só o id, apaga em lotes.
        'no_export_types'   => ['event', 'cache', 'gate', 'query', 'metric'],
        'delete_chunk_size' => (int) env('MONITORING_RETENTION_DELETE_CHUNK', 5000),

        // Política de retenção granular por tipo.
        // Precisa ter uma chave para cada tipo em RetentionService::TYPE_MAPPING —
        // tipo sem política aqui cai no padrão global 'days'; tipo ausente do
        // TYPE_MAPPING nunca é podado.
        'granular' => [
            'exceptions'      => (int) env('MONITORING_RETENTION_EXCEPTIONS', 90),
            'requests'        => (int) env('MONITORING_RETENTION_REQUESTS', 30),
            'jobs'            => (int) env('MONITORING_RETENTION_JOBS', 60),
            'queries'         => (int) env('MONITORING_RETENTION_QUERIES', 7),
            'cache'           => (int) env('MONITORING_RETENTION_CACHE', 7),
            'metrics'         => (int) env('MONITORING_RETENTION_METRICS', 30),
            'events'          => (int) env('MONITORING_RETENTION_EVENTS', 7),
            'logs'            => (int) env('MONITORING_RETENTION_LOGS', 30),
            'models'          => (int) env('MONITORING_RETENTION_MODELS', 90),
            'mails'           => (int) env('MONITORING_RETENTION_MAILS', 30),
            'notifications'   => (int) env('MONITORING_RETENTION_NOTIFICATIONS', 30),
            'gates'           => (int) env('MONITORING_RETENTION_GATES', 7),
            'commands'        => (int) env('MONITORING_RETENTION_COMMANDS', 30),
            'schedules'       => (int) env('MONITORING_RETENTION_SCHEDULES', 30),
            'client_requests' => (int) env('MONITORING_RETENTION_CLIENT_REQUESTS', 30),
            'queues'          => (int) env('MONITORING_RETENTION_QUEUES', 30),
        ],
        // Manter exceções não resolvidas além do prazo
        'keep_unresolved' => env('MONITORING_KEEP_UNRESOLVED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Partições por dia (PostgreSQL)
    |--------------------------------------------------------------------------
    |
    | Depois de `php artisan monitoring:partition` (conversão manual, uma vez),
    | a manutenção diária cria as partições dos próximos dias, apaga as que a
    | retenção esvaziou (DROP: o espaço volta ao disco na hora) e roda VACUUM
    | FULL nas antigas com muita linha morta (lock só daquela partição, que não
    | recebe mais escrita). Sem tabela particionada, não faz nada.
    |
    */
    'partitioning' => [
        'auto_maintain'          => env('MONITORING_PARTITION_AUTO_MAINTAIN', true),
        'time'                   => env('MONITORING_PARTITION_TIME', '03:00'),
        'days_ahead'             => 7,
        'vacuum_full'            => env('MONITORING_PARTITION_VACUUM_FULL', true),
        'vacuum_min_dead_tuples' => 10000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sistema de Alertas
    |--------------------------------------------------------------------------
    |
    | Configure notificações para eventos críticos.
    |
    */
    'alerts' => [
        'enabled' => env('MONITORING_ALERTS_ENABLED', false),

        // Webhooks
        'slack_webhook'   => env('MONITORING_SLACK_WEBHOOK'),
        'discord_webhook' => env('MONITORING_DISCORD_WEBHOOK'),

        // Telegram: bot (@BotFather) + chat/grupo que recebe os avisos
        'telegram' => [
            'bot_token' => env('MONITORING_TELEGRAM_BOT_TOKEN'),
            'chat_id'   => env('MONITORING_TELEGRAM_CHAT_ID'),
            // Grupo em modo fórum: id do tópico (vazio = tópico geral)
            'thread_id' => env('MONITORING_TELEGRAM_THREAD_ID'),
        ],

        // Webhook genérico: POST para qualquer URL (n8n, ntfy, sistema próprio).
        //   format json (padrão): {"subject","text","app","environment","host","sent_at"}
        //   format text: corpo em texto puro + header Title (ntfy direto no tópico)
        // Com secret, envia X-Monitoring-Signature: sha256=<HMAC-SHA256 do corpo>.
        'webhook' => [
            'url'    => env('MONITORING_WEBHOOK_URL'),
            'format' => env('MONITORING_WEBHOOK_FORMAT', 'json'),
            'secret' => env('MONITORING_WEBHOOK_SECRET'),
            // Authorization: Bearer <token> (ex.: token de acesso do ntfy)
            'token'  => env('MONITORING_WEBHOOK_TOKEN'),
        ],

        // Fuso do "Horário" nas mensagens (ex.: America/Sao_Paulo). Vazio = o
        // da aplicação (app.timezone, normalmente UTC).
        'timezone' => env('MONITORING_ALERTS_TIMEZONE'),

        // Nome do servidor, na 1ª linha de toda mensagem (ex.: "Servidor de App's").
        // Com mais de um servidor mandando para o mesmo chat, é o que diz de onde
        // veio o alerta. Vazio = sem a linha.
        'server_name' => env('MONITORING_SERVER_NAME'),

        // Email
        'email' => [
            'enabled'  => env('MONITORING_ALERTS_EMAIL_ENABLED', false),
            'to'       => explode(',', (string) env('MONITORING_ALERTS_EMAIL_TO', '')),
            'from'     => env('MONITORING_ALERTS_EMAIL_FROM', config('mail.from.address')),
        ],

        // Thresholds (0 desliga o alerta)
        'thresholds' => [
            // Pico: exceções por minuto (todas, inclusive repetidas)
            'exceptions_per_minute' => (int) env('MONITORING_ALERT_EXCEPTIONS_PER_MINUTE', 10),
            // Pico: jobs falhos por hora
            'failed_jobs_per_hour'  => (int) env('MONITORING_ALERT_FAILED_JOBS_PER_HOUR', 5),
            // Requisição lenta (ms), por método + rota
            'slow_request_ms'       => (int) env('MONITORING_ALERT_SLOW_REQUEST_MS', 5000),
            // Query lenta (ms), por SQL — só vê as que o QueryWatcher grava
            'slow_query_ms'         => (int) env('MONITORING_ALERT_SLOW_QUERY_MS', 1000),
            // Pico: queries lentas por minuto
            'slow_queries_per_minute' => (int) env('MONITORING_ALERT_SLOW_QUERIES_PER_MIN', 10),
            // % de respostas 5xx no minuto, a partir de N requests no minuto
            'error_rate_percent'    => (float) env('MONITORING_ALERT_ERROR_RATE', 5.0),
            'error_rate_min_requests' => (int) env('MONITORING_ALERT_ERROR_RATE_MIN_REQUESTS', 20),
            // Volume: linhas gravadas por tipo na hora (0 = desligado) e por tipo
            'entries_per_hour'      => (int) env('MONITORING_ALERT_ENTRIES_PER_HOUR', 0),
            'entries_per_hour_by_type' => [
                // 'event' => 20000,
            ],
        ],

        // Exceção: avisa a primeira de cada fingerprint e de novo só depois
        // deste prazo (a mesma repetindo vira o alerta de pico, não N avisos).
        'notify_each_exception'      => (bool) env('MONITORING_ALERT_EACH_EXCEPTION', true),
        'exception_cooldown_minutes' => (int) env('MONITORING_ALERT_EXCEPTION_COOLDOWN', 60),

        // Cooldown dos demais, por chave (mesma rota, job, query ou pico)
        'cooldown_minutes' => (int) env('MONITORING_ALERT_COOLDOWN', 5),

        // Entrega: um job por canal; falha (webhook fora, SMTP) tenta de novo.
        // backoff = segundos antes de cada nova tentativa.
        'retry' => [
            'tries'   => (int) env('MONITORING_ALERT_TRIES', 3),
            'backoff' => [10, 60, 300],
        ],

        /*
        |--------------------------------------------------------------------------
        | Handlers Customizados de Alerta
        |--------------------------------------------------------------------------
        |
        | Configure handlers adicionais para envio de alertas. Cada handler deve
        | implementar AlertHandlerInterface e ser registrado via:
        | AlertService::registerHandler('nome', new HandlerClass());
        |
        | Exemplo:
        | 'telegram' => [
        |     'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        |     'chat_id'   => env('TELEGRAM_CHAT_ID'),
        | ],
        */
        'custom_handlers' => [
            // 'telegram' => [
            //     'bot_token' => env('TELEGRAM_BOT_TOKEN'),
            //     'chat_id'   => env('TELEGRAM_CHAT_ID'),
            // ],
            // 'pagerduty' => [
            //     'routing_key' => env('PAGERDUTY_KEY'),
            //     'webhook'     => env('PAGERDUTY_WEBHOOK'),
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance Monitoring
    |--------------------------------------------------------------------------
    |
    | Configurações para tracking avançado de performance.
    |
    */
    'performance' => [
        // Track memory peak por requisição
        'track_memory_peaks' => env('MONITORING_TRACK_MEMORY', true),
        // Track número de conexões DB
        'track_db_connections' => env('MONITORING_TRACK_DB_CONNECTIONS', true),
        // Track cache hit/miss rate
        'track_cache_hits' => env('MONITORING_TRACK_CACHE_HITS', true),

        // Apdex thresholds (satisfação do usuário)
        'apdex' => [
            // ms - satisfatório
            'threshold' => (int) env('MONITORING_APDEX_THRESHOLD', 500),
            // ms - tolerável
            'tolerable' => (int) env('MONITORING_APDEX_TOLERABLE', 2000),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Relatórios Automáticos
    |--------------------------------------------------------------------------
    |
    | Configure relatórios periódicos (diário, semanal, mensal) que serão
    | gerados e enviados automaticamente via email, Slack ou Discord.
    |
    */
    'reports' => [
        'auto_schedule' => env('MONITORING_REPORTS_AUTO_SCHEDULE', false),
        'time' => env('MONITORING_REPORTS_TIME', '08:00'),
        'timezone' => env('MONITORING_REPORTS_TIMEZONE', 'America/Sao_Paulo'),

        // Configurações por período
        'daily' => [
            'enabled' => env('MONITORING_REPORT_DAILY_ENABLED', true),
            'send_at' => '08:00', // Horário do relatório diário
        ],
        'weekly' => [
            'enabled' => env('MONITORING_REPORT_WEEKLY_ENABLED', true),
            'send_at' => '08:00', // Segunda-feira
            'day' => 'monday',
        ],
        'monthly' => [
            'enabled' => env('MONITORING_REPORT_MONTHLY_ENABLED', true),
            'send_at' => '08:00', // Dia 1 do mês
        ],

        // Canais de envio
        'channels' => [
            'email' => [
                'enabled' => env('MONITORING_REPORT_EMAIL_ENABLED', true),
                'to' => explode(',', (string) env('MONITORING_REPORT_EMAIL_TO', '')),
                'from' => env('MONITORING_REPORT_EMAIL_FROM', config('mail.from.address')),
                'subject_prefix' => env('MONITORING_REPORT_SUBJECT_PREFIX', '[MONITORING]'),
            ],
            'slack' => [
                'enabled' => env('MONITORING_REPORT_SLACK_ENABLED', false),
            ],
            'discord' => [
                'enabled' => env('MONITORING_REPORT_DISCORD_ENABLED', false),
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | Handlers Customizados de Relatório
        |--------------------------------------------------------------------------
        |
        | Configure handlers adicionais para envio de relatórios. Cada handler
        | deve implementar ReportHandlerInterface e ser registrado via:
        | ReportService::registerHandler('nome', new HandlerClass());
        |
        | Quando handlers customizados estão registrados, você tem 100% de controle
        | sobre como o relatório é enviado. Use o evento ReportGenerated ou
        | desabilite notificações padrão com ReportService::disableDefaultNotifications()
        |
        | Exemplo:
        | 'custom_handlers' => [
        |     'telegram' => [
        |         'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        |         'chat_id'   => env('TELEGRAM_CHAT_ID'),
        |     ],
        |     'custom_email' => [
        |         'provider' => 'sendgrid',
        |         'api_key'  => env('SENDGRID_KEY'),
        |     ],
        | ],
        */
        'custom_handlers' => [
            // 'telegram' => [
            //     'bot_token' => env('TELEGRAM_BOT_TOKEN'),
            //     'chat_id'   => env('TELEGRAM_CHAT_ID'),
            // ],
        ],
    ],

];
