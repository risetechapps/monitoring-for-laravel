<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Repository;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;
use RiseTechApps\Monitoring\Services\MonitoringQueryService;

/**
 * Repositório base de monitoramento.
 *
 * A lógica de queries foi extraída para MonitoringQueryService (v2.0).
 * Este repositório é responsável apenas pela formatação e orquestração
 * dos dados retornados ao controlador.
 */
class MonitoringRepository implements MonitoringRepositoryInterface
{
    /** Itens por página quando o cliente não informa */
    protected const DEFAULT_PER_PAGE = 50;

    /** Teto de itens por página — per_page é entrada do usuário */
    protected const MAX_PER_PAGE = 200;

    /**
     * Teto para consultas sem paginação (getAllEvents, getEventsByTypes, ...).
     *
     * A tabela `monitoring` cresce sem limite por natureza, então nenhuma leitura
     * pode carregar "tudo": sem teto, um único GET derruba o container.
     */
    protected const MAX_ROWS = 1000;

    /** Janela padrão da busca, em dias, quando o cliente não informa */
    protected const SEARCH_DEFAULT_DAYS = 30;

    /** Máximo de resultados da busca */
    protected const SEARCH_LIMIT = 100;

    /** Máximo de batches numa timeline (os mais recentes do período) */
    protected const TIMELINE_MAX_BATCHES = 50;

    protected string $table = 'monitoring';
    protected string $connection;
    protected MonitoringQueryService $queryService;

    protected array $jsonColumns = ['content', 'tags', 'user', 'device'];

    public function __construct(?string $connection = null)
    {
        $this->connection = $connection ?? config('monitoring.drivers.database.connection', config('database.default'));
        $this->queryService = new MonitoringQueryService($this->connection);
    }

    // ---------------------------------------------------------------
    // Escrita
    // ---------------------------------------------------------------

    public function create(array $data): void
    {
        $data = array_map(function (array $entry): array {
            $entry['id'] = self::generateUuid();
            return $entry;
        }, $data);

        $data = $this->encodeJsonColumns($data);

        // Um INSERT multi-linha por lote: o flush do fim do request pode ter
        // centenas de entradas, e um único statement gigante esbarra no limite
        // de parâmetros do driver (65535 no PostgreSQL; 9 colunas por linha).
        $chunkSize = max(1, (int) config('monitoring.insert_chunk_size', 200));
        $query = DB::connection($this->connection)->table($this->table);

        // insertOrIgnore: o `uuid` é único, então regravar a mesma entrada (o
        // spool-recover reprocessando um arquivo cujo INSERT chegou a entrar
        // antes de o processo morrer) não duplica nem falha.
        foreach (array_chunk($data, $chunkSize) as $rows) {
            $query->insertOrIgnore($rows);
        }
    }

    // ---------------------------------------------------------------
    // Leitura
    // ---------------------------------------------------------------

    public function getAllEvents(): Collection
    {
        return $this->formatEvents($this->queryService->getAll());
    }

    public function getEventById(string $id): Collection
    {
        $event = $this->queryService->findById($id);

        if (!$event) {
            return collect();
        }

        $related = $this->queryService->getByBatchId($event->batch_id)
            ->reject(fn($row) => $row->id === $event->id)
            ->values();

        return collect($this->formatEvent($event, $related, [], $this->originalTraces($related->concat([$event]))));
    }

    public function getEventsByTypes(string $type): Collection
    {
        $events = $this->queryService->getByType($type);

        if ($events->isEmpty()) {
            return collect();
        }

        $batchIds = $events->pluck('batch_id')->unique()->values()->toArray();

        // Teto na expansão de related. Cada evento primário traz os irmãos do
        // mesmo batch; sem limite, batches grandes multiplicam as linhas e o
        // resultado cresce muito além dos eventos primários (já limitados).
        // Em conjuntos grandes alguns related são truncados — aceitável num
        // listagem de dashboard, ao contrário de estourar a memória.
        $related = DB::connection($this->connection)
            ->table($this->table)
            ->whereIn('batch_id', $batchIds)
            ->orderBy('created_at', 'DESC')
            ->limit(self::MAX_ROWS)
            ->get()
            ->groupBy('batch_id');

        $originals = $this->originalTraces($events->concat($related->flatten(1)));

        return $events->map(function (\stdClass $event) use ($related, $originals): array {
            $relatedEvents = $related->get($event->batch_id, collect())
                ->reject(fn($row) => $row->id === $event->id)
                ->values();

            return $this->formatEvent($event, $relatedEvents, [], $originals);
        });
    }

    /**
     * Busca por tags JSON com rastreabilidade recursiva por batch_id.
     *
     * @param array<string, string> $tags ex.: ['user_id' => 'uuid-aqui']
     */
    public function getEventsByTags(array $tags = []): Collection
    {
        if (empty($tags)) {
            return collect(EntryType::getTypes());
        }

        $rows = $this->queryService->getByTagsWithBatchExpansion($tags);

        return $this->formatEvents($rows);
    }

    /**
     * Busca logs por user_id nas tags com expansão completa de batch.
     */
    public function getEventsByUserId(string $userId): Collection
    {
        return $this->formatEvents($this->queryService->getByUserId($userId));
    }

    public function getByBatch(string $id): Collection
    {
        return $this->queryService->getByBatchId($id);
    }

    public function getLast24Hours(): Collection
    {
        return $this->queryService->getRecentDays(1);
    }

    public function getLast7Days(): Collection
    {
        return $this->queryService->getRecentDays(7);
    }

    public function getLast15Days(): Collection
    {
        return $this->queryService->getRecentDays(15);
    }

    public function getLast30Days(): Collection
    {
        return $this->queryService->getRecentDays(30);
    }

    public function getLast60Days(): Collection
    {
        return $this->queryService->getRecentDays(60);
    }

    public function getLast90Days(): Collection
    {
        return $this->queryService->getRecentDays(90);
    }

    // ---------------------------------------------------------------
    // Resolução de Exceções
    // ---------------------------------------------------------------

    /**
     * Marca um evento como resolvido.
     */
    public function resolveEvent(string $id, ?string $resolvedBy = null): bool
    {
        $event = $this->queryService->findById($id);

        if (!$event) {
            return false;
        }

        $updated = DB::connection($this->connection)
            ->table($this->table)
            ->where('id', $event->id)
            ->update([
                'resolved_at' => now(),
                'resolved_by' => $resolvedBy,
            ]);

        return $updated > 0;
    }

    /**
     * Marca múltiplos eventos de exceção como resolvidos.
     */
    public function resolveExceptionType(string $exceptionClass, ?string $resolvedBy = null): int
    {
        return DB::connection($this->connection)
            ->table($this->table)
            ->where('type', EntryType::EXCEPTION)
            ->whereNull('resolved_at')
            ->whereRaw("{$this->queryService->jsonText('content', 'class')} = ?", [$exceptionClass])
            ->update([
                'resolved_at' => now(),
                'resolved_by' => $resolvedBy,
            ]);
    }

    /**
     * Remove o status de resolvido de um evento.
     */
    public function unresolveEvent(string $id): bool
    {
        $event = $this->queryService->findById($id);

        if (!$event) {
            return false;
        }

        $updated = DB::connection($this->connection)
            ->table($this->table)
            ->where('id', $event->id)
            ->update([
                'resolved_at' => null,
                'resolved_by' => null,
            ]);

        return $updated > 0;
    }

    /**
     * Lista exceções não resolvidas agrupadas por tipo.
     */
    public function getUnresolvedExceptions(): Collection
    {
        $class = $this->queryService->jsonText('content', 'class');

        $exceptions = DB::connection($this->connection)
            ->table($this->table)
            ->where('type', EntryType::EXCEPTION)
            ->whereNull('resolved_at')
            ->selectRaw("{$class} as exception_class, COUNT(*) as count, MAX(created_at) as last_occurrence")
            ->groupBy(DB::raw($class))
            ->orderByDesc('count')
            ->get();

        return $exceptions->map(fn($row) => [
            'exception_class' => $row->exception_class,
            'count' => $row->count,
            'last_occurrence' => $row->last_occurrence,
        ]);
    }

    public function paginateEvents(array $filters): array
    {
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));

        $page = $this->queryService->paginate(
            $filters,
            $perPage,
            (int) ($filters['page'] ?? 1),
            self::SEARCH_DEFAULT_DAYS
        );

        return [
            'data' => $this->formatEvents($page->items())->all(),
            'recordsTotal' => $page->total(),
            'recordsFiltered' => $page->total(),
            // false: recordsTotal é estimativa (tabela inteira) ou o teto
            // `pagination.count_limit` (com filtro) — mostrar "~N" / "N+".
            'totalIsExact' => $this->queryService->lastTotalExact(),
            'totalPages' => $page->lastPage(),
            'perPage' => $page->perPage(),
            'current_page' => $page->currentPage(),
        ];
    }

    /**
     * Busca por substring em content/tags dentro de uma janela temporal.
     *
     * A lógica de query (janela obrigatória, driver-aware, escape de curingas)
     * vive em MonitoringQueryService::search. A versão anterior fazia
     * LOWER(content) LIKE '%...%' sem recorte de data — full table scan e
     * índice descartado pelo LOWER() na coluna.
     */
    public function searchEvents(string $query, ?string $type = null, int $days = self::SEARCH_DEFAULT_DAYS): Collection
    {
        return $this->formatEvents(
            $this->queryService->search($query, $type, max(1, $days), self::SEARCH_LIMIT)
        );
    }

    /**
     * Retorna timeline cronológico de eventos por tag, agrupado por batch_id único.
     */
    public function getTimelineByTag(string $tag, string $value, string $period = '24 hours'): Collection
    {
        // A tag vem da URL. Antes era interpolada no SQL ('$.$tag') — injeção.
        if (!MonitoringQueryService::isSafeJsonKey($tag)) {
            return collect();
        }

        $since = now()->sub($this->parsePeriod($period));

        // Batches (os mais recentes, até o teto) com eventos que contêm a tag —
        // contenção jsonb no PostgreSQL, JSON_EXTRACT parametrizado no MySQL.
        // Antes: todas as linhas da tag e depois UMA query por batch (N+1, sem
        // limite) — uma tag comum como user_id virava centenas de queries.
        $batchIds = $this->queryService
            ->scopeTagKey(DB::connection($this->connection)->table($this->table), $tag, $value)
            ->where('created_at', '>=', $since)
            ->select('batch_id')
            ->selectRaw('MIN(created_at) as first_at')
            ->groupBy('batch_id')
            ->orderByDesc('first_at')
            ->limit(self::TIMELINE_MAX_BATCHES)
            ->pluck('batch_id')
            ->all();

        if ($batchIds === []) {
            return collect();
        }

        // Todos os eventos desses batches numa query só
        $byBatch = DB::connection($this->connection)
            ->table($this->table)
            ->whereIn('batch_id', $batchIds)
            ->where('created_at', '>=', $since)
            ->orderBy('created_at', 'asc')
            ->limit(self::MAX_ROWS)
            ->get()
            ->groupBy('batch_id');

        // Ordem cronológica de início do batch
        return $byBatch->map(function (Collection $batchEvents, string $batchId) {
            // Encontra o evento principal (primeiro do batch)
            $firstEvent = $batchEvents->first();

            // Formata todos os eventos do batch em ordem cronológica
            $timeline = $batchEvents->map(fn($e) => $this->formatTimelineEvent($e));

            return [
                'batch_id' => $batchId,
                'started_at' => $firstEvent?->created_at,
                'timeline' => $timeline,
                'duration_ms' => $this->calculateDuration($batchEvents),
                'event_count' => $batchEvents->count(),
            ];
        })->values();
    }

    /**
     * Formata evento para timeline.
     */
    protected function formatTimelineEvent(\stdClass $event): array
    {
        return [
            'id' => $event->id,
            'uuid' => $event->uuid,
            'batch_id' => $event->batch_id,
            'type' => $event->type,
            'type_label' => $this->getTypeLabel($event->type),
            'icon' => $this->getTypeIcon($event->type),
            'content' => $this->decodeIfJson($event->content),
            'tags' => $this->decodeIfJson($event->tags),
            'created_at' => $event->created_at,
            'time_from_start_ms' => null, // Calculado posteriormente
        ];
    }

    /**
     * Calcula a duração total do batch.
     */
    protected function calculateDuration(Collection $events): ?int
    {
        if ($events->count() < 2) {
            return null;
        }

        $first = $events->first();
        $last = $events->last();

        // Carbon 3: diffInMilliseconds() devolve float e com sinal — direto no
        // retorno ?int dava TypeError (500 em toda timeline com 2+ eventos).
        return (int) round(abs(
            Carbon::parse($first->created_at)->diffInMilliseconds(Carbon::parse($last->created_at))
        ));
    }

    /**
     * Parse período string para DateInterval.
     */
    protected function parsePeriod(string $period): \DateInterval
    {
        $mapping = [
            '1 hour' => 'PT1H',
            '6 hours' => 'PT6H',
            '12 hours' => 'PT12H',
            '24 hours' => 'P1D',
            '1 day' => 'P1D',
            '7 days' => 'P7D',
            '1 week' => 'P7D',
            '30 days' => 'P30D',
            '1 month' => 'P30D',
            '90 days' => 'P90D',
            '3 months' => 'P90D',
        ];

        $interval = $mapping[$period] ?? 'P1D';

        return new \DateInterval($interval);
    }

    /**
     * Retorna label amigável para o tipo.
     */
    protected function getTypeLabel(string $type): string
    {
        return match ($type) {
            'request' => 'Requisição HTTP',
            'exception' => 'Exceção',
            'query' => 'Query SQL',
            'job' => 'Job',
            'cache' => 'Cache',
            'event' => 'Evento',
            'mail' => 'E-mail',
            'notification' => 'Notificação',
            'client_request' => 'Requisição Externa',
            'command' => 'Comando',
            'schedule' => 'Agendamento',
            'queue' => 'Worker de Fila',
            'gate' => 'Autorização',
            'log' => 'Log',
            'model' => 'Model',
            'metric' => 'Métrica',
            default => $type,
        };
    }

    /**
     * Retorna ícone para o tipo.
     */
    protected function getTypeIcon(string $type): string
    {
        return match ($type) {
            'request' => '🌐',
            'exception' => '🚨',
            'query' => '🗄️',
            'job' => '⚙️',
            'cache' => '⚡',
            'event' => '📡',
            'mail' => '📧',
            'notification' => '🔔',
            'client_request' => '↗️',
            'command' => '⌨️',
            'schedule' => '⏰',
            'queue' => '🧵',
            'gate' => '🔒',
            'log' => '📝',
            'model' => '📦',
            'metric' => '📊',
            default => '📋',
        };
    }

    // ---------------------------------------------------------------
    // Formatação
    // ---------------------------------------------------------------

    /**
     * user/device de cada batch, para as linhas que não os guardam.
     *
     * Só a primeira entrada do batch grava user e device — e a primeira depois
     * de o contexto mudar, ex.: login (ver IncomingEntry::firstWithContext).
     * Uma query por listagem traz essas linhas ("carriers").
     *
     * @param iterable<\stdClass> $events
     * @return array<string, Collection<int, \stdClass>> batch_id => carriers
     */
    protected function batchContext(iterable $events): array
    {
        $batchIds = [];

        foreach ($events as $event) {
            if (($event->device ?? null) === null && !empty($event->batch_id)) {
                $batchIds[$event->batch_id] = true;
            }
        }

        if ($batchIds === []) {
            return [];
        }

        return DB::connection($this->connection)
            ->table($this->table)
            ->whereIn('batch_id', array_keys($batchIds))
            ->whereNotNull('device')
            ->get(['uuid', 'batch_id', 'user', 'device'])
            ->groupBy('batch_id')
            ->all();
    }

    /**
     * Carrier que vale para a entrada: o último do batch gravado antes dela.
     * uuid é v7 (ordenado por tempo) — mais fino que created_at, em segundos.
     *
     * @param Collection<int, \stdClass> $carriers
     */
    protected function carrierFor(\stdClass $event, Collection $carriers): ?\stdClass
    {
        $carriers = $carriers->filter(fn ($row) => ($row->device ?? null) !== null)->sortBy('uuid');

        return $carriers->last(fn ($row) => strcmp((string) $row->uuid, (string) $event->uuid) <= 0)
            ?? $carriers->first();
    }

    /**
     * Formata uma lista, recuperando user/device pelo batch numa query só.
     *
     * @param iterable<\stdClass> $events
     * @return Collection<int, array<string, mixed>>
     */
    protected function formatEvents(iterable $events): Collection
    {
        $events = collect($events);
        $context = $this->batchContext($events);
        $originals = $this->originalTraces($events);

        return $events->map(fn ($event) => $this->formatEvent($event, null, $context, $originals))->values();
    }

    /**
     * Content das primeiras ocorrências das exceções repetidas da lista
     * (ver Support\ExceptionDeduplicator), numa query só.
     *
     * @param iterable<\stdClass> $events
     * @return array<string, array<string, mixed>> uuid => content decodificado
     */
    protected function originalTraces(iterable $events): array
    {
        $uuids = [];

        foreach ($events as $event) {
            $content = $this->decodeIfJson($event->content ?? null);

            if (is_array($content) && ($uuid = $this->occurrenceOf($content)) !== null) {
                $uuids[$uuid] = true;
            }
        }

        if ($uuids === []) {
            return [];
        }

        return DB::connection($this->connection)
            ->table($this->table)
            ->whereIn('uuid', array_keys($uuids))
            ->get(['uuid', 'content'])
            ->mapWithKeys(fn ($row) => [$row->uuid => (array) $this->decodeIfJson($row->content)])
            ->all();
    }

    /** uuid da primeira ocorrência — no content do ExceptionWatcher ou no `exception` do Loggly. */
    protected function occurrenceOf(array $content): ?string
    {
        $uuid = $content['occurrence_of'] ?? $content['exception']['occurrence_of'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    /**
     * content.hostname, que passou a ser gravado no device (uma vez por batch).
     * Linhas antigas já o têm no content.
     */
    protected function withHostname(mixed $content, mixed $device): mixed
    {
        if (is_array($content) && !isset($content['hostname']) && is_array($device) && isset($device['server_hostname'])) {
            $content['hostname'] = $device['server_hostname'];
        }

        return $content;
    }

    /**
     * Devolve trace e line_preview da primeira ocorrência à repetida.
     *
     * @param array<string, array<string, mixed>> $originals
     */
    protected function withOriginalTrace(mixed $content, array $originals): mixed
    {
        if (!is_array($content) || ($uuid = $this->occurrenceOf($content)) === null || !isset($originals[$uuid])) {
            return $content;
        }

        $original = $originals[$uuid];
        $trace = $original['trace'] ?? $original['exception']['trace'] ?? null;
        $preview = $original['line_preview'] ?? null;

        if (isset($content['occurrence_of'])) {
            $content['trace'] = $trace;
            $content['line_preview'] = $preview;
        } else {
            $content['exception']['trace'] = $trace;
        }

        return $content;
    }

    /**
     * @param array<string, Collection<int, \stdClass>> $context de batchContext()
     * @param array<string, array<string, mixed>> $originals de originalTraces()
     * @return array<string, mixed>
     */
    protected function formatEvent(\stdClass $event, ?Collection $related = null, array $context = [], array $originals = []): array
    {
        $related ??= collect();

        if (($event->device ?? null) === null) {
            // Entrada sem contexto próprio: herda do carrier do batch.
            $carrier = $this->carrierFor($event, $context[$event->batch_id] ?? $related);

            $event->user = $carrier?->user;
            $event->device = $carrier?->device;
        }

        return [
            'id' => $event->id,
            'uuid' => $event->uuid,
            'batch_id' => $event->batch_id,
            'type' => $event->type,
            'content' => $this->withHostname(
                $this->withOriginalTrace($this->decodeIfJson($event->content), $originals),
                $this->decodeIfJson($event->device ?? null)
            ),
            'tags' => $this->decodeIfJson($event->tags),
            'user' => $this->decodeIfJson($event->user ?? null),
            'device' => $this->decodeIfJson($event->device ?? null),
            'resolved_at' => $event->resolved_at ?? null,
            'resolved_by' => $event->resolved_by ?? null,
            'is_resolved' => !empty($event->resolved_at),
            'created_at' => $event->created_at,
            'updated_at' => $event->updated_at,
            'related_events' => $related->map(fn($r) => [
                'id' => $r->id,
                'uuid' => $r->uuid,
                'batch_id' => $r->batch_id,
                'type' => $r->type,
                'content' => $this->withOriginalTrace($this->decodeIfJson($r->content), $originals),
                'tags' => $this->decodeIfJson($r->tags),
                'resolved_at' => $r->resolved_at ?? null,
                'resolved_by' => $r->resolved_by ?? null,
                'is_resolved' => !empty($r->resolved_at),
                'created_at' => $r->created_at,
                'updated_at' => $r->updated_at,
            ])->values(),
        ];
    }

    // ---------------------------------------------------------------
    // Utilitários
    // ---------------------------------------------------------------

    protected function encodeJsonColumns(array $data): array
    {
        foreach ($data as $i => $row) {
            foreach ($this->jsonColumns as $column) {
                if (isset($row[$column]) && (is_array($row[$column]) || is_object($row[$column]))) {
                    $data[$i][$column] = json_encode($row[$column]);
                }
            }
        }

        return $data;
    }

    protected function decodeIfJson(mixed $value): mixed
    {
        if (is_string($value) && $this->isJson($value)) {
            return json_decode($value, true);
        }

        return $value;
    }

    protected function isJson(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        json_decode($value);

        return json_last_error() === JSON_ERROR_NONE;
    }

    protected static function generateUuid(): string
    {
        return \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
    }
}
