<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RiseTechApps\Monitoring\Support\JsonSql;

/**
 * Serviço centralizado de consultas ao banco de monitoramento.
 *
 * Encapsula toda a lógica de query, garantindo:
 * - Reutilização de builders (similar a Eloquent Scopes)
 * - Consultas otimizadas e preparadas para os índices existentes
 * - Ponto único de manutenção
 */
class MonitoringQueryService
{
    /**
     * Teto de linhas para as consultas sem paginação.
     *
     * A tabela `monitoring` cresce sem limite por natureza — um `select *` nela
     * não tem tamanho previsível. Toda leitura sem paginação usa este teto;
     * é preferível devolver as N mais recentes a estourar a memória do container.
     * Para volumes maiores, use `paginate()` ou o export.
     */
    public const int MAX_ROWS = 1000;

    protected string $table = 'monitoring';

    public function __construct(protected string $connection)
    {
    }

    // ---------------------------------------------------------------
    // Builder base (equivalente ao newQuery() do Eloquent)
    // ---------------------------------------------------------------

    private function query(): \Illuminate\Database\Query\Builder
    {
        return DB::connection($this->connection)->table($this->table);
    }

    // ---------------------------------------------------------------
    // Scopes reutilizáveis
    // ---------------------------------------------------------------

    /** Scope: filtra por tipo */
    public function scopeType(\Illuminate\Database\Query\Builder $query, string $type): \Illuminate\Database\Query\Builder
    {
        return $query->where('type', $type);
    }

    /** Scope: filtra por batch_id — usa o índice `monitoring_batch_id_idx` */
    public function scopeBatch(\Illuminate\Database\Query\Builder $query, string $batchId): \Illuminate\Database\Query\Builder
    {
        return $query->where('batch_id', $batchId);
    }

    /** Scope: filtra por intervalo de datas — usa o índice `monitoring_created_at_idx` */
    public function scopeDateRange(
        \Illuminate\Database\Query\Builder $query,
        Carbon                             $from,
        ?Carbon                            $to = null
    ): \Illuminate\Database\Query\Builder
    {
        $query->where('created_at', '>=', $from->toDateTimeString());

        if ($to) {
            $query->where('created_at', '<=', $to->toDateTimeString());
        }

        return $query;
    }

    /** Scope: filtra por um par chave => valor dentro da coluna JSON `tags` */
    public function scopeTagKey(
        \Illuminate\Database\Query\Builder $query,
        string                             $key,
        string                             $value
    ): \Illuminate\Database\Query\Builder
    {
        // A chave vem do request (POST /tags, ?tags[...], timeline). Fora da
        // lista segura não há como casar com nada: filtro vazio, nunca SQL.
        if (!JsonSql::isSafeKey($key)) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->driver() === 'pgsql') {
            // Contenção jsonb: usa o índice GIN `monitoring_tags_gin_idx`
            // ((tags::jsonb)). O antigo `tags->>? = ?`, com a chave como
            // parâmetro, não casava com índice nenhum — varria a tabela.
            // O valor pode ter sido gravado como texto ou número (ex.: user_id
            // inteiro), então as duas formas são aceitas.
            $candidates = [json_encode([$key => $value])];

            if (is_numeric($value) && (string) ($value + 0) === $value) {
                $candidates[] = json_encode([$key => $value + 0]);
            }

            $query->where(function ($q) use ($candidates) {
                foreach ($candidates as $candidate) {
                    $q->orWhereRaw('tags::jsonb @> ?::jsonb', [$candidate]);
                }
            });
        } else {
            // MySQL/MariaDB: para user_id a expressão é idêntica à da coluna
            // gerada `tags_user_id`, então o otimizador usa o índice dela.
            // Número e texto viram o mesmo texto ('42'), como no PostgreSQL.
            $query->whereRaw($this->jsonText('tags', $key) . ' = ?', [$value]);
        }

        return $query;
    }

    /** Expressão SQL do valor (texto) de uma chave JSON — ver Support\JsonSql. */
    public function jsonText(string $column, string $key): string
    {
        return JsonSql::text($this->connection(), $column, $key);
    }

    /** Expressão SQL do valor (número) de uma chave JSON — ver Support\JsonSql. */
    public function jsonNumber(string $column, string $key): string
    {
        return JsonSql::number($this->connection(), $column, $key);
    }

    /** Chave de tag/JSON aceitável: letras, números, `_`, `-` e `:`. */
    public static function isSafeJsonKey(string $key): bool
    {
        return JsonSql::isSafeKey($key);
    }

    /** pgsql, sqlite ou mysql (MySQL e MariaDB). */
    public function driver(): string
    {
        return JsonSql::driver($this->connection());
    }

    private function connection(): \Illuminate\Database\ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    /** Scope: filtra por múltiplos pares chave => valor dentro do JSON `tags` */
    public function scopeTags(
        \Illuminate\Database\Query\Builder $query,
        array                              $tags
    ): \Illuminate\Database\Query\Builder
    {
        foreach ($tags as $key => $value) {
            $this->scopeTagKey($query, $key, (string)$value);
        }
        return $query;
    }

    /** Scope: registros mais antigos que N dias (para retenção) */
    public function scopeOlderThan(\Illuminate\Database\Query\Builder $query, int $days): \Illuminate\Database\Query\Builder
    {
        return $query->where('created_at', '<', Carbon::now()->subDays($days)->toDateTimeString());
    }

    /** Scope: ordenação padrão decrescente */
    public function scopeLatestFirst(\Illuminate\Database\Query\Builder $query): \Illuminate\Database\Query\Builder
    {
        return $query->orderBy('created_at', 'DESC');
    }

    /** Scope: teto de linhas para consultas sem paginação (ver MAX_ROWS) */
    public function scopeCapped(\Illuminate\Database\Query\Builder $query, ?int $limit = null): \Illuminate\Database\Query\Builder
    {
        return $query->limit($limit ?? self::MAX_ROWS);
    }

    // ---------------------------------------------------------------
    // Métodos de consulta públicos
    // ---------------------------------------------------------------

    public function getAll(): Collection
    {
        return $this->scopeCapped($this->scopeLatestFirst($this->query()))->get();
    }

    public function findById(string $id): ?\stdClass
    {
        return $this->query()
            ->where('uuid', $id)
            ->orWhere('id', $id)
            ->first();
    }

    public function getByBatchId(string $batchId): Collection
    {
        return $this->scopeCapped(
            $this->scopeLatestFirst(
                $this->scopeBatch($this->query(), $batchId)
            )
        )->get();
    }

    public function getByType(string $type): Collection
    {
        return $this->scopeCapped(
            $this->scopeLatestFirst(
                $this->scopeType($this->query(), $type)
            )
        )->get();
    }

    /**
     * Busca por tags JSON com rastreabilidade recursiva por batch_id.
     *
     * 1. Encontra todos os logs cujas tags contêm os pares informados
     * 2. Coleta os batch_ids únicos desses logs
     * 3. Retorna TODOS os logs que compartilham esses batch_ids
     *    (reconstrói o fluxo completo da requisição / job)
     *
     * @param array<string, string> $tags ex.: ['user_id' => 'uuid-aqui']
     */
    public function getByTagsWithBatchExpansion(array $tags): Collection
    {
        if (empty($tags)) {
            return collect();
        }

        // Passo 1: batch_ids dos logs que satisfazem o filtro.
        // Só a coluna batch_id é lida — os registros completos vêm no passo 2,
        // e trazê-los aqui seria carregar o mesmo dado duas vezes.
        $batchIds = $this->scopeCapped(
            $this->scopeLatestFirst(
                $this->scopeTags($this->query(), $tags)
            )
        )->pluck('batch_id')->unique()->values()->toArray();

        if (empty($batchIds)) {
            return collect();
        }

        // Passo 2: expansão — todos os logs dos mesmos batches
        return $this->scopeCapped(
            $this->scopeLatestFirst(
                $this->query()->whereIn('batch_id', $batchIds)
            )
        )->get();
    }

    /**
     * Busca apenas por user_id nas tags, com expansão de batch.
     */
    public function getByUserId(string $userId): Collection
    {
        return $this->getByTagsWithBatchExpansion(['user_id' => $userId]);
    }

    /**
     * Retorna logs mais recentes que $days atrás.
     */
    public function getRecentDays(int $days): Collection
    {
        return $this->scopeCapped(
            $this->scopeLatestFirst(
                $this->scopeDateRange($this->query(), Carbon::now()->subDays($days))
            )
        )->get();
    }

    /**
     * Conta eventos por tipo num período, agregando no banco.
     *
     * Existe para o endpoint /monitoring/compare, que antes carregava todos os
     * eventos do período na memória só para chamar count() e groupBy() em PHP.
     *
     * @return array{total: int, by_type: array<string, int>}
     */
    public function countByTypeSince(int $days, ?string $type = null): array
    {
        return $this->countByTypeBetween(Carbon::now()->subDays($days), null, $type);
    }

    /**
     * Como countByTypeSince(), numa janela fechada — `previous_7_days` do
     * /compare é [agora-14d, agora-7d].
     *
     * @return array{total: int, by_type: array<string, int>}
     */
    public function countByTypeBetween(Carbon $from, ?Carbon $to = null, ?string $type = null): array
    {
        $query = $this->scopeDateRange($this->query(), $from, $to);

        if ($type !== null) {
            $this->scopeType($query, $type);
        }

        $rows = $query->select('type', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('type')
            ->get();

        $byType = [];
        $total = 0;

        foreach ($rows as $row) {
            $count = (int)$row->aggregate;
            $byType[$row->type] = $count;
            $total += $count;
        }

        return ['total' => $total, 'by_type' => $byType];
    }

    /**
     * Agrega os valores de uma métrica customizada (gauge/counter/histogram)
     * registrada desde `$since`. A agregação roda no banco.
     *
     * Percentis pelo método nearest-rank: o valor na posição ceil(p × N) da
     * lista ordenada — uma query ORDER BY/LIMIT por percentil, igual em todos
     * os drivers (MySQL e SQLite não têm percentile_cont).
     *
     * @return array{count: int, avg: float, min: float, max: float, sum: float, p50: float, p95: float, p99: float}
     */
    public function metricAggregates(string $name, Carbon $since): array
    {
        $value = $this->jsonNumber('content', 'value');

        $base = fn () => $this->scopeDateRange($this->scopeType($this->query(), 'metric'), $since)
            ->whereRaw("{$this->jsonText('content', 'metric_name')} = ?", [$name])
            ->whereRaw("{$value} IS NOT NULL");

        $row = $base()
            ->selectRaw("COUNT(*) as count, AVG({$value}) as avg, MIN({$value}) as min, MAX({$value}) as max, SUM({$value}) as sum")
            ->first();

        $count = (int) ($row->count ?? 0);

        $percentile = function (int $p) use ($base, $value, $count): float {
            if ($count === 0) {
                return 0.0;
            }

            return (float) $base()
                ->orderByRaw($value)
                ->offset(max(0, (int) ceil($p / 100 * $count) - 1))
                ->limit(1)
                ->selectRaw("{$value} as v")
                ->value('v');
        };

        return [
            'count' => $count,
            'avg'   => round((float) ($row->avg ?? 0), 4),
            'min'   => (float) ($row->min ?? 0),
            'max'   => (float) ($row->max ?? 0),
            'sum'   => (float) ($row->sum ?? 0),
            'p50'   => $percentile(50),
            'p95'   => $percentile(95),
            'p99'   => $percentile(99),
        ];
    }

    /**
     * Retorna registros para backup em lote (chunked por data de criação).
     *
     * @param int $retentionDays
     * @param int $chunkSize
     * @param callable $callback Recebe Collection de stdClass
     */
    public function chunkForRetention(int $retentionDays, int $chunkSize, callable $callback): void
    {
        $this->scopeOlderThan($this->query(), $retentionDays)
            ->orderBy('created_at', 'ASC')
            ->chunk($chunkSize, $callback);
    }

    /**
     * Remove registros por IDs em lote.
     */
    public function deleteByIds(array $ids): int
    {
        return $this->query()->whereIn('id', $ids)->delete();
    }

    /**
     * Retorna registros para backup em lote por tipo específico.
     *
     * @param string $entryType Tipo de entrada (exception, request, etc.)
     * @param int $retentionDays Dias de retenção
     * @param int $chunkSize Tamanho do lote
     * @param bool $keepUnresolved Manter exceções não resolvidas
     * @param callable $callback Função de callback
     */
    public function chunkForRetentionByType(
        string   $entryType,
        int      $retentionDays,
        int      $chunkSize,
        bool     $keepUnresolved,
        callable $callback
    ): void
    {
        $query = $this->query()
            ->where('type', $entryType)
            ->where('created_at', '<', Carbon::now()->subDays($retentionDays)->toDateTimeString());

        // Para exceções, opcionalmente mantém não resolvidas
        if ($keepUnresolved && $entryType === 'exception') {
            $query->whereNotNull('resolved_at');
        }

        // chunkById, NÃO chunk(): o callback apaga as linhas do lote, e o chunk()
        // pagina por OFFSET — a cada página o offset pulava um lote inteiro do
        // que sobrou, e cada execução apagava só ~metade do elegível. O id é
        // UUID v7 (ordenável pelo tempo), então a ordem continua cronológica.
        $query->chunkById($chunkSize, $callback, 'id');
    }

    /**
     * Apaga, sem exportar, o que passou da retenção de um tipo.
     *
     * Lê só o `id` (o chunkForRetentionByType traz o content inteiro para o
     * export) e apaga em lotes, cada um numa transação curta — um DELETE único
     * de milhões de linhas segura lock e WAL por minutos.
     *
     * @return int linhas apagadas
     */
    public function deleteExpiredByType(string $entryType, int $retentionDays, bool $keepUnresolved, int $batchSize = 5000): int
    {
        $cutoff = Carbon::now()->subDays($retentionDays)->toDateTimeString();
        $deleted = 0;

        do {
            $query = $this->query()
                ->where('type', $entryType)
                ->where('created_at', '<', $cutoff);

            if ($keepUnresolved && $entryType === 'exception') {
                $query->whereNotNull('resolved_at');
            }

            $ids = $query->orderBy('id')->limit(max(1, $batchSize))->pluck('id')->all();

            if ($ids !== []) {
                $deleted += $this->deleteByIds($ids);
            }
        } while (count($ids) >= $batchSize);

        return $deleted;
    }

    /**
     * Busca por substring em content/tags, limitada a uma janela temporal.
     *
     * Duas decisões de performance:
     *
     *  1. A janela `created_at >= now - $days` é obrigatória. Sem ela, o LIKE
     *     `%termo%` varre a tabela inteira; com ela, o índice de created_at
     *     restringe o range antes do LIKE rodar.
     *
     *  2. Case-insensitive SEM LOWER() na coluna: LOWER(content) descartaria
     *     qualquer índice. No pgsql usamos ILIKE (indexável por pg_trgm, ver a
     *     migration de índices); no mysql o LIKE já é case-insensitive nas
     *     collations _ci padrão.
     *
     * Curingas do usuário (% e _) são escapados para não alterarem o padrão nem
     * transformarem a busca num scan mais amplo do que o pedido.
     *
     * @param int $days Janela de busca em dias (a partir de agora)
     * @param int $limit Máximo de linhas retornadas
     */
    public function search(string $term, ?string $type, int $days, int $limit): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return collect();
        }

        $query = $this->scopeDateRange($this->query(), Carbon::now()->subDays($days));

        if ($type !== null && $type !== '') {
            $this->scopeType($query, $type);
        }

        $this->scopeContentSearch($query, $term);

        return $this->scopeLatestFirst($query)->limit($limit)->get();
    }

    /** Scope: substring em content/tags, com os curingas de LIKE escapados */
    public function scopeContentSearch(\Illuminate\Database\Query\Builder $query, string $term): \Illuminate\Database\Query\Builder
    {
        $pattern = '%' . JsonSql::escapeLike(trim($term)) . '%';
        $connection = $this->connection();

        // Sem diferenciar maiúsculas em todos os drivers (ver JsonSql::like)
        return $query->where(function ($q) use ($pattern, $connection) {
            $q->whereRaw(JsonSql::like($connection, 'content'), [$pattern])
                ->orWhereRaw(JsonSql::like($connection, 'tags'), [$pattern]);
        });
    }

    /**
     * Página de eventos para listagem (tabela do painel).
     *
     * Filtros: type, from/to (Y-m-d), unresolved, search, tags (chave => valor), sort,
     * order. Toda entrada vem do request: a ordenação passa por lista fechada e
     * a busca textual só roda dentro de uma janela de datas — sem `from`, vale
     * `$searchDays` para trás, para o LIKE não varrer a tabela inteira.
     */
    public function paginate(array $filters, int $perPage, int $page, int $searchDays = 30): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $query = $this->query();

        if (!empty($filters['type'])) {
            $this->scopeType($query, (string) $filters['type']);
        }

        // Tags arbitrárias (chave => valor) vindas do request. Chave fora da
        // lista de caracteres seguros ou valor não escalar é ignorado.
        foreach ((array) ($filters['tags'] ?? []) as $key => $value) {
            if (is_string($key) && self::isSafeJsonKey($key) && is_scalar($value) && (string) $value !== '') {
                $this->scopeTagKey($query, $key, (string) $value);
            }
        }

        $from = $this->parseDay($filters['from'] ?? null);
        $to = $this->parseDay($filters['to'] ?? null);

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '' && !$from) {
            $from = Carbon::now()->subDays($searchDays)->startOfDay();
        }

        if ($from) {
            $this->scopeDateRange($query, $from->startOfDay(), $to?->endOfDay());
        } elseif ($to) {
            $query->where('created_at', '<=', $to->endOfDay()->toDateTimeString());
        }

        if (!empty($filters['unresolved'])) {
            $query->whereNull('resolved_at');
        }

        if ($search !== '') {
            $this->scopeContentSearch($query, $search);
        }

        $sort = in_array($filters['sort'] ?? null, ['created_at', 'type'], true) ? $filters['sort'] : 'created_at';
        $order = strtolower((string) ($filters['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $page = max(1, $page);

        // Sem `wheres` = tabela inteira. O paginate() do Laravel fazia um
        // count(*) exato: 52s numa tabela de 22 mi de linhas, para uma página
        // que sai em 10ms. Agora o total é estimado (tabela inteira) ou contado
        // até um teto (com filtro) — ver countFor().
        [$total, $exact] = $this->countFor($query, empty($query->wheres));

        $items = (clone $query)->orderBy($sort, $order)->forPage($page, $perPage)->get();

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator($items, $total, $perPage, $page);
        $this->lastTotalExact = $exact;

        return $paginator;
    }

    /** O total do último paginate() é exato? false = estimado ou no teto. */
    private bool $lastTotalExact = true;

    public function lastTotalExact(): bool
    {
        return $this->lastTotalExact;
    }

    /**
     * Total para a paginação: [total, exato?].
     *
     * - Tabela inteira: estimativa das estatísticas do banco (pg_class /
     *   information_schema), instantânea. Só vale acima do teto — abaixo dele
     *   (tabela pequena, estatística ainda não coletada) o count exato é barato.
     * - Com filtro: conta no máximo `pagination.count_limit` + 1 linhas
     *   (subquery com LIMIT). Passou do teto → devolve o teto, não exato.
     *
     * @return array{0: int, 1: bool}
     */
    protected function countFor(\Illuminate\Database\Query\Builder $query, bool $wholeTable): array
    {
        $limit = (int) config('monitoring.pagination.count_limit', 10000);

        if ($limit <= 0) {
            return [(clone $query)->count(), true];
        }

        if ($wholeTable) {
            $estimate = $this->estimatedRows();

            if ($estimate !== null && $estimate > $limit) {
                return [$estimate, false];
            }
        }

        $capped = (int) $this->connection()
            ->query()
            ->fromSub((clone $query)->select('id')->limit($limit + 1), 'capped')
            ->count();

        return $capped > $limit ? [$limit, false] : [$capped, true];
    }

    /**
     * Linhas da tabela pelas estatísticas do banco (null = sem estatística).
     * PostgreSQL: soma as partições (tabela particionada por monitoring:partition).
     */
    public function estimatedRows(): ?int
    {
        try {
            $connection = $this->connection();
            $table = $connection->getTablePrefix() . $this->table;

            $value = match ($this->driver()) {
                // Particionada (relkind 'p'): soma as partições. A própria mãe
                // também recebe o total no ANALYZE (PG 14+) — somar as duas
                // contaria em dobro.
                'pgsql' => $connection->selectOne(
                    "SELECT (CASE WHEN p.relkind = 'p'
                                  THEN (SELECT SUM(GREATEST(c.reltuples, 0)) FROM pg_inherits i
                                        JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = p.oid)
                                  ELSE GREATEST(p.reltuples, 0) END)::bigint AS n
                     FROM pg_class p WHERE p.oid = to_regclass(?)",
                    [$table]
                )?->n,
                'mysql' => $connection->selectOne(
                    'SELECT TABLE_ROWS AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    [$table]
                )?->n,
                default => null,
            };

            return $value === null ? null : (int) $value;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Data Y-m-d do request; inválida vira null (filtro ignorado, sem 500). */
    private function parseDay(mixed $value): ?Carbon
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Query paginada para exportação (sem expansão de batch).
     */
    public function queryForExport(array $filters = []): \Illuminate\Database\Query\Builder
    {
        $q = $this->query();

        if (!empty($filters['type'])) {
            $this->scopeType($q, $filters['type']);
        }

        if (!empty($filters['user_id'])) {
            $this->scopeTagKey($q, 'user_id', $filters['user_id']);
        }

        if (!empty($filters['batch_id'])) {
            $this->scopeBatch($q, $filters['batch_id']);
        }

        // from/to são dias (Y-m-d): o dia de `to` entra inteiro. Antes,
        // Carbon::parse('2025-01-31') = 00:00 e o último dia ficava de fora.
        $from = $this->parseDay($filters['from'] ?? null);
        $to = $this->parseDay($filters['to'] ?? null);

        if ($from) {
            $this->scopeDateRange($q, $from->startOfDay(), $to?->endOfDay());
        } elseif ($to) {
            $q->where('created_at', '<=', $to->endOfDay()->toDateTimeString());
        }

        if (!empty($filters['tags']) && is_array($filters['tags'])) {
            $this->scopeTags($q, $filters['tags']);
        }

        return $this->scopeLatestFirst($q);
    }
}
