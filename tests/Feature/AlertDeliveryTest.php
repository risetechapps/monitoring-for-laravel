<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Jobs\SendMonitoringAlertJob;
use RiseTechApps\Monitoring\Services\Alerts\AlertMessage;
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

    public function test_telegram_is_a_channel_only_with_token_and_chat(): void
    {
        config(['monitoring.alerts.telegram' => ['bot_token' => 'T', 'chat_id' => null]]);
        $this->assertNotContains('telegram', SendMonitoringAlertJob::configuredChannels());

        config(['monitoring.alerts.telegram' => ['bot_token' => 'T', 'chat_id' => '-100']]);
        $this->assertContains('telegram', SendMonitoringAlertJob::configuredChannels());
    }

    public function test_telegram_sends_escaped_html(): void
    {
        config(['monitoring.alerts.telegram' => ['bot_token' => '123:ABC', 'chat_id' => '-100']]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        (new SendMonitoringAlertJob("*🚨 Exceção*\n\n*Mensagem:* a < b & some_var", 'subject', 'telegram'))->handle();

        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/bot123:ABC/sendMessage'
            && $request['chat_id'] === '-100'
            && $request['parse_mode'] === 'HTML'
            && $request['text'] === "<b>🚨 Exceção</b>\n\n<b>Mensagem:</b> a &lt; b &amp; some_var");
    }

    public function test_telegram_failure_is_thrown_without_the_token(): void
    {
        config(['monitoring.alerts.telegram' => ['bot_token' => '123:SECRET', 'chat_id' => '-100']]);
        Http::fake(['api.telegram.org/*' => fn () => throw new \RuntimeException('cURL error for https://api.telegram.org/bot123:SECRET/sendMessage')]);

        try {
            (new SendMonitoringAlertJob('msg', 'subject', 'telegram'))->handle();
            $this->fail('deveria lançar');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
            $this->assertStringContainsString('bot***', $e->getMessage());
        }
    }

    public function test_alert_time_uses_configured_timezone(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-01 12:00:00', 'UTC'));

        config(['monitoring.alerts.timezone' => 'America/Sao_Paulo']);
        $this->assertStringContainsString('2026-01-01 09:00:00 -03', AlertMessage::for('exception', $this->exceptionEntry())['text']);

        config(['monitoring.alerts.timezone' => 'Invalido/Zona']);
        $this->assertStringContainsString('2026-01-01 12:00:00', AlertMessage::for('exception', $this->exceptionEntry())['text']);
    }

    private function exceptionEntry(): IncomingEntry
    {
        return IncomingEntry::make([
            'class' => 'RuntimeException', 'message' => 'boom', 'file' => 'x.php', 'line' => 1,
        ])->type('exception');
    }
}
