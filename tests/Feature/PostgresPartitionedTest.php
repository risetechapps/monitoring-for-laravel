<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Services\MonitoringQueryService;
use RiseTechApps\Monitoring\Services\PartitionService;
use RiseTechApps\Monitoring\Tests\Concerns\QueryDialectTests;
use RiseTechApps\Monitoring\Tests\Concerns\UsesPostgresDatabase;
use RiseTechApps\Monitoring\Tests\TestCase;

/**
 * Tabela convertida por monitoring:partition: as mesmas consultas de
 * QueryDialectTests sobre ela, mais a conversão e a manutenção diária.
 */
class PostgresPartitionedTest extends TestCase
{
    use QueryDialectTests;
    use UsesPostgresDatabase {
        UsesPostgresDatabase::setUp as setUpPostgres;
    }

    /** Linhas gravadas ANTES da conversão (id => created_at). */
    private array $before = [];

    protected function setUp(): void
    {
        $this->setUpPostgres();

        $this->before = [
            $this->legacyRow('log', now()->subDays(2), ['message' => 'anteontem']),
            $this->legacyRow('exception', now()->subDays(5), ['message' => "nul \u{0000} no meio"]),
            $this->legacyRow('event', now()->subDays(400), ['message' => 'fora da retenção']),
        ];

        if (in_array($this->name(), ['test_writes_during_the_copy_are_mirrored_to_the_new_table', 'test_interrupted_conversion_leaves_the_table_intact_and_can_be_aborted', 'test_busy_table_is_retried_instead_of_queueing_writes'], true)) {
            return;
        }

        $this->artisan('monitoring:partition', ['--force' => true, '--days' => 90])->assertSuccessful();

        // As consultas de QueryDialectTests contam linhas: partem da tabela vazia.
        if (!in_array($this->name(), self::USES_ROWS_FROM_BEFORE, true)) {
            DB::connection('monitoring_pg')->table('monitoring')->delete();
        }
    }

    private const array USES_ROWS_FROM_BEFORE = [
        'test_conversion_copies_rows_within_retention_and_keeps_the_legacy_table',
        'test_maintenance_creates_ahead_and_drops_emptied_partitions',
    ];

    private function partitions(): PartitionService
    {
        return new PartitionService('monitoring_pg');
    }

    private function legacyRow(string $type, Carbon $at, array $content): string
    {
        $id = (string) Str::orderedUuid();

        DB::connection('monitoring_pg')->table('monitoring')->insert([
            'id' => $id,
            'uuid' => (string) Str::uuid(),
            'batch_id' => (string) Str::uuid(),
            'type' => $type,
            'content' => json_encode($content),
            'tags' => '{}',
            'created_at' => $at->toDateTimeString(),
        ]);

        return $id;
    }

    public function test_conversion_copies_rows_within_retention_and_keeps_the_legacy_table(): void
    {
        $this->assertTrue($this->partitions()->isPartitioned());

        $ids = DB::connection('monitoring_pg')->table('monitoring')->pluck('id')->all();
        $this->assertContains($this->before[0], $ids);
        $this->assertContains($this->before[1], $ids, 'linha com \\u0000 (recusada pelo jsonb) foi perdida');
        $this->assertNotContains($this->before[2], $ids, 'linha fora da retenção não deveria ser copiada');

        $legacy = $this->partitions()->legacyTables();
        $this->assertCount(1, $legacy);
        $this->assertSame(3, DB::connection('monitoring_pg')->table($legacy[0])->count());
    }

    public function test_writes_during_the_copy_are_mirrored_to_the_new_table(): void
    {
        $db = DB::connection('monitoring_pg');
        $written = [];
        $batches = 0;

        // O callback de progresso roda entre os lotes da cópia: a "aplicação"
        // grava, resolve e apaga na tabela antiga enquanto ela é copiada.
        $this->partitions()->migrate(90, 1, function () use ($db, &$written, &$batches) {
            if (++$batches !== 2) {
                return;
            }

            $db->table('monitoring')->where('id', $this->before[1])->update(['resolved_at' => now(), 'resolved_by' => 'ana']);
            $db->table('monitoring')->where('id', $this->before[0])->delete();
            $written[] = $this->legacyRow('log', now(), ['message' => 'durante a cópia']);
            $written[] = $this->legacyRow('log', now(), ['message' => "outro \u{0000} nul"]);

            $this->assertSame(2, $db->table('monitoring_partitioned')->whereIn('id', $written)->count(), 'trigger não espelhou o INSERT');
        });

        $this->assertTrue($this->partitions()->isPartitioned());
        $ids = $db->table('monitoring')->pluck('id')->all();
        $this->assertNotContains($this->before[0], $ids, 'DELETE durante a cópia não foi espelhado');
        $this->assertSame('ana', $db->table('monitoring')->where('id', $this->before[1])->value('resolved_by'));
        foreach ($written as $id) {
            $this->assertContains($id, $ids);
        }

        // O trigger sai junto com a troca: a antiga não espelha mais nada.
        $this->assertFalse($db->table('pg_proc')->where('proname', 'monitoring_partition_sync')->exists());
        $this->assertFalse($db->table('pg_trigger')->where('tgname', 'monitoring_partition_sync')->exists());
    }

    public function test_interrupted_conversion_leaves_the_table_intact_and_can_be_aborted(): void
    {
        $db = DB::connection('monitoring_pg');

        try {
            $this->partitions()->migrate(90, 1, fn () => throw new \RuntimeException('caiu no meio'));
            $this->fail('deveria ter propagado a falha');
        } catch (\RuntimeException $exception) {
            $this->assertSame('caiu no meio', $exception->getMessage());
        }

        // A antiga segue sendo a monitoring, sem o trigger (senão cada escrita
        // continuaria duplicada na monitoring_partitioned).
        $this->assertFalse($this->partitions()->isPartitioned());
        $this->assertSame(3, $db->table('monitoring')->count());
        $this->assertFalse($db->table('pg_trigger')->where('tgname', 'monitoring_partition_sync')->exists());

        $reloptions = fn () => (string) $db->selectOne("SELECT reloptions::text AS o FROM pg_class WHERE relname = 'monitoring'")->o;
        $this->assertStringNotContainsString('autovacuum_enabled=false', $reloptions());

        $this->assertTrue($this->partitions()->interrupted());
        $this->artisan('monitoring:partition', ['--abort' => true])->assertSuccessful();
        $this->assertFalse($this->partitions()->interrupted());
        $this->assertSame(3, $db->table('monitoring')->count());
    }

    public function test_busy_table_is_retried_instead_of_queueing_writes(): void
    {
        // Outra conexão com um INSERT aberto: o CREATE TRIGGER não consegue o lock.
        config(['database.connections.monitoring_pg_other' => config('database.connections.monitoring_pg')]);
        $other = DB::connection('monitoring_pg_other');
        $other->beginTransaction();
        $other->table('monitoring')->insert([
            'id' => $id = (string) Str::orderedUuid(), 'uuid' => (string) Str::uuid(), 'batch_id' => (string) Str::uuid(),
            'type' => 'log', 'content' => '{}', 'tags' => '{}', 'created_at' => now()->toDateTimeString(),
        ]);

        $messages = [];
        $this->partitions()->migrate(90, 1000, function (string $message) use ($other, &$messages) {
            $messages[] = $message;

            if (str_contains($message, 'Tabela ocupada') && $other->transactionLevel() > 0) {
                $other->commit();
            }
        });

        $this->assertNotEmpty(array_filter($messages, fn ($m) => str_contains($m, 'Tabela ocupada ao criar o trigger')));
        $this->assertTrue($this->partitions()->isPartitioned());
        $this->assertTrue(DB::connection('monitoring_pg')->table('monitoring')->where('id', $id)->exists());

        // A antiga fica sem autovacuum (vai ser apagada); a nova segue o padrão.
        $options = fn (string $table) => (string) DB::connection('monitoring_pg')->selectOne('SELECT reloptions::text AS o FROM pg_class WHERE relname = ?', [$table])->o;
        $this->assertStringContainsString('autovacuum_enabled=false', $options($this->partitions()->legacyTables()[0]));
        $this->assertStringNotContainsString('autovacuum_enabled=false', $options('monitoring'));
        $other->disconnect();
    }

    public function test_json_columns_are_jsonb_and_constraints_include_created_at(): void
    {
        $types = DB::connection('monitoring_pg')->table('information_schema.columns')
            ->where('table_name', 'monitoring')->whereIn('column_name', ['content', 'tags', 'user', 'device'])
            ->pluck('data_type')->unique()->values()->all();

        $this->assertSame(['jsonb'], $types);

        // Regravar a mesma entrada (flush repetido, spool) continua sem duplicar.
        logglyInfo()->log('uma vez');
        Monitoring::flushAll();
        $row = (array) DB::connection('monitoring_pg')->table('monitoring')->where('type', 'log')->orderByDesc('created_at')->first();
        DB::connection('monitoring_pg')->table('monitoring')->insertOrIgnore([$row]);

        $this->assertSame(1, DB::connection('monitoring_pg')->table('monitoring')->where('uuid', $row['uuid'])->count());
    }

    public function test_row_estimate_sums_the_partitions(): void
    {
        $connection = DB::connection('monitoring_pg');

        foreach ([0, 1, 3] as $daysAgo) {
            $connection->table('monitoring')->insert([
                'id' => (string) Str::orderedUuid(),
                'uuid' => (string) Str::uuid(),
                'batch_id' => (string) Str::uuid(),
                'type' => 'log',
                'content' => '{}',
                'tags' => '{}',
                'created_at' => now()->subDays($daysAgo)->toDateTimeString(),
            ]);
        }

        $connection->statement('ANALYZE monitoring');

        // A tabela-mãe particionada não tem linhas próprias: a soma vem das partições.
        $this->assertSame(3, (new \RiseTechApps\Monitoring\Services\MonitoringQueryService('monitoring_pg'))->estimatedRows());
    }

    public function test_new_entries_land_in_todays_partition(): void
    {
        logglyInfo()->log('depois da conversão');
        Monitoring::flushAll();

        $partition = 'monitoring_p' . now()->format('Ymd');

        $this->assertSame(1, DB::connection('monitoring_pg')->table($partition)->where('type', 'log')->whereDate('created_at', now())->count());
    }

    public function test_maintenance_creates_ahead_and_drops_emptied_partitions(): void
    {
        $twoDaysAgo = 'monitoring_p' . now()->subDays(2)->format('Ymd');
        $this->assertContains($twoDaysAgo, $this->partitions()->partitions());

        // Retenção apagou tudo daquele dia.
        DB::connection('monitoring_pg')->table($twoDaysAgo)->delete();

        $result = $this->partitions()->maintain(10, false);

        $this->assertContains($twoDaysAgo, $result['dropped']);
        $this->assertNotContains($twoDaysAgo, $this->partitions()->partitions());
        $this->assertContains('monitoring_p' . now()->addDays(10)->format('Ymd'), $this->partitions()->partitions());
        // Partição passada com linha (a exceção de 5 dias atrás) fica.
        $fiveDaysAgo = 'monitoring_p' . now()->subDays(5)->format('Ymd');
        $this->assertContains($fiveDaysAgo, $this->partitions()->partitions());

        // ...e com linha morta suficiente, ganha VACUUM FULL (fora de transação).
        $vacuumed = $this->partitions()->maintain(10, true, 0)['vacuumed'];
        $this->assertContains($fiveDaysAgo, $vacuumed);
        $this->assertSame(1, DB::connection('monitoring_pg')->table($fiveDaysAgo)->count());
    }

    public function test_maintenance_finishes_renames_left_by_an_interrupted_conversion(): void
    {
        $today = 'monitoring_p' . now()->format('Ymd');
        DB::connection('monitoring_pg')->statement("ALTER TABLE \"{$today}\" RENAME TO \"monitoring_partitioned_p" . now()->format('Ymd') . '"');

        $this->partitions()->maintain(7, false);

        $this->assertContains($today, $this->partitions()->partitions());
        $this->assertEmpty(array_filter($this->partitions()->partitions(), fn ($p) => str_contains($p, '_partitioned_')));
    }

    public function test_drop_legacy_removes_only_legacy_tables(): void
    {
        $this->artisan('monitoring:partition', ['--drop-legacy' => true, '--force' => true])->assertSuccessful();

        $this->assertSame([], $this->partitions()->legacyTables());
        $this->assertTrue($this->partitions()->isPartitioned());
    }

    public function test_tag_filter_uses_an_index_on_the_partitions(): void
    {
        $this->row(['user_id' => 'abc-123']);

        $query = (new MonitoringQueryService('monitoring_pg'))
            ->scopeTags(DB::connection('monitoring_pg')->table('monitoring'), ['user_id' => 'abc-123']);

        $connection = DB::connection('monitoring_pg');
        $connection->statement('SET enable_seqscan = off');

        $plan = collect($connection->select('EXPLAIN ' . $query->toSql(), $query->getBindings()))
            ->map(fn ($row) => (array) $row)->flatten()->implode("\n");

        $this->assertStringContainsString('Bitmap Index Scan', $plan);
        $this->assertStringContainsString('tags', $plan);
    }
}
