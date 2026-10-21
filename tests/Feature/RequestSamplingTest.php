<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Facades\Route;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;
use RiseTechApps\Monitoring\Watchers\RequestWatcher;

/**
 * sample_rate descarta requests de sucesso, nunca erro, lento ou request com
 * outras entradas no batch.
 */
class RequestSamplingTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.watchers.' . RequestWatcher::class . '.options.sample_rate', 0.0);
        $app['config']->set('monitoring.watchers.' . RequestWatcher::class . '.options.always_record_slower_than_ms', 50);
    }

    protected function defineRoutes($router): void
    {
        Route::get('/api/ok', fn () => response()->json(['ok' => true]));
        Route::get('/api/erro', fn () => response()->json(['erro' => true], 422));
        Route::get('/api/falha', fn () => response()->json(['erro' => true], 503));
        Route::get('/api/lento', function () {
            usleep(80_000);

            return response()->json(['ok' => true]);
        });
        Route::get('/api/com-log', function () {
            logglyWarning()->log('estoque baixo');

            return response()->json(['ok' => true]);
        });
    }

    /** @return array<int, string> uris dos requests gravados */
    private function uris(): array
    {
        Monitoring::flushAll();

        return array_column(array_column($this->storedEntries(EntryType::REQUEST), 'content'), 'uri');
    }

    public function test_error_rate_alert_counts_requests_dropped_by_sampling(): void
    {
        \Illuminate\Support\Facades\Event::fake([\RiseTechApps\Monitoring\Events\AlertTriggered::class]);
        \Illuminate\Support\Facades\Queue::fake();
        config(['monitoring.alerts.enabled' => true, 'monitoring.alerts.thresholds.error_rate_percent' => 50, 'monitoring.alerts.thresholds.error_rate_min_requests' => 4]);

        foreach (['/api/ok', '/api/ok', '/api/falha', '/api/falha'] as $uri) {
            $this->get($uri);
        }

        // Algum 200 não virou linha (sample_rate 0; o 1º pode passar de 50ms e
        // ser gravado como lento), mas todos entram no denominador.
        $this->assertLessThan(4, count($this->uris()));
        \Illuminate\Support\Facades\Event::assertDispatched(
            \RiseTechApps\Monitoring\Events\AlertTriggered::class,
            fn ($alert) => $alert->type === 'error_rate' && $alert->entry->content['requests'] === 4
        );
    }

    public function test_successful_requests_are_dropped_at_rate_zero(): void
    {
        $this->getJson('/api/ok')->assertOk();

        $this->assertSame([], $this->uris());
    }

    public function test_errors_are_always_recorded(): void
    {
        $this->getJson('/api/erro')->assertStatus(422);

        $this->assertSame(['/api/erro'], $this->uris());
    }

    public function test_slow_requests_are_always_recorded(): void
    {
        $this->getJson('/api/lento')->assertOk();

        $this->assertSame(['/api/lento'], $this->uris());
    }

    public function test_request_with_other_entries_in_the_batch_is_kept(): void
    {
        $this->getJson('/api/com-log')->assertOk();

        $this->assertSame(['/api/com-log'], $this->uris());
        $this->assertCount(1, $this->storedEntries(EntryType::LOG));
    }
}
