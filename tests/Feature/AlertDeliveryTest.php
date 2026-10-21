<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Jobs\SendMonitoringAlertJob;
use RiseTechApps\Monitoring\Services\Alerts\AlertService;
use RiseTechApps\Monitoring\Tests\TestCase;

/** Entrega de alertas: um job por canal, com retry. */
class AlertDeliveryTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.alerts.enabled', true);
        $app['config']->set('monitoring.alerts.slack_webhook', 'https://hooks.slack.test/x');
        $app['config']->set('monitoring.alerts.discord_webhook', 'https://discord.test/x');
        $app['config']->set('monitoring.alerts.email.enabled', false);
    }

    public function test_alert_dispatches_one_job_per_configured_channel(): void
    {
        Queue::fake();

        app(AlertService::class)->checkAndAlert($this->exceptionEntry(), 'exception');

        Queue::assertPushed(SendMonitoringAlertJob::class, 2);
        Queue::assertPushed(SendMonitoringAlertJob::class, fn ($job) => $job->channel === 'slack');
        Queue::assertPushed(SendMonitoringAlertJob::class, fn ($job) => $job->channel === 'discord');
    }

    public function test_channel_failure_is_thrown_so_the_queue_retries(): void
    {
        Http::fake(['hooks.slack.test/*' => Http::response('down', 503)]);

        $job = new SendMonitoringAlertJob('msg', 'subject', 'slack');

        $this->assertSame(3, $job->tries());
        $this->assertSame([10, 60, 300], $job->backoff());

        $this->expectException(RequestException::class);
        $job->handle();
    }

    public function test_retry_is_configurable(): void
    {
        config(['monitoring.alerts.retry' => ['tries' => 5, 'backoff' => [1, 2]]]);

        $job = new SendMonitoringAlertJob('msg', 'subject', 'discord');

        $this->assertSame(5, $job->tries());
        $this->assertSame([1, 2], $job->backoff());
    }

    public function test_legacy_job_without_channel_sends_to_all_and_never_throws(): void
    {
        Http::fake([
            'hooks.slack.test/*' => Http::response('down', 503),
            'discord.test/*'     => Http::response('ok', 200),
        ]);

        // Formato enfileirado antes do deploy: (message, subject).
        $job = new SendMonitoringAlertJob('msg', 'subject');

        $this->assertSame(1, $job->tries());
        $job->handle();

        Http::assertSentCount(2);
    }

    private function exceptionEntry(): IncomingEntry
    {
        return IncomingEntry::make([
            'class' => 'RuntimeException', 'message' => 'boom', 'file' => 'x.php', 'line' => 1,
        ])->type('exception');
    }
}
