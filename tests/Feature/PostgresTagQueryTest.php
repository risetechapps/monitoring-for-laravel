<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Facades\DB;
use RiseTechApps\Monitoring\Services\MonitoringQueryService;
use RiseTechApps\Monitoring\Tests\Concerns\QueryDialectTests;
use RiseTechApps\Monitoring\Tests\Concerns\UsesPostgresDatabase;
use RiseTechApps\Monitoring\Tests\TestCase;

/**
 * PostgreSQL real (banco próprio, criado e apagado pelo teste): as consultas de
 * QueryDialectTests, a busca por tags pelo índice GIN e a migration que remove
 * os índices sem uso.
 */
class PostgresTagQueryTest extends TestCase
{
    use QueryDialectTests;
    use UsesPostgresDatabase;

    public function test_unused_tag_indexes_are_dropped_and_the_gin_index_stays(): void
    {
        $indexes = DB::connection('monitoring_pg')->table('pg_indexes')->where('tablename', 'monitoring')->pluck('indexname')->all();

        $this->assertContains('monitoring_tags_gin_idx', $indexes);
        $this->assertNotContains('monitoring_tags_user_id_idx', $indexes);
        $this->assertNotContains('monitoring_tags_trgm_idx', $indexes);
    }

    public function test_tag_filter_uses_the_gin_index(): void
    {
        $this->row(['user_id' => 'abc-123']);

        $service = new MonitoringQueryService('monitoring_pg');
        $query = $service->scopeTags(DB::connection('monitoring_pg')->table('monitoring'), ['user_id' => 'abc-123']);

        $connection = DB::connection('monitoring_pg');
        $connection->statement('SET enable_seqscan = off');

        $plan = collect($connection->select('EXPLAIN ' . $query->toSql(), $query->getBindings()))
            ->map(fn ($row) => (array) $row)->flatten()->implode("\n");

        $this->assertStringContainsString('monitoring_tags_gin_idx', $plan);
    }
}
