<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Watchers;

/**
 * Quanto o monitoring ocupa e quem gera o volume — para o monitoring:stats e
 * os avisos do monitoring:diagnose.
 *
 * Nada aqui faz COUNT(*) na tabela inteira (32 GB em produção levava minutos):
 * total vem da estimativa do banco, e contagem/tamanho por tipo só numa janela
 * recente (índice de created_at), salvo pedido explícito.
 */
class StatsService
{
    private const string TABLE = 'monitoring';

    private readonly string $connection;

    public function __construct(?string $connection = null)
    {
        $this->connection = $connection
            ?? (string) config('monitoring.drivers.database.connection', config('database.default'));
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection($this->connection);
    }

    private function driver(): string
    {
        return $this->db()->getDriverName();
    }

    /**
     * Tamanho da tabela em bytes (total, dados, índices). null no SQLite.
     *
     * @return array{total: int, data: int, indexes: int}|null
     */
    public function tableSize(): ?array
    {
        return match ($this->driver()) {
            'pgsql' => (function () {
                $row = $this->db()->selectOne(
                    'SELECT pg_total_relation_size(c.oid) AS total, pg_relation_size(c.oid) AS data, pg_indexes_size(c.oid) AS indexes
                     FROM pg_class c WHERE c.oid = to_regclass(?)',
                    [$this->qualified()]
                );

                return $row ? ['total' => (int) $row->total, 'data' => (int) $row->data, 'indexes' => (int) $row->indexes] : null;
            })(),
            'mysql', 'mariadb' => (function () {
                $row = $this->db()->selectOne(
                    'SELECT data_length AS data, index_length AS indexes FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                    [$this->prefixed()]
                );

                return $row ? ['total' => (int) $row->data + (int) $row->indexes, 'data' => (int) $row->data, 'indexes' => (int) $row->indexes] : null;
            })(),
            default => null,
        };
    }

    /** Linhas na tabela: estimativa do banco (pgsql/mysql), contagem no SQLite. */
    public function estimatedRows(): int
    {
        return match ($this->driver()) {
            'pgsql' => (int) ($this->db()->selectOne(
                'SELECT GREATEST(reltuples, 0)::bigint AS n FROM pg_class WHERE oid = to_regclass(?)',
                [$this->qualified()]
            )->n ?? 0),
            'mysql', 'mariadb' => (int) ($this->db()->selectOne(
                'SELECT table_rows AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$this->prefixed()]
            )->n ?? 0),
            default => $this->db()->table(self::TABLE)->count(),
        };
    }

    /**
     * Linhas e bytes de content/user/device por tipo, nos últimos $days dias
     * (null = tabela inteira — lento em tabela grande).
     *
     * @return array<int, array{type: string, rows: int, content_bytes: int, context_bytes: int}>
     */
    public function byType(?int $days = 1): array
    {
        [$content, $context] = match ($this->driver()) {
            'pgsql' => ['pg_column_size(content)', 'COALESCE(pg_column_size("user"), 0) + COALESCE(pg_column_size(device), 0)'],
            'mysql', 'mariadb' => ['LENGTH(content)', 'COALESCE(LENGTH(`user`), 0) + COALESCE(LENGTH(device), 0)'],
            default => ['LENGTH(content)', 'COALESCE(LENGTH("user"), 0) + COALESCE(LENGTH(device), 0)'],
        };

        $query = $this->db()->table(self::TABLE)
            ->selectRaw("type, COUNT(*) AS rows_count, COALESCE(SUM({$content}), 0) AS content_bytes, COALESCE(SUM({$context}), 0) AS context_bytes")
            ->groupBy('type')
            ->orderByRaw('COALESCE(SUM(' . $content . '), 0) DESC');

        if ($days !== null) {
            $query->where('created_at', '>=', Carbon::now()->subDays(max(1, $days))->toDateTimeString());
        }

        return $query->get()->map(fn ($row) => [
            'type' => (string) $row->type,
            'rows' => (int) $row->rows_count,
            'content_bytes' => (int) $row->content_bytes,
            'context_bytes' => (int) $row->context_bytes,
        ])->all();
    }

    /**
     * Linhas por dia (e por tipo) nos últimos $days dias.
     *
     * @return array<string, array<string, int>> Y-m-d => type => linhas
     */
    public function perDay(int $days = 7): array
    {
        $day = match ($this->driver()) {
            'pgsql' => 'CAST(created_at AS date)',
            'mysql', 'mariadb' => 'DATE(created_at)',
            default => 'date(created_at)',
        };

        $result = [];

        $this->db()->table(self::TABLE)
            ->selectRaw("{$day} AS day, type, COUNT(*) AS rows_count")
            ->where('created_at', '>=', Carbon::now()->subDays(max(1, $days))->startOfDay()->toDateTimeString())
            ->groupByRaw("{$day}, type")
            ->get()
            ->each(function ($row) use (&$result) {
                $result[substr((string) $row->day, 0, 10)][(string) $row->type] = (int) $row->rows_count;
            });

        krsort($result);

        // GROUP BY não garante ordem (PostgreSQL): tipos em ordem alfabética.
        foreach ($result as &$types) {
            ksort($types);
        }
        unset($types);

        return $result;
    }

    /**
     * Índices da tabela com tamanho e uso (só PostgreSQL: pg_stat_user_indexes).
     * idx_scan = 0 desde o último reset de estatísticas → candidato a remover.
     *
     * @return array<int, array{name: string, bytes: int, scans: int}>
     */
    public function indexes(): array
    {
        if ($this->driver() !== 'pgsql') {
            return [];
        }

        return array_map(fn ($row) => [
            'name' => (string) $row->name,
            'bytes' => (int) $row->bytes,
            'scans' => (int) $row->scans,
        ], $this->db()->select(
            'SELECT s.indexrelname AS name, pg_relation_size(s.indexrelid) AS bytes, s.idx_scan AS scans
             FROM pg_stat_user_indexes s WHERE s.relid = to_regclass(?) ORDER BY pg_relation_size(s.indexrelid) DESC',
            [$this->qualified()]
        ));
    }

    /**
     * Watchers ligados que geram volume alto — o que encheu a tabela em
     * produção (config publicado antigo religando event/cache/gate).
     *
     * @return array<int, string> avisos legíveis
     */
    public function highVolumeWarnings(): array
    {
        $active = Monitoring::activeWatchers();
        $warnings = [];

        if (isset($active[Watchers\EventWatcher::class])) {
            $options = $active[Watchers\EventWatcher::class];
            $warnings[] = 'EventWatcher ligado (MONITORING_WATCH_EVENTS): grava evento da aplicação por linha.'
                . (($options['ignore_without_listeners'] ?? true) ? '' : ' ignore_without_listeners=false: grava TODO evento disparado.')
                . ((int) ($options['max_per_batch'] ?? 100) <= 0 ? ' max_per_batch=0: sem teto por request.' : '');
        }

        if (isset($active[Watchers\QueryWatcher::class])) {
            $threshold = (int) ($active[Watchers\QueryWatcher::class]['slow_query_threshold_ms'] ?? 500);
            $warnings[] = "QueryWatcher ligado (MONITORING_WATCH_QUERIES): uma linha por query acima de {$threshold}ms.";
        }

        if (isset($active[Watchers\CacheWatcher::class]) && ($active[Watchers\CacheWatcher::class]['mode'] ?? 'counters') === 'entries') {
            $warnings[] = 'CacheWatcher em mode=entries: uma linha por operação de cache. Use mode=counters.';
        }

        if (isset($active[Watchers\GateWatcher::class]) && ($active[Watchers\GateWatcher::class]['mode'] ?? 'counters') === 'entries') {
            $warnings[] = 'GateWatcher em mode=entries: uma linha por checagem de permissão. Use mode=counters.';
        }

        if (!config('monitoring.dedupe_batch_context', true)) {
            $warnings[] = 'dedupe_batch_context=false: user e device repetidos em toda linha.';
        }

        if ((int) config('monitoring.exceptions.dedupe_window_minutes', 1440) <= 0) {
            $warnings[] = 'exceptions.dedupe_window_minutes=0: trace gravado em toda exceção repetida.';
        }

        return $warnings;
    }

    /** Nome com schema e prefixo, para to_regclass(). */
    private function qualified(): string
    {
        $schema = (string) ($this->db()->getConfig('search_path') ?: $this->db()->getConfig('schema') ?: 'public');
        $schema = trim(explode(',', $schema)[0], " \"'");

        return '"' . $schema . '"."' . $this->prefixed() . '"';
    }

    private function prefixed(): string
    {
        return $this->db()->getTablePrefix() . self::TABLE;
    }
}
