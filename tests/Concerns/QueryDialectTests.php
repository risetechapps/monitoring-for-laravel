<?php

namespace RiseTechApps\Monitoring\Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Repository\MonitoringRepository;
use RiseTechApps\Monitoring\Services\MonitoringQueryService;
use RiseTechApps\Monitoring\Services\Reporting\ReportService;
use RiseTechApps\Monitoring\Services\StatsService;

/**
 * Consultas que dependem do dialeto SQL (JSON, LIKE, agregação numérica).
 *
 * O mesmo conjunto roda em cada banco suportado — PostgreSQL, MySQL e SQLite
 * (ver PostgresTagQueryTest, MysqlQueryTest, SqliteQueryTest): um ramo de
 * dialeto sem teste foi como o MySQL ficou quebrado sem ninguém ver.
 *
 * Requer monitoringConnection() da TestCase.
 */
trait QueryDialectTests
{
    public function test_tag_filter_matches_text_and_numeric_values(): void
    {
        $text = $this->row(['user_id' => 'abc-123']);
        $numeric = $this->row(['user_id' => 42]);
        $this->row(['user_id' => 'outro']);

        $ids = fn (array $tags) => $this->queryService()->scopeTags($this->table(), $tags)->pluck('id')->all();

        $this->assertSame([$text], $ids(['user_id' => 'abc-123']));
        $this->assertSame([$numeric], $ids(['user_id' => '42']));
        $this->assertSame([], $ids(["user_id') OR ('1'='1" => 'x']));
    }

    public function test_paginate_filters_by_any_tag_and_searches_case_insensitive(): void
    {
        $this->row(['origem' => 'loja-a', 'canal' => 'web'], ['message' => 'Falha no PAGAMENTO']);
        $this->row(['origem' => 'loja-b', 'canal' => 'web'], ['message' => 'Falha no pagamento']);
        $this->row(['origem' => 'loja-a', 'canal' => 'app'], ['message' => 'outro']);

        $service = $this->queryService();

        $this->assertSame(1, $service->paginate(['tags' => ['origem' => 'loja-a'], 'search' => 'pagamento'], 50, 1)->total());
        $this->assertSame(2, $service->paginate(['tags' => ['origem' => 'loja-a']], 50, 1)->total());
        $this->assertSame(1, $service->paginate(['tags' => ['origem' => 'loja-a', 'canal' => 'app']], 50, 1)->total());
        // Chave insegura é ignorada (não vira SQL nem filtro).
        $this->assertSame(3, $service->paginate(['tags' => ["x' OR '1'='1" => 'y']], 50, 1)->total());
        $this->assertSame(2, $service->paginate(['search' => 'pagamento'], 50, 1)->total());
        $this->assertSame(2, $service->paginate(['search' => 'PaGaMeNtO'], 50, 1)->total());
        // Curinga do LIKE é texto: nenhuma mensagem tem "%" literal.
        $this->assertSame(0, $service->paginate(['search' => '%pagamento'], 50, 1)->total());
    }

    public function test_search_treats_wildcards_and_backslash_as_text(): void
    {
        $this->row([], ['message' => 'desconto de 10% aplicado']);
        $this->row([], ['message' => 'desconto de 100 aplicado']);
        $this->row([], ['message' => 'campo_valor nulo']);
        $this->row([], ['message' => 'campoXvalor nulo']);

        $service = $this->queryService();

        $this->assertCount(1, $service->search('10%', null, 1, 100));
        $this->assertCount(1, $service->search('campo_valor', null, 1, 100));
    }

    public function test_unresolved_exceptions_and_resolve_by_class(): void
    {
        $this->row([], ['class' => 'App\\Exceptions\\A'], 'exception');
        $this->row([], ['class' => 'App\\Exceptions\\A'], 'exception');
        $this->row([], ['class' => 'App\\Exceptions\\B'], 'exception');

        $repository = $this->repository();

        $unresolved = $repository->getUnresolvedExceptions()->keyBy('exception_class');
        $this->assertSame(2, (int) $unresolved['App\\Exceptions\\A']['count']);
        $this->assertSame(1, (int) $unresolved['App\\Exceptions\\B']['count']);

        $this->assertSame(2, $repository->resolveExceptionType('App\\Exceptions\\A', '7'));
        $this->assertSame(['App\\Exceptions\\B'], $repository->getUnresolvedExceptions()->pluck('exception_class')->all());
    }

    public function test_timeline_filters_by_tag_and_rejects_sql_in_the_tag_key(): void
    {
        $this->row(['pedido_id' => '123']);
        $this->row(['pedido_id' => '999']);

        $repository = $this->repository();

        $this->assertCount(1, $repository->getTimelineByTag('pedido_id', '123'));
        $this->assertCount(0, $repository->getTimelineByTag("x')) = '1' OR 1=1 --", '123'));
    }

    public function test_timeline_loads_all_batches_in_two_queries(): void
    {
        foreach (range(1, 5) as $i) {
            $batch = (string) Str::uuid();
            $this->row(['pedido_id' => '123'], [], 'request', $batch);
            $this->row([], ['seq' => $i], 'query', $batch);
        }

        $connection = DB::connection($this->monitoringConnection());
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $timeline = $this->repository()->getTimelineByTag('pedido_id', '123');

        $this->assertCount(5, $timeline);
        $this->assertSame([2, 2, 2, 2, 2], $timeline->pluck('event_count')->all());
        $this->assertCount(2, $connection->getQueryLog());
    }

    public function test_get_metrics_aggregates_stored_values(): void
    {
        foreach ([10, 20, 30] as $value) {
            $this->row([], ['metric_type' => 'histogram', 'metric_name' => 'checkout_ms', 'value' => $value], 'metric');
        }
        $this->row([], ['metric_type' => 'histogram', 'metric_name' => 'outra', 'value' => 999], 'metric');

        $metrics = Monitoring::getMetrics('checkout_ms', '1 hour');

        $this->assertSame(3, $metrics['count']);
        $this->assertEquals(20, $metrics['avg']);
        $this->assertEquals(10, $metrics['min']);
        $this->assertEquals(30, $metrics['max']);
        $this->assertEquals(60, $metrics['sum']);
        // nearest-rank: posição ceil(p × 3) da lista [10, 20, 30]
        $this->assertEquals(20, $metrics['p50']);
        $this->assertEquals(30, $metrics['p95']);
        $this->assertEquals(30, $metrics['p99']);
    }

    public function test_metric_percentiles_order_numerically(): void
    {
        // Como texto, "100" < "9" e o p50 sairia errado.
        foreach (range(1, 100) as $value) {
            $this->row([], ['metric_name' => 'latencia', 'value' => $value], 'metric');
        }

        $metrics = Monitoring::getMetrics('latencia', '1 hour');

        $this->assertSame(100, $metrics['count']);
        $this->assertEquals(50, $metrics['p50']);
        $this->assertEquals(95, $metrics['p95']);
        $this->assertEquals(99, $metrics['p99']);
    }

    public function test_export_query_includes_the_whole_last_day(): void
    {
        $this->row([], ['message' => 'hoje']);

        $today = now()->format('Y-m-d');

        $this->assertSame(1, $this->queryService()->queryForExport(['from' => $today, 'to' => $today])->count());
        $this->assertSame(1, $this->queryService()->queryForExport(['to' => $today])->count());
        $this->assertSame(0, $this->queryService()->queryForExport(['to' => now()->subDay()->format('Y-m-d')])->count());
    }

    public function test_report_aggregates_numbers_as_numbers(): void
    {
        // Como texto, MIN seria "1000" e MAX "900".
        foreach ([900, 1000, 2500] as $duration) {
            $this->row([], ['duration' => $duration], 'request');
        }
        $this->row([], ['class' => 'App\\Exceptions\\A'], 'exception');
        $this->row([], ['class' => 'App\\Exceptions\\A'], 'exception');
        $this->row([], ['status' => 'failed'], 'job');
        $this->row([], ['status' => 'processed'], 'job');
        $this->row([], ['time_ms' => 150], 'query');
        $this->row([], ['time_ms' => 20], 'query');

        $report = app(ReportService::class)->generate('custom', now()->addSecond());

        $this->assertEquals(900, $report['performance']['min_response_time_ms']);
        $this->assertEquals(2500, $report['performance']['max_response_time_ms']);
        $this->assertEquals(1466.67, $report['performance']['avg_response_time_ms']);
        $this->assertSame(1, $report['performance']['slow_queries_count']);
        // 900 e 1000 toleráveis (500–2000), 2500 frustrado
        $this->assertEquals(0.5, $report['performance']['apdex_score']);
        $this->assertSame(1, $report['summary']['failed_jobs']);
        $this->assertSame([['exception_class' => 'App\\Exceptions\\A', 'count' => 2]], array_map(
            fn ($e) => ['exception_class' => $e['exception_class'], 'count' => $e['count']],
            $report['top_errors']
        ));
    }

    public function test_stats_by_type_per_day_and_size(): void
    {
        $this->row([], ['message' => str_repeat('x', 500)], 'event');
        $this->row([], ['message' => 'curto'], 'event');
        $this->row([], ['message' => 'um log'], 'log');

        $stats = new StatsService($this->monitoringConnection());

        $byType = collect($stats->byType(1))->keyBy('type');
        $this->assertSame(2, $byType['event']['rows']);
        $this->assertSame(1, $byType['log']['rows']);
        $this->assertGreaterThan($byType['log']['content_bytes'], $byType['event']['content_bytes']);
        // Ordenado pelo maior content.
        $this->assertSame('event', $stats->byType(1)[0]['type']);

        $this->assertSame(['event' => 2, 'log' => 1], array_values($stats->perDay(7))[0]);
        $this->assertGreaterThanOrEqual(0, $stats->estimatedRows());
        $this->assertIsArray($stats->indexes());

        $size = $stats->tableSize();
        $this->assertTrue($size === null || $size['total'] >= $size['indexes']);
    }

    protected function row(array $tags, array $content = [], string $type = 'log', ?string $batchId = null): string
    {
        $id = (string) Str::orderedUuid();

        $this->table()->insert([
            'id' => $id,
            'uuid' => (string) Str::uuid(),
            'batch_id' => $batchId ?? (string) Str::uuid(),
            'type' => $type,
            'content' => json_encode((object) $content),
            'tags' => json_encode((object) $tags),
            'created_at' => now()->toDateTimeString(),
        ]);

        return $id;
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return DB::connection($this->monitoringConnection())->table('monitoring');
    }

    private function queryService(): MonitoringQueryService
    {
        return new MonitoringQueryService($this->monitoringConnection());
    }

    private function repository(): MonitoringRepository
    {
        return new MonitoringRepository($this->monitoringConnection());
    }
}
