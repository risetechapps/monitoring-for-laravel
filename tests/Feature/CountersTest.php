<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Support\Counters;
use RiseTechApps\Monitoring\Tests\TestCase;
use RiseTechApps\Monitoring\Watchers;

/**
 * Cache e gate em modo contador (padrão): nenhuma linha por operação, só
 * totais por hora no cache — exceto checagem negada.
 */
class CountersTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.watchers.' . Watchers\CacheWatcher::class, [
            'enabled' => true, 'options' => ['track_hits' => true, 'track_misses' => true],
        ]);
        $app['config']->set('monitoring.watchers.' . Watchers\GateWatcher::class, ['enabled' => true]);
    }

    protected function tearDown(): void
    {
        Counters::reset();

        parent::tearDown();
    }

    public function test_cache_operations_become_counters_not_rows(): void
    {
        Cache::put('pedido:1', 'x', 60);
        Cache::get('pedido:1');
        Cache::get('pedido:2');
        Cache::get('pedido:3');
        Monitoring::flushAll();

        $this->assertSame([], $this->storedEntries(EntryType::CACHE));

        $totals = Counters::totals('cache');
        $this->assertSame(1, $totals['write']);
        $this->assertSame(1, $totals['hit']);
        $this->assertSame(2, $totals['miss']);
        // Chave normalizada: um campo para todos os pedidos.
        $this->assertSame(2, $totals['miss|pedido:*']);
    }

    public function test_allowed_checks_are_counted_and_denied_ones_still_recorded(): void
    {
        Gate::define('editar-relatorio', fn ($user) => true);
        Gate::define('apagar-relatorio', fn ($user) => false);

        $user = new GenericUser(['id' => 1]);
        foreach (range(1, 3) as $i) {
            Gate::forUser($user)->allows('editar-relatorio');
        }
        Gate::forUser($user)->allows('apagar-relatorio');
        Monitoring::flushAll();

        $rows = $this->storedEntries(EntryType::GATE);
        $this->assertCount(1, $rows);
        $this->assertSame('apagar-relatorio', $rows[0]->content['ability']);

        $totals = Counters::totals('gate');
        $this->assertSame(3, $totals['allowed']);
        $this->assertSame(3, $totals['allowed|editar-relatorio']);
        $this->assertSame(1, $totals['denied|apagar-relatorio']);
    }

    public function test_counters_endpoint_splits_totals_and_top_keys(): void
    {
        Gate::define('viewMonitoring', fn () => true);
        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');

        Cache::get('pedido:1');
        Cache::get('pedido:2');
        Monitoring::flushAll();

        $data = $this->getJson('/monitoring/counters/cache?hours=2')->assertOk()->json('data');

        // O throttle das rotas também usa o cache: só as chaves do teste são exatas.
        $this->assertGreaterThanOrEqual(2, $data['totals']['miss']);
        $this->assertSame(2, $data['top']['miss|pedido:*']);
        $this->assertArrayNotHasKey('miss|pedido:*', $data['totals']);

        $this->getJson('/monitoring/counters/outro')->assertUnprocessable();
    }

    public function test_keys_are_normalized(): void
    {
        $this->assertSame('pedido:*', Counters::normalizeKey('pedido:123'));
        $this->assertSame('user:*:perfil', Counters::normalizeKey('user:9f1c2b3a-1d2e-4f5a-8b9c-0d1e2f3a4b5c:perfil'));
    }
}
