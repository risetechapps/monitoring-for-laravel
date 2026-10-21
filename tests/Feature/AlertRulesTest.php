<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Events\AlertTriggered;
use RiseTechApps\Monitoring\Jobs\SendMonitoringAlertJob;
use RiseTechApps\Monitoring\Services\Alerts\AlertService;
use RiseTechApps\Monitoring\Support\Counters;
use RiseTechApps\Monitoring\Tests\TestCase;

/** Quando um alerta sai: cooldown por chave e limites por taxa. */
class AlertRulesTest extends TestCase
{
    /** @var array<int, AlertTriggered> */
    private array $alerts = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.alerts.enabled', true);
        $app['config']->set('monitoring.alerts.slack_webhook', 'https://hooks.slack.test/x');
        // Só o que cada teste liga.
        $app['config']->set('monitoring.alerts.thresholds', [
            'exceptions_per_minute' => 0, 'failed_jobs_per_hour' => 0, 'slow_request_ms' => 0,
            'slow_query_ms' => 0, 'slow_queries_per_minute' => 0, 'error_rate_percent' => 0,
            'entries_per_hour' => 0,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-21 10:00:05');
        Queue::fake();
        Event::listen(AlertTriggered::class, fn (AlertTriggered $alert) => $this->alerts[] = $alert);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function alerts(): AlertService
    {
        return app(AlertService::class);
    }

    private function threshold(string $key, int|float $value): void
    {
        config(["monitoring.alerts.thresholds.{$key}" => $value]);
    }

    /** @return array<int, string> */
    private function types(): array
    {
        return array_map(fn (AlertTriggered $alert) => $alert->type, $this->alerts);
    }

    private function exception(string $fingerprint, string $class = 'RuntimeException'): IncomingEntry
    {
        return IncomingEntry::make(['class' => $class, 'message' => 'boom', 'file' => 'x.php', 'line' => 1, 'fingerprint' => $fingerprint])->type('exception');
    }

    public function test_each_exception_fingerprint_alerts_once_within_its_cooldown(): void
    {
        $this->alerts()->checkAndAlert($this->exception('aaa'), 'exception');
        $this->alerts()->checkAndAlert($this->exception('aaa'), 'exception');
        // Outra exceção logo depois NÃO fica presa no cooldown da primeira.
        $this->alerts()->checkAndAlert($this->exception('bbb', 'LogicException'), 'exception');

        $this->assertSame(['exception', 'exception'], $this->types());
        Queue::assertPushed(SendMonitoringAlertJob::class, 2);

        Carbon::setTestNow(now()->addMinutes(61));
        $this->alerts()->checkAndAlert($this->exception('aaa'), 'exception');
        $this->assertCount(3, $this->alerts);
    }

    public function test_exception_spike_alerts_once_when_the_rate_is_reached(): void
    {
        config(['monitoring.alerts.notify_each_exception' => false]);
        $this->threshold('exceptions_per_minute', 3);

        foreach (range(1, 5) as $i) {
            $this->alerts()->checkAndAlert($this->exception('same'), 'exception');
        }

        $this->assertSame(['exception_rate'], $this->types());
        $this->assertSame(3, $this->alerts[0]->entry->content['count']);
        $this->assertStringContainsString('Pico de exceções', $this->alerts[0]->formatMessage());
    }

    public function test_slow_query_uses_its_threshold_and_groups_by_normalized_sql(): void
    {
        $this->threshold('slow_query_ms', 1000);
        $query = fn (int $id, float $ms) => IncomingEntry::make(['sql' => "select * from pedidos where id = {$id}", 'time_ms' => $ms, 'connection' => 'pgsql'])->type('query');

        $this->alerts()->checkAndAlert($query(1, 600), 'query');
        $this->assertSame([], $this->types(), 'abaixo de slow_query_ms não alerta');

        $this->alerts()->checkAndAlert($query(1, 1500), 'query');
        $this->alerts()->checkAndAlert($query(2, 1800), 'query');
        $this->assertSame(['query'], $this->types());
    }

    public function test_slow_requests_alert_per_route(): void
    {
        $this->threshold('slow_request_ms', 1000);
        $request = fn (string $action, string $uri) => IncomingEntry::make(['method' => 'GET', 'uri' => $uri, 'controller_action' => $action, 'duration' => 2000])->type('request');

        $this->alerts()->checkAndAlert($request('PedidoController@show', '/pedidos/1'), 'request');
        $this->alerts()->checkAndAlert($request('PedidoController@show', '/pedidos/2'), 'request');
        $this->alerts()->checkAndAlert($request('ClienteController@index', '/clientes'), 'request');

        $this->assertSame(['request', 'request'], $this->types());
    }

    public function test_failed_jobs_alert_per_class_and_on_the_hourly_rate(): void
    {
        $this->threshold('failed_jobs_per_hour', 3);
        $job = fn (string $name) => IncomingEntry::make(['status' => 'failed', 'displayName' => $name, 'connection' => 'redis', 'queue' => 'default'])->type('job');

        foreach (['App\\Jobs\\A', 'App\\Jobs\\A', 'App\\Jobs\\B'] as $name) {
            $this->alerts()->checkAndAlert($job($name), 'job');
        }

        $this->assertSame(['job', 'job', 'job_failure_rate'], $this->types());
    }

    public function test_error_rate_needs_minimum_requests_and_percentage(): void
    {
        $this->threshold('error_rate_percent', 50);
        $this->threshold('error_rate_min_requests', 4);

        foreach ([200, 200, 500] as $status) {
            $this->alerts()->trackRequest($status);
        }
        $this->assertSame([], $this->types(), '3 requests: abaixo do mínimo');

        $this->alerts()->trackRequest(500);
        $this->assertSame(['error_rate'], $this->types());
        $this->assertEquals(50.0, $this->alerts[0]->entry->content['percent']);

        // Minuto seguinte: contagem nova.
        Carbon::setTestNow(now()->addMinute());
        $this->alerts()->trackRequest(500);
        $this->assertCount(1, $this->alerts);
    }

    public function test_volume_per_type_is_checked_on_flush(): void
    {
        config(['monitoring.alerts.thresholds.entries_per_hour_by_type' => ['log' => 3]]);
        $log = IncomingEntry::make(['message' => 'x'])->type('log');

        foreach (range(1, 3) as $i) {
            $this->alerts()->checkAndAlert($log, 'log');
        }
        Counters::flush();
        $this->alerts()->checkVolume();

        $this->assertSame(['volume'], $this->types());
        $this->assertSame('log', $this->alerts[0]->entry->content['entry_type']);
    }

    public function test_listener_can_handle_the_alert_and_skip_default_channels(): void
    {
        Event::listen(AlertTriggered::class, fn (AlertTriggered $alert) => $alert->markAsHandled());

        $this->alerts()->checkAndAlert($this->exception('ccc'), 'exception');

        $this->assertCount(1, $this->alerts);
        $this->assertStringContainsString('RuntimeException', $this->alerts[0]->context['message']);
        $this->assertStringContainsString('*App:*', $this->alerts[0]->formatMessage());
        Queue::assertNothingPushed();
    }

    public function test_nothing_happens_with_alerts_disabled(): void
    {
        config(['monitoring.alerts.enabled' => false]);
        $this->threshold('error_rate_percent', 1);
        $this->threshold('error_rate_min_requests', 1);

        $this->alerts()->checkAndAlert($this->exception('ddd'), 'exception');
        $this->alerts()->trackRequest(500);

        $this->assertSame([], $this->types());
    }
}
