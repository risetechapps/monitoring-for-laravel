<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tabela `monitoring` particionada por dia (PostgreSQL).
 *
 * Por quê: a retenção apagava com DELETE. Num PostgreSQL o espaço de linha
 * apagada não volta ao disco (só VACUUM FULL, que trava a tabela inteira) e a
 * tabela ficava com dezenas de GB de bloat. Particionada por dia:
 *
 *  - partição que esvaziou (tudo passou da retenção) → DROP: instantâneo e o
 *    espaço volta ao disco na hora;
 *  - partição antiga com sobra (ex.: exceções de 90 dias numa partição cujos
 *    eventos de 7 dias foram apagados) → VACUUM FULL só dela: ninguém mais
 *    grava ali, e o lock é só daquele dia;
 *  - colunas JSON em jsonb (consulta e GIN sem cast).
 *
 * migrate() converte a tabela existente sem parar a aplicação: um trigger
 * espelha na nova o que a aplicação grava, a cópia em lotes traz o que já
 * existia, e no fim a escrita fica travada só pela troca de nomes. A antiga
 * fica como `monitoring_legacy_*` (apagar é decisão de quem roda — ver
 * monitoring:partition --drop-legacy).
 *
 * Particionada, a PK passa a ser (id, created_at) e o uuid único (uuid,
 * created_at): o PostgreSQL exige a chave de partição em toda restrição única.
 * O insertOrIgnore do flush e do spool continua idempotente — a entrada
 * regravada traz o mesmo created_at.
 */
class PartitionService
{
    public const string TABLE = 'monitoring';

    /** Trigger (e função) que espelha a antiga na nova durante a conversão. */
    private const string SYNC_TRIGGER = 'monitoring_partition_sync';

    /** Espera máxima por lock em cada tentativa de DDL na tabela em uso. */
    private const int LOCK_TIMEOUT_MS = 2000;

    /** Colunas JSON convertidas para jsonb. */
    private const array JSON_COLUMNS = ['content', 'tags', 'user', 'device'];

    public function __construct(private readonly ?string $connectionName = null)
    {
    }

    public function db(): Connection
    {
        return DB::connection($this->connectionName
            ?? (string) config('monitoring.drivers.database.connection', config('database.default')));
    }

    public function isSupported(): bool
    {
        return $this->db()->getDriverName() === 'pgsql';
    }

    public function isPartitioned(string $table = self::TABLE): bool
    {
        if (!$this->isSupported()) {
            return false;
        }

        $row = $this->db()->selectOne('SELECT relkind FROM pg_class WHERE oid = to_regclass(?)', [$table]);

        return ($row->relkind ?? null) === 'p';
    }

    // ---------------------------------------------------------------
    // Manutenção (agendada)
    // ---------------------------------------------------------------

    /**
     * Cria as partições de hoje até +$daysAhead, apaga as passadas que estão
     * vazias e devolve o espaço das passadas com muita linha morta.
     *
     * @return array{created: array<int, string>, dropped: array<int, string>, vacuumed: array<int, string>}
     */
    public function maintain(int $daysAhead = 7, bool $vacuumFull = true, int $minDeadTuples = 10000): array
    {
        $stats = ['created' => [], 'dropped' => [], 'vacuumed' => []];

        if (!$this->isPartitioned()) {
            return $stats;
        }

        // Conversão que morreu logo depois da troca deixa partições com o nome
        // provisório — e ensurePartitions criaria outra para o mesmo dia.
        $this->renamePartitions(self::TABLE . '_partitioned', self::TABLE, fn (string $message) => null);

        $stats['created'] = $this->ensurePartitions(self::TABLE, Carbon::today(), Carbon::today()->addDays(max(1, $daysAhead)));

        $today = Carbon::today()->format('Ymd');

        foreach ($this->partitions() as $partition) {
            // Só partição de dia que já passou: a de hoje e as futuras recebem escrita.
            if (!preg_match('/_p(\d{8})$/', $partition, $m) || $m[1] >= $today) {
                continue;
            }

            if (!$this->db()->table($partition)->limit(1)->exists()) {
                $this->db()->statement('DROP TABLE IF EXISTS ' . $this->quote($partition));
                $stats['dropped'][] = $partition;
                continue;
            }

            if ($vacuumFull && $this->deadTuples($partition) >= $minDeadTuples) {
                // Fora de transação (VACUUM não roda dentro de uma).
                $this->db()->statement('VACUUM (FULL, ANALYZE) ' . $this->quote($partition));
                $stats['vacuumed'][] = $partition;
            }
        }

        return $stats;
    }

    /**
     * Partições diárias [from, to] (inclusive). Já existentes são mantidas.
     *
     * @return array<int, string> nomes criados
     */
    public function ensurePartitions(string $table, Carbon $from, Carbon $to): array
    {
        $created = [];

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $name = $table . '_p' . $day->format('Ymd');

            if ($this->db()->selectOne('SELECT to_regclass(?) AS oid', [$name])->oid !== null) {
                continue;
            }

            $this->db()->statement(sprintf(
                "CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')",
                $this->quote($name),
                $this->quote($table),
                $day->format('Y-m-d'),
                $day->copy()->addDay()->format('Y-m-d')
            ));

            $created[] = $name;
        }

        return $created;
    }

    /** @return array<int, string> partições da tabela, em ordem */
    public function partitions(string $table = self::TABLE): array
    {
        return array_map(fn ($row) => (string) $row->name, $this->db()->select(
            'SELECT c.relname AS name FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
             WHERE i.inhparent = to_regclass(?) ORDER BY c.relname',
            [$table]
        ));
    }

    private function deadTuples(string $table): int
    {
        return (int) ($this->db()->selectOne(
            'SELECT n_dead_tup AS n FROM pg_stat_user_tables WHERE relid = to_regclass(?)',
            [$table]
        )->n ?? 0);
    }

    // ---------------------------------------------------------------
    // Conversão da tabela existente
    // ---------------------------------------------------------------

    /**
     * Converte `monitoring` numa tabela particionada por dia.
     *
     * @param int $days        só copia o que tem até $days dias (o resto passaria da retenção)
     * @param int $batchSize   linhas por INSERT ... SELECT
     * @param callable|null $progress fn(string $message)
     * @return array{copied: int, skipped: int, legacy: string, partitions: int}
     */
    public function migrate(int $days, int $batchSize = 5000, ?callable $progress = null): array
    {
        if (!$this->isSupported()) {
            throw new \RuntimeException('Particionamento só no PostgreSQL.');
        }

        if ($this->isPartitioned()) {
            throw new \RuntimeException('A tabela monitoring já é particionada.');
        }

        $say = $progress ?? fn (string $message) => null;
        $new = self::TABLE . '_partitioned';
        $legacy = self::TABLE . '_legacy_' . Carbon::now()->format('Ymd_His');
        $cutoff = Carbon::today()->subDays(max(1, $days));

        // Sobra de uma conversão interrompida (processo morto antes do catch).
        $this->withShortLock('remover o trigger antigo', $say, fn () => $this->dropSyncTrigger());
        $this->db()->statement('DROP TABLE IF EXISTS ' . $this->quote($new) . ' CASCADE');
        $this->createPartitionedTable($new);
        $partitions = $this->ensurePartitions($new, $cutoff, Carbon::today()->addDays(7));
        $this->db()->statement(sprintf('CREATE TABLE %s PARTITION OF %s DEFAULT', $this->quote($new . '_pdefault'), $this->quote($new)));
        $say(sprintf('Tabela %s criada com %d partições diárias (desde %s).', $new, count($partitions), $cutoff->toDateString()));

        try {
            // 1. Sem autovacuum na antiga até a troca: ele segura um lock que
            //    faria o CREATE TRIGGER e a troca esperarem — e cada escrita da
            //    aplicação esperaria na fila atrás deles. (Este ALTER não trava
            //    escrita; se houver um autovacuum rodando, espera ele sair.)
            $this->setAutovacuum(self::TABLE, false);

            // 2. Trigger na antiga: daqui em diante todo INSERT/UPDATE/DELETE
            //    nela é repetido na nova. Criar o trigger espera os INSERTs em
            //    andamento terminarem, então a cópia enxerga tudo que veio antes.
            $this->withShortLock('criar o trigger', $say, fn () => $this->createSyncTrigger($new, $cutoff));
            $triggerAt = Carbon::now();

            // 3. Cópia do que já existia, com a aplicação gravando normalmente.
            //    Até o trigger (+1h de folga para relógio): o que chega depois
            //    já veio por ele — sem o limite a cópia perseguiria os ids
            //    novos (uuid v7 é crescente) enquanto houvesse escrita.
            [$copied, $skipped] = $this->copy(self::TABLE, $new, $cutoff, $batchSize, $say, $triggerAt->copy()->addHour());

            // 4. UPDATE que correu junto com um lote da cópia (o trigger não
            //    achou a linha e o lote levou a versão anterior). Só exceções
            //    mudam depois de gravadas (resolver/reabrir). Fora do lock:
            //    com a cópia terminada, o trigger já cobre o que vier.
            $this->db()->statement(sprintf(
                "UPDATE %1\$s n SET resolved_at = o.resolved_at, resolved_by = o.resolved_by
                 FROM %2\$s o WHERE n.type = 'exception' AND o.type = 'exception'
                 AND o.id = n.id AND o.created_at = n.created_at
                 AND (o.resolved_at IS DISTINCT FROM n.resolved_at OR o.resolved_by IS DISTINCT FROM n.resolved_by)",
                $this->quote($new),
                $this->quote(self::TABLE)
            ));

            // 5. Trava só a ESCRITA (leitura segue) pelo tempo da troca de
            //    nomes — não depende do volume nem do ritmo de escrita.
            $say('Trocando as tabelas (escrita travada)...');
            $swapStart = Carbon::now();
            $this->withShortLock('trocar as tabelas', $say, function () use ($new, $legacy) {
                $this->db()->statement('LOCK TABLE ' . $this->quote(self::TABLE) . ' IN EXCLUSIVE MODE');
                $this->dropSyncTrigger();
                $this->db()->statement(sprintf('ALTER TABLE %s RENAME TO %s', $this->quote(self::TABLE), $this->quote($legacy)));
                $this->db()->statement(sprintf('ALTER TABLE %s RENAME TO %s', $this->quote($new), $this->quote(self::TABLE)));
            });
            $say(sprintf('Troca feita em %.1fs.', $swapStart->diffInMilliseconds(Carbon::now()) / 1000));
        } catch (\Throwable $exception) {
            $this->undo($say);

            throw $exception;
        }

        // monitoring_partitioned_pYYYYMMDD → monitoring_pYYYYMMDD (nome que a
        // manutenção procura). Fora da troca: cada rename pede lock forte na
        // partição, e a de hoje, recebendo escrita, pode estar em autovacuum.
        $this->renamePartitions($new, self::TABLE, $say);

        // 6. Garantia: INSERT que esperava o lock com a antiga já resolvida
        //    pelo nome. (O PostgreSQL refaz a busca depois do lock, então em
        //    geral não vem nada.)
        $margin = max(900, (int) config('monitoring.batch_max_age_seconds', 300) * 2);
        [$c, $s] = $this->copy($legacy, self::TABLE, $swapStart->copy()->subSeconds($margin), $batchSize, $say);
        $copied += $c;
        $skipped += $s;

        $say("Pronto. Tabela antiga mantida como {$legacy}.");

        return ['copied' => $copied, 'skipped' => $skipped, 'legacy' => $legacy, 'partitions' => count($partitions)];
    }

    /**
     * Trigger AFTER na antiga que repete cada INSERT/UPDATE/DELETE na nova.
     * Nunca derruba a escrita da aplicação: erro na nova é engolido (antes de
     * desistir, tira o \u0000 que o jsonb recusa).
     */
    private function createSyncTrigger(string $new, Carbon $cutoff): void
    {
        $q = fn (string $name) => $this->quote($name);
        $columns = $this->columns($new);
        $json = $this->jsonColumns($new);

        $value = fn (string $c, bool $sanitize) => match (true) {
            !in_array($c, $json, true) => 'NEW.' . $q($c),
            $sanitize => 'replace(NEW.' . $q($c) . "::text, '\\u0000', '')::jsonb",
            default => 'NEW.' . $q($c) . '::jsonb',
        };
        $insert = fn (bool $sanitize) => sprintf(
            'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT DO NOTHING;',
            $q($new),
            implode(', ', array_map($q, $columns)),
            implode(', ', array_map(fn ($c) => $value($c, $sanitize), $columns))
        );
        $set = implode(', ', array_map(
            fn ($c) => $q($c) . ' = ' . $value($c, false),
            array_diff($columns, ['id', 'created_at'])
        ));
        $function = $q(self::SYNC_TRIGGER);
        $since = $cutoff->toDateTimeString();

        $this->db()->unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql AS \$sync\$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.created_at IS NULL OR NEW.created_at < '{$since}' THEN
                        RETURN NULL;
                    END IF;
                    BEGIN
                        {$insert(false)}
                    EXCEPTION WHEN others THEN
                        BEGIN
                            {$insert(true)}
                        EXCEPTION WHEN others THEN NULL;
                        END;
                    END;
                ELSIF TG_OP = 'UPDATE' THEN
                    BEGIN
                        UPDATE {$q($new)} SET {$set} WHERE id = NEW.id AND created_at = NEW.created_at;
                    EXCEPTION WHEN others THEN NULL;
                    END;
                ELSE
                    BEGIN
                        DELETE FROM {$q($new)} WHERE id = OLD.id AND created_at = OLD.created_at;
                    EXCEPTION WHEN others THEN NULL;
                    END;
                END IF;
                RETURN NULL;
            END
            \$sync\$;

            CREATE TRIGGER {$function} AFTER INSERT OR UPDATE OR DELETE ON {$q(self::TABLE)}
                FOR EACH ROW EXECUTE FUNCTION {$function}();
            SQL);
    }

    private function dropSyncTrigger(): void
    {
        // DROP TRIGGER pede lock forte mesmo sem o trigger: só se existir.
        if ($this->db()->table('pg_trigger')->where('tgname', self::SYNC_TRIGGER)->exists()) {
            $this->db()->statement(sprintf('DROP TRIGGER IF EXISTS %s ON %s', $this->quote(self::SYNC_TRIGGER), $this->quote(self::TABLE)));
        }

        $this->db()->statement(sprintf('DROP FUNCTION IF EXISTS %s()', $this->quote(self::SYNC_TRIGGER)));
    }

    /**
     * Sobra de uma conversão interrompida (processo morto no meio): o trigger
     * continua espelhando cada escrita na monitoring_partitioned.
     */
    public function interrupted(): bool
    {
        return $this->isSupported() && (
            $this->db()->table('pg_trigger')->where('tgname', self::SYNC_TRIGGER)->exists()
            || $this->db()->selectOne('SELECT to_regclass(?) AS oid', [self::TABLE . '_partitioned'])->oid !== null
        );
    }

    /** Desfaz a sobra de uma conversão interrompida. A `monitoring` não é tocada. */
    public function abort(): void
    {
        $this->undo(fn (string $message) => null);
        $this->db()->statement('DROP TABLE IF EXISTS ' . $this->quote(self::TABLE . '_partitioned') . ' CASCADE');
    }

    /** Antiga de volta ao normal: sem trigger e com autovacuum. */
    private function undo(callable $say): void
    {
        $this->withShortLock('remover o trigger', $say, fn () => $this->dropSyncTrigger());

        if (!$this->isPartitioned()) {
            $this->setAutovacuum(self::TABLE, true);
        }
    }

    /**
     * DDL que precisa de lock forte na tabela em uso. Um pedido de lock na
     * fila segura toda escrita que chega depois dele — então, se algo segura
     * a tabela (consulta longa, autovacuum), desiste após LOCK_TIMEOUT_MS e
     * tenta de novo, em vez de deixar a aplicação parada atrás dele.
     */
    private function withShortLock(string $what, callable $say, callable $callback, int $attempts = 30): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->db()->transaction(function () use ($callback) {
                    $this->db()->statement(sprintf("SET LOCAL lock_timeout = '%dms'", self::LOCK_TIMEOUT_MS));
                    $callback();
                });

                return;
            } catch (QueryException $exception) {
                // 55P03: lock_not_available.
                if ((string) $exception->getCode() !== '55P03' || $attempt >= $attempts) {
                    throw $exception;
                }

                $say(sprintf('  Tabela ocupada ao %s; tentativa %d de %d em 2s...', $what, $attempt + 1, $attempts));
                sleep(2);
            }
        }
    }

    private function setAutovacuum(string $table, bool $enabled): void
    {
        $this->db()->statement(sprintf(
            $enabled
                ? 'ALTER TABLE %s RESET (autovacuum_enabled, toast.autovacuum_enabled)'
                : 'ALTER TABLE %s SET (autovacuum_enabled = false, toast.autovacuum_enabled = false)',
            $this->quote($table)
        ));
    }

    /** Tabelas `monitoring_legacy_*` deixadas por migrate(). */
    public function legacyTables(): array
    {
        return array_map(fn ($row) => (string) $row->name, $this->db()->select(
            "SELECT tablename AS name FROM pg_tables WHERE schemaname = current_schema() AND tablename LIKE 'monitoring\\_legacy\\_%' ORDER BY tablename"
        ));
    }

    public function dropLegacy(string $table): void
    {
        if (!str_starts_with($table, self::TABLE . '_legacy_')) {
            throw new \InvalidArgumentException("{$table} não é uma tabela legacy do monitoring.");
        }

        $this->db()->statement('DROP TABLE IF EXISTS ' . $this->quote($table));
    }

    /** Estrutura da antiga (LIKE), JSON em jsonb, restrições com created_at. */
    private function createPartitionedTable(string $new): void
    {
        $db = $this->db();
        $q = fn (string $name) => $this->quote($name);

        $db->statement(sprintf('CREATE TABLE %s (LIKE %s INCLUDING DEFAULTS) PARTITION BY RANGE (created_at)', $q($new), $q(self::TABLE)));

        foreach ($this->jsonColumns(self::TABLE) as $column) {
            $db->statement(sprintf('ALTER TABLE %s ALTER COLUMN %2$s TYPE jsonb USING %2$s::jsonb', $q($new), $q($column)));
        }

        $db->statement(sprintf('ALTER TABLE %s ALTER COLUMN created_at SET NOT NULL', $q($new)));
        $db->statement(sprintf('ALTER TABLE %s ADD PRIMARY KEY (id, created_at)', $q($new)));
        $db->statement(sprintf('CREATE UNIQUE INDEX %s ON %s (uuid, created_at)', $q($new . '_uuid_unique'), $q($new)));
        $db->statement(sprintf('CREATE INDEX %s ON %s (created_at)', $q($new . '_created_at_index'), $q($new)));
        $db->statement(sprintf('CREATE INDEX %s ON %s (batch_id)', $q($new . '_batch_id_index'), $q($new)));
        $db->statement(sprintf('CREATE INDEX %s ON %s (type, created_at)', $q($new . '_type_created_at_idx'), $q($new)));
        $db->statement(sprintf('CREATE INDEX %s ON %s (resolved_at)', $q($new . '_resolved_at_index'), $q($new)));
        // Mesma expressão das consultas (tags::jsonb @> ...): com a coluna já
        // jsonb o cast é no-op e o índice casa igual.
        $db->statement(sprintf('CREATE INDEX %s ON %s USING GIN ((tags::jsonb))', $q($new . '_tags_gin_idx'), $q($new)));

        // Busca textual (ILIKE em content::text): só se a antiga tinha o índice.
        if ($this->hasIndex(self::TABLE, 'monitoring_content_trgm_idx')) {
            $db->statement(sprintf('CREATE INDEX %s ON %s USING GIN ((content::text) gin_trgm_ops)', $q($new . '_content_trgm_idx'), $q($new)));
        }
    }

    /**
     * Copia linhas com created_at >= $since (e <= $until), em lotes por id.
     * Lote que falha (ex.: \u0000, aceito no json e recusado no jsonb) é
     * refeito linha a linha; a linha que ainda falha é pulada e contada.
     *
     * @return array{0: int, 1: int} [copiadas, puladas]
     */
    private function copy(string $from, string $to, Carbon $since, int $batchSize, callable $say, ?Carbon $until = null): array
    {
        $afterId = null;
        $columns = $this->columns($to);
        $json = $this->jsonColumns($to);

        $list = implode(', ', array_map(fn ($c) => $this->quote($c), $columns));
        $select = implode(', ', array_map(
            fn ($c) => in_array($c, $json, true) ? $this->quote($c) . '::jsonb' : $this->quote($c),
            $columns
        ));
        $sanitized = implode(', ', array_map(
            fn ($c) => in_array($c, $json, true) ? 'replace(' . $this->quote($c) . "::text, '\\u0000', '')::jsonb" : $this->quote($c),
            $columns
        ));

        $insert = fn (string $selectList, string $where) => sprintf(
            'INSERT INTO %s (%s) SELECT %s FROM %s WHERE %s ON CONFLICT DO NOTHING',
            $this->quote($to), $list, $selectList, $this->quote($from), $where
        );

        $copied = $skipped = 0;

        while (true) {
            $ids = $this->db()->table($from)
                ->where('created_at', '>=', $since->toDateTimeString())
                ->when($until !== null, fn ($query) => $query->where('created_at', '<=', $until?->toDateTimeString()))
                ->when($afterId !== null, fn ($query) => $query->where('id', '>', $afterId))
                ->orderBy('id')
                ->limit(max(1, $batchSize))
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();

            if ($ids === []) {
                break;
            }

            $placeholders = implode(', ', array_fill(0, count($ids), '?'));

            try {
                $copied += $this->db()->affectingStatement($insert($select, "id IN ({$placeholders})"), $ids);
            } catch (\Throwable) {
                foreach ($ids as $id) {
                    try {
                        $copied += $this->db()->affectingStatement($insert($sanitized, 'id = ?'), [$id]);
                    } catch (\Throwable) {
                        $skipped++;
                    }
                }
            }

            $afterId = end($ids);
            $say(sprintf('  %s → %s: %d linhas copiadas (último id %s)', $from, $to, $copied, $afterId));
        }

        return [$copied, $skipped];
    }

    private function renamePartitions(string $from, string $to, callable $say): void
    {
        foreach ($this->partitions($to) as $partition) {
            if (str_starts_with($partition, $from . '_p')) {
                $this->withShortLock("renomear {$partition}", $say, fn () => $this->db()->statement(sprintf(
                    'ALTER TABLE %s RENAME TO %s',
                    $this->quote($partition),
                    $this->quote($to . substr($partition, strlen($from)))
                )));
            }
        }
    }

    /** @return array<int, string> */
    private function columns(string $table): array
    {
        return array_map(fn ($row) => (string) $row->name, $this->db()->select(
            'SELECT column_name AS name FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? AND is_generated = ? ORDER BY ordinal_position',
            [$table, 'NEVER']
        ));
    }

    /** @return array<int, string> colunas JSON que existem na tabela */
    private function jsonColumns(string $table): array
    {
        return array_values(array_intersect(self::JSON_COLUMNS, $this->columns($table)));
    }

    private function hasIndex(string $table, string $index): bool
    {
        return $this->db()->table('pg_indexes')
            ->where('schemaname', $this->db()->selectOne('SELECT current_schema() AS s')->s)
            ->where('tablename', $table)
            ->where('indexname', $index)
            ->exists();
    }

    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
