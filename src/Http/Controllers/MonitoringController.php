<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Events\MonitoringEventResolved;
use RiseTechApps\Monitoring\Events\MonitoringEventUnresolved;
use RiseTechApps\Monitoring\Events\MonitoringExceptionTypeResolved;
use RiseTechApps\Monitoring\Events\MonitoringExported;
use RiseTechApps\Monitoring\Http\Request\CompareMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\CountersMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\ExportMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\IndexMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\MetricsMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\ResolveExceptionTypeRequest;
use RiseTechApps\Monitoring\Http\Request\SearchMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\TagsMonitoringRequest;
use RiseTechApps\Monitoring\Http\Request\TimelineMonitoringRequest;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;
use RiseTechApps\Monitoring\Services\ExportService;
use RiseTechApps\Monitoring\Services\MonitoringQueryService;
use RiseTechApps\Monitoring\Services\PerformanceMonitoringService;
use RiseTechApps\Monitoring\Support\Counters;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MonitoringController extends Controller
{
    public function __construct(
        protected MonitoringRepositoryInterface $monitoringRepository,
        protected ExportService $exportService,
        protected MonitoringQueryService $queryService
    ) {}

    /**
     * Lista os eventos de monitoramento, paginados.
     *
     * Query params:
     * - type: filtra por tipo (exception, request, job, etc.)
     * - from: data inicial (Y-m-d)
     * - to: data final (Y-m-d)
     * - unresolved: apenas exceções não resolvidas (true/false)
     * - search: busca na mensagem/conteúdo (sem `from`, nos últimos 30 dias)
     * - tags[chave]=valor: eventos com essas tags (ex.: as do registerTagResolver())
     * - sort / sort_column: created_at ou type
     * - order / sort_direction: asc ou desc
     * - page, per_page / pagesize: paginação (teto de 200 por página)
     *
     * Resposta no formato da tabela do painel (data, recordsTotal, current_page...).
     * Antes devolvia só os itens da página, sem total — a tabela não tinha como
     * paginar — e o `search` era ignorado quando vinha com outro filtro.
     */
    public function index(IndexMonitoringRequest $request): JsonResponse
    {
        try {
            $events = $this->monitoringRepository->paginateEvents([
                'type'       => $request->input('type'),
                'from'       => $request->input('from'),
                'to'         => $request->input('to'),
                'unresolved' => $request->boolean('unresolved'),
                'search'     => $request->input('search'),
                'tags'       => (array) $request->query('tags', []),
                'sort'       => $request->input('sort_column', $request->input('sort', 'created_at')),
                'order'      => $request->input('sort_direction', $request->input('order', 'desc')),
                'page'       => $request->input('page', 1),
                'per_page'   => $request->input('pagesize', $request->input('per_page', 50)),
            ]);

            return response()->jsonSuccess($events);
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'index'])
                ->log('Unable to load data at this time');

            return response()->jsonGone('Unable to load data at this time');
        }
    }

    /**
     * Exibe um evento pelo ID e seus relacionados por batch.
     */
    public function show(Request $request): JsonResponse
    {
        try {
            if (!$this->isEventId($request->route('id'))) {
                return response()->json(['message' => 'Evento não encontrado.'], 404);
            }

            $event = $this->monitoringRepository->getEventById($request->route('id'));

            // O repositório devolve Collection (vazia quando não acha) — o
            // antigo `!$event` nunca era verdadeiro e respondia 200 com [].
            if ($event->isEmpty()) {
                return response()->json(['message' => 'Evento não encontrado.'], 404);
            }

            return response()->jsonSuccess($event->all());
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'show'])
                ->log('Unable to load data at this time');

            return response()->jsonGone('Unable to load data at this time');
        }
    }

    /**
     * Filtra eventos por tipo.
     */
    public function types(Request $request): JsonResponse
    {
        try {
            $event = $this->monitoringRepository->getEventsByTypes($request->type);

            if ($event->isEmpty()) {
                return response()->jsonGone('Unable to load data at this time');
            }

            return response()->jsonSuccess($event->all());
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'type'])
                ->log('Unable to load data at this time');

            return response()->jsonGone('Unable to load data at this time');
        }
    }

    /**
     * Busca por tags JSON com rastreabilidade por batch_id.
     *
     * Body JSON esperado:
     * {
     *   "tags": { "user_id": "uuid-do-usuario" }
     * }
     *
     * Com expand_batch=true, inclui automaticamente todos os logs
     * que compartilham o mesmo batch_id dos logs encontrados.
     */
    public function tags(TagsMonitoringRequest $request): JsonResponse
    {
        try {
            $events = $this->monitoringRepository->getEventsByTags($request->validated('tags'));

            if ($events->isEmpty()) {
                return response()->jsonGone('Unable to load data at this time');
            }

            return response()->jsonSuccess($events->all());
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'tags'])
                ->log('Unable to load data at this time');

            return response()->jsonGone('Unable to load data at this time');
        }
    }

    /**
     * Busca todos os logs de um usuário específico (via user_id nas tags)
     * e expande automaticamente para todos os logs do mesmo batch.
     *
     * GET /monitoring/user/{userId}
     */
    public function byUser(Request $request): JsonResponse
    {
        try {
            $userId = $request->route('userId');

            if (empty($userId)) {
                return response()->json(['message' => 'O parâmetro userId é obrigatório.'], 422);
            }

            $events = $this->monitoringRepository->getEventsByUserId($userId);

            if ($events->isEmpty()) {
                return response()->jsonGone('Nenhum log encontrado para este usuário.');
            }

            return response()->jsonSuccess($events->all());
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'byUser'])
                ->log('Unable to load data at this time');

            return response()->jsonGone('Unable to load data at this time');
        }
    }

    /**
     * Exporta logs filtrados para CSV ou JSON.
     *
     * POST /monitoring/export
     *
     * Body JSON:
     * {
     *   "format": "csv",              // csv | json (padrão: csv)
     *   "type": "request",            // opcional
     *   "user_id": "uuid-do-user",    // opcional
     *   "batch_id": "uuid-do-batch",  // opcional
     *   "from": "2025-01-01",         // opcional
     *   "to": "2025-01-31",           // opcional
     *   "expand_batch": true          // opcional — expande para o batch completo
     * }
     */
    public function export(ExportMonitoringRequest $request): StreamedResponse|JsonResponse
    {
        try {
            $format = strtolower((string) $request->input('format', 'csv'));

            $filters = array_filter([
                'type'         => $request->input('type'),
                'user_id'      => $request->input('user_id'),
                'batch_id'     => $request->input('batch_id'),
                'from'         => $request->input('from'),
                'to'           => $request->input('to'),
                'tags'         => $request->input('tags'),
                'expand_batch' => $request->boolean('expand_batch'),
            ]);

            // O 404-quando-vazio precisa ser decidido ANTES de começar a
            // transmitir: uma vez enviados os headers, não dá para trocar o status.
            if (!$this->exportService->hasResults($filters)) {
                return response()->json(['message' => 'Nenhum registro encontrado com os filtros informados.'], 404);
            }

            $filename = $this->exportService->filenameFor($format);

            // Resposta streaming: as linhas são lidas por cursor e escritas direto
            // no output, sem montar o arquivo inteiro na memória do processo.
            $user = $request->user();

            return response()->streamDownload(
                function () use ($format, $filters, $user) {
                    $handle = fopen('php://output', 'wb');

                    if ($handle === false) {
                        return;
                    }

                    $rows = $this->exportService->streamTo($format, $filters, $handle);
                    fclose($handle);

                    // Ao fim da transmissão: só agora a quantidade é conhecida.
                    event(new MonitoringExported($user, $filters, $format, $rows, 'http'));
                },
                $filename,
                ['Content-Type' => $this->exportService->mimeFor($format)]
            );
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'export'])
                ->log('Unable to export monitoring data');

            return response()->jsonGone('Unable to export monitoring data');
        }
    }

    /**
     * Endpoint de Health Check - verifica saúde da aplicação.
     *
     * GET /monitoring/health
     */
    public function health(Request $request, PerformanceMonitoringService $performanceService): JsonResponse
    {
        try {
            $checks = [
                'database' => $this->checkDatabase(),
                'cache' => $this->checkCache(),
                'queue' => $this->checkQueue(),
                'storage' => $this->checkStorage(),
            ];

            // Determina status geral
            $status = 'healthy';
            foreach ($checks as $check => $result) {
                if ($result['status'] === 'error') {
                    $status = 'unhealthy';
                    break;
                }
                if ($result['status'] === 'degraded' && $status === 'healthy') {
                    $status = 'degraded';
                }
            }

            // Adiciona métricas de performance
            $performanceMetrics = $performanceService->getStatistics();

            return response()->json([
                'status' => $status,
                'checks' => $checks,
                'performance' => [
                    'apdex_score' => $performanceMetrics['apdex_score'] ?? 1.0,
                    'throughput_per_minute' => $performanceMetrics['throughput_per_minute'] ?? 0,
                    'error_rate_percent' => $performanceMetrics['error_rate_percent'] ?? 0,
                ],
                'timestamp' => now()->toIso8601String(),
            ]);
        } catch (\Exception) {
            return response()->json([
                'status' => 'unhealthy',
                'error' => 'Unable to determine health status',
                'timestamp' => now()->toIso8601String(),
            ], 503);
        }
    }

    /**
     * Verifica conexão com banco de dados.
     */
    private function checkDatabase(): array
    {
        try {
            \DB::connection()->getPdo();
            return ['status' => 'ok', 'response_time_ms' => 0];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Database unavailable'];
        }
    }

    /**
     * Verifica conexão com cache.
     */
    private function checkCache(): array
    {
        try {
            $key = 'monitoring:health_check:' . uniqid();
            \Cache::put($key, 'test', 10);
            $value = \Cache::get($key);
            \Cache::forget($key);

            if ($value === 'test') {
                return ['status' => 'ok', 'driver' => config('cache.default')];
            }

            return ['status' => 'degraded', 'message' => 'Cache value mismatch'];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Cache unavailable'];
        }
    }

    /**
     * Verifica conexão com fila.
     */
    private function checkQueue(): array
    {
        try {
            $connection = config('queue.default');

            if ($connection === 'sync') {
                return ['status' => 'ok', 'driver' => 'sync'];
            }

            // Tenta obter informações da conexão
            $queue = app('queue');
            $size = method_exists($queue, 'size') ? $queue->size() : 'unknown';

            return [
                'status' => 'ok',
                'driver' => $connection,
                'queue_size' => $size,
            ];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Queue unavailable'];
        }
    }

    /**
     * Verifica acesso ao storage.
     */
    private function checkStorage(): array
    {
        try {
            $file = 'monitoring-health-check-' . uniqid() . '.txt';
            $content = 'health-check-' . now()->timestamp;

            \Storage::disk('local')->put($file, $content);
            $read = \Storage::disk('local')->get($file);
            \Storage::disk('local')->delete($file);

            if ($read === $content) {
                return ['status' => 'ok', 'disk' => 'local'];
            }

            return ['status' => 'degraded', 'message' => 'Storage value mismatch'];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Storage unavailable'];
        }
    }

    /**
     * Compara métricas entre dois períodos.
     *
     * GET /monitoring/compare
     *
     * Query params:
     * - period1: 'last_7_days', 'last_24_hours', etc.
     * - period2: 'previous_7_days', 'previous_24_hours', etc.
     * - type: tipo de evento (opcional)
     */
    public function compare(CompareMonitoringRequest $request): JsonResponse
    {
        try {
            $period1 = $request->input('period1', 'last_7_days');
            $period2 = $request->input('period2', 'previous_7_days');
            $type = $request->input('type');

            $data1 = $this->getPeriodData($period1, $type);
            $data2 = $this->getPeriodData($period2, $type);

            $comparison = [
                'period1' => [
                    'name' => $period1,
                    'data' => $data1,
                ],
                'period2' => [
                    'name' => $period2,
                    'data' => $data2,
                ],
                'changes' => [
                    'total_diff' => $data1['total'] - $data2['total'],
                    'total_percent' => $data2['total'] > 0
                        ? round((($data1['total'] - $data2['total']) / $data2['total']) * 100, 2)
                        : 0,
                ],
            ];

            return response()->jsonSuccess($comparison);
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'compare'])
                ->log('Unable to compare periods');

            return response()->jsonGone('Unable to compare periods');
        }
    }

    /**
     * Busca full-text nos eventos.
     *
     * GET /monitoring/search
     *
     * Query params:
     * - q: termo de busca
     * - type: filtrar por tipo (opcional)
     */
    public function search(SearchMonitoringRequest $request): JsonResponse
    {
        try {
            $query = (string) $request->input('q');
            $type = $request->input('type');
            // Janela de busca em dias; limita o range antes do LIKE rodar.
            $days = (int) $request->input('days', 30);
            $results = $this->monitoringRepository->searchEvents($query, $type, $days);

            return response()->jsonSuccess($results->all());
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'search'])
                ->log('Unable to search events');

            return response()->jsonGone('Unable to search events');
        }
    }

    /**
     * Obtém dados agregados de um período.
     *
     * A contagem é feita no banco. A versão anterior carregava todos os eventos
     * do período na memória para então chamar count() e groupBy() em PHP —
     * 30 dias de eventos materializados para produzir alguns números.
     *
     * Os `previous_*` (padrão do period2) não eram reconhecidos e contavam 0:
     * a comparação padrão era sempre "N contra nada".
     */
    private function getPeriodData(string $period, ?string $type = null): array
    {
        [$fromDaysAgo, $toDaysAgo] = CompareMonitoringRequest::PERIODS[$period];

        return $this->queryService->countByTypeBetween(
            Carbon::now()->subDays($fromDaysAgo),
            $toDaysAgo > 0 ? Carbon::now()->subDays($toDaysAgo) : null,
            $type
        );
    }

    /**
     * Marca um evento como resolvido.
     *
     * POST /monitoring/{id}/resolve
     *
     * `resolved_by` = ID do usuário autenticado (ver resolvedBy()).
     */
    public function resolve(Request $request): JsonResponse
    {
        try {
            $id = $request->route('id');
            $resolvedBy = $this->resolvedBy($request);

            if (!$this->isEventId($id)) {
                return response()->json(['message' => 'Evento não encontrado.'], 404);
            }

            $success = $this->monitoringRepository->resolveEvent($id, $resolvedBy);

            if (!$success) {
                return response()->json(['message' => 'Evento não encontrado ou já resolvido.'], 404);
            }

            event(new MonitoringEventResolved($request->user(), $id));

            return response()->json([
                'message' => 'Evento marcado como resolvido.',
                'id' => $id,
            ]);
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'resolve'])
                ->log('Unable to resolve monitoring event');

            return response()->jsonGone('Unable to resolve monitoring event');
        }
    }

    /**
     * Remove o status de resolvido de um evento.
     *
     * POST /monitoring/{id}/unresolve
     */
    public function unresolve(Request $request): JsonResponse
    {
        try {
            $id = $request->route('id');

            if (!$this->isEventId($id)) {
                return response()->json(['message' => 'Evento não encontrado.'], 404);
            }

            $success = $this->monitoringRepository->unresolveEvent($id);

            if (!$success) {
                return response()->json(['message' => 'Evento não encontrado ou não estava resolvido.'], 404);
            }

            event(new MonitoringEventUnresolved($request->user(), $id));

            return response()->json([
                'message' => 'Status de resolvido removido do evento.',
                'id' => $id,
            ]);
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'unresolve'])
                ->log('Unable to unresolve monitoring event');

            return response()->jsonGone('Unable to unresolve monitoring event');
        }
    }

    /**
     * Marca todos os eventos de uma exceção como resolvidos.
     *
     * POST /monitoring/resolve-exception
     *
     * Body JSON:
     * {
     *   "exception_class": "App\\Exceptions\\MinhaException"
     * }
     *
     * `resolved_by` = ID do usuário autenticado (ver resolvedBy()).
     */
    public function resolveExceptionType(ResolveExceptionTypeRequest $request): JsonResponse
    {
        try {
            $exceptionClass = $request->input('exception_class');
            $resolvedBy = $this->resolvedBy($request);

            $count = $this->monitoringRepository->resolveExceptionType($exceptionClass, $resolvedBy);

            event(new MonitoringExceptionTypeResolved($request->user(), $exceptionClass, $count));

            return response()->json([
                'message' => "{$count} exceções marcadas como resolvidas.",
                'exception_class' => $exceptionClass,
                'count' => $count,
            ]);
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'resolveExceptionType'])
                ->log('Unable to resolve exception type');

            return response()->jsonGone('Unable to resolve exception type');
        }
    }

    /**
     * Lista todas as exceções não resolvidas agrupadas por tipo.
     *
     * GET /monitoring/unresolved-exceptions
     */
    public function unresolvedExceptions(Request $request): JsonResponse
    {
        try {
            $exceptions = $this->monitoringRepository->getUnresolvedExceptions();

            return response()->jsonSuccess($exceptions->all());
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'unresolvedExceptions'])
                ->log('Unable to load unresolved exceptions');

            return response()->jsonGone('Unable to load unresolved exceptions');
        }
    }

    /**
     * Retorna timeline cronológico de eventos por tag.
     *
     * GET /monitoring/timeline/{tag}/{value}
     *
     * Exemplos:
     * - GET /monitoring/timeline/pedido_id/123
     * - GET /monitoring/timeline/user_id/uuid-aqui?period=7%20days
     *
     * Query params opcionais:
     * - period: período de busca (default: '24 hours', opções: '1 hour', '6 hours', '12 hours', '24 hours', '7 days', '30 days', '90 days')
     *
     * Retorna eventos agrupados por batch_id em ordem cronológica,
     * mostrando o fluxo completo de uma operação.
     */
    public function timeline(TimelineMonitoringRequest $request): JsonResponse
    {
        try {
            $tag = $request->route('tag');
            $value = $request->route('value');
            $period = $request->input('period', '24 hours');

            if (empty($tag) || empty($value)) {
                return response()->json([
                    'message' => 'Os parâmetros tag e value são obrigatórios.',
                ], 422);
            }

            $timeline = $this->monitoringRepository->getTimelineByTag($tag, $value, $period);

            if ($timeline->isEmpty()) {
                return response()->json([
                    'message' => 'Nenhum evento encontrado para esta tag no período especificado.',
                    'tag' => $tag,
                    'value' => $value,
                    'period' => $period,
                ], 404);
            }

            return response()->jsonSuccess([
                'tag' => $tag,
                'value' => $value,
                'period' => $period,
                'total_batches' => $timeline->count(),
                'timeline' => $timeline,
            ]);
        } catch (\Exception $exception) {
            logglyError()->exception($exception)
                ->performedOn(self::class)
                ->withTags(['action' => 'timeline'])
                ->log('Unable to load timeline');

            return response()->jsonGone('Unable to load timeline');
        }
    }

    /**
     * Agregados de uma métrica customizada (gauge/counter/histogram).
     *
     * GET /monitoring/metrics/{name}?period=1 hour
     *
     * count, avg, min, max, sum e percentis p50/p95/p99 do período (padrão 1
     * hora). Só o driver database guarda métricas consultáveis.
     */
    public function metrics(MetricsMonitoringRequest $request): JsonResponse
    {
        return response()->jsonSuccess(
            Monitoring::getMetrics((string) $request->route('name'), (string) $request->input('period', '1 hour'))
        );
    }

    /**
     * Contadores agregados de cache ou gate (watchers em mode=counters).
     *
     * GET /monitoring/counters/{group}?hours=24&limit=50
     *
     * `totals`: por operação/resultado (hit, miss, write, delete; allowed,
     * denied). `top`: "operação|chave normalizada" ou "resultado|ability", do
     * maior para o menor.
     */
    public function counters(CountersMonitoringRequest $request): JsonResponse
    {
        $hours = (int) $request->input('hours', 24);
        $all = Counters::totals((string) $request->route('group'), $hours);

        $totals = array_filter($all, fn ($field) => !str_contains((string) $field, '|'), ARRAY_FILTER_USE_KEY);
        $top = array_filter($all, fn ($field) => str_contains((string) $field, '|'), ARRAY_FILTER_USE_KEY);

        return response()->jsonSuccess([
            'group' => $request->route('group'),
            'hours' => $hours,
            'totals' => $totals,
            'top' => array_slice($top, 0, (int) $request->input('limit', 50), true),
        ]);
    }

    /**
     * ID de evento é UUID (`id` ou `uuid`). Qualquer outra coisa não existe —
     * e no PostgreSQL comparar texto com coluna uuid é erro, que respondia 410.
     */
    private function isEventId(mixed $id): bool
    {
        return is_string($id) && Str::isUuid($id);
    }

    /**
     * Quem resolveu = usuário autenticado do request.
     *
     * Antes vinha do campo `resolved_by` do body: qualquer usuário com acesso
     * às rotas registrava a resolução em nome de outro.
     */
    private function resolvedBy(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }
}
