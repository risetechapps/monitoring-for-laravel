<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;
use RiseTechApps\Monitoring\Watchers;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/** Cada watcher grava a sua entrada (e ignora o que deve ignorar). */
class WatchersTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('mail.default', 'array');

        // Os opt-in, ligados como um app ligaria
        $app['config']->set('monitoring.watchers.' . Watchers\QueryWatcher::class, [
            'enabled' => true, 'options' => ['slow_query_threshold_ms' => 0],
        ]);
        $app['config']->set('monitoring.watchers.' . Watchers\CacheWatcher::class, [
            'enabled' => true, 'options' => ['track_hits' => true, 'track_misses' => true, 'mode' => 'entries'],
        ]);
        $app['config']->set('monitoring.watchers.' . Watchers\EventWatcher::class, ['enabled' => true]);
        // Modo contador (padrão) em CountersTest; aqui, uma linha por checagem.
        $app['config']->set('monitoring.watchers.' . Watchers\GateWatcher::class, ['enabled' => true, 'options' => ['mode' => 'entries']]);
    }

    public function test_command_watcher_records_finished_commands_and_skips_framework_ones(): void
    {
        event(new CommandFinished('app:relatorio', new ArrayInput([]), new NullOutput(), 0));
        event(new CommandFinished('migrate', new ArrayInput([]), new NullOutput(), 0));

        $commands = array_column(array_column($this->entries(EntryType::COMMAND), 'content'), 'command');

        $this->assertSame(['app:relatorio'], $commands);
    }

    public function test_schedule_watcher_records_each_task_that_ran(): void
    {
        $schedule = app(Schedule::class);
        $schedule->call(fn () => null)->description('limpeza diária');

        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput()));

        // Só a tarefa do teste (o provider agenda o spool-recover; o risetools, um heartbeat)
        foreach ($schedule->events() as $task) {
            if ($task->description === 'limpeza diária') {
                $task->run(app());
            }
        }

        $tasks = $this->entries(EntryType::SCHEDULED_TASK);

        $this->assertCount(1, $tasks);
        $this->assertSame('Closure', $tasks[0]->content['command']);
        $this->assertSame('limpeza diária', $tasks[0]->content['description']);
    }

    public function test_mail_watcher_records_the_envelope_without_the_body(): void
    {
        Mail::raw('seu código é 123456', fn ($mail) => $mail->to('cliente@test.local')->subject('Primeiro acesso'));

        $mails = $this->entries(EntryType::MAIL);

        $this->assertCount(1, $mails);
        $this->assertSame('Primeiro acesso', $mails[0]->content['subject']);
        // record_html desligado por padrão: o corpo pode ter código/token
        $this->assertNull($mails[0]->content['html']);
    }

    public function test_notification_watcher_records_sent_notifications(): void
    {
        NotificationFacade::route('mail', 'cliente@test.local')->notify(new WatchedNotification());

        $notifications = $this->entries(EntryType::NOTIFICATION);

        $this->assertCount(1, $notifications);
        $this->assertSame(WatchedNotification::class, $notifications[0]->content['notification']);
        $this->assertSame('mail', $notifications[0]->content['channel']);
    }

    public function test_client_request_watcher_records_outgoing_http_with_secrets_masked(): void
    {
        Http::fake(['api.test/*' => Http::response(['ok' => true])]);

        Http::get('https://api.test/usuarios?token=segredo&page=2');

        $requests = $this->entries(EntryType::CLIENT_REQUEST);
        $json = json_encode($requests[0]->content ?? null);

        $this->assertCount(1, $requests);
        $this->assertStringContainsString('api.test', $json);
        $this->assertStringContainsString('page=2', $json);
        $this->assertStringNotContainsString('segredo', $json);
    }

    public function test_gate_watcher_records_ability_and_result(): void
    {
        Gate::define('editar-relatorio', fn ($user) => true);
        Gate::define('apagar-relatorio', fn ($user) => false);

        $user = new GenericUser(['id' => 1]);
        Gate::forUser($user)->allows('editar-relatorio');
        Gate::forUser($user)->allows('apagar-relatorio');

        $results = collect($this->entries(EntryType::GATE))
            ->mapWithKeys(fn ($e) => [$e->content['ability'] => $e->content['result']])
            ->all();

        $this->assertSame(['editar-relatorio' => 'allowed', 'apagar-relatorio' => 'denied'], $results);
    }

    public function test_event_watcher_records_application_events(): void
    {
        Event::listen(WatchedEvent::class, fn () => null);

        event(new WatchedEvent('pedido-1'));

        $events = collect($this->entries(EntryType::EVENT))->where('content.name', WatchedEvent::class)->values();

        $this->assertCount(1, $events);
        $this->assertSame('pedido-1', $events[0]->content['payload']['orderId']);
    }

    public function test_query_watcher_records_queries_but_not_its_own_writes(): void
    {
        DB::select('select 42 as answer');

        $sql = array_column(array_column($this->entries(EntryType::QUERY), 'content'), 'sql');

        $this->assertNotEmpty(array_filter($sql, fn ($s) => str_contains($s, 'select 42')));
        // O INSERT do flush na própria tabela não vira entrada
        // Grava antes de checar: o INSERT do flush roda e não pode virar entrada
        Monitoring::flushAll();
        $sql = array_column(array_column($this->entries(EntryType::QUERY), 'content'), 'sql');
        $this->assertEmpty(array_filter($sql, fn ($s) => stripos($s, 'insert into "monitoring"') !== false));
    }

    public function test_cache_watcher_records_each_operation(): void
    {
        Cache::put('pedido:1', 'x', 60);
        Cache::get('pedido:1');
        Cache::get('pedido:2');
        Cache::forget('pedido:1');
        Cache::put('monitoring:interno', 'x', 60);

        $operations = collect($this->entries(EntryType::CACHE))
            ->map(fn ($e) => $e->content['operation'] . ' ' . $e->content['key'])
            ->all();

        $this->assertSame(['write pedido:1', 'hit pedido:1', 'miss pedido:2', 'delete pedido:1'], $operations);
    }

    public function test_queue_watcher_records_worker_start_and_stop_reason(): void
    {
        // Looping dispara a cada volta: só a primeira vira entrada
        event(new Looping('redis', 'default'));
        event(new Looping('redis', 'default'));
        event(new JobProcessed('redis', $this->createStub(\Illuminate\Contracts\Queue\Job::class)));

        $options = new WorkerOptions(memory: 256, timeout: 90);
        event(new WorkerStopping(12, $options, WorkerStopReason::MaxMemoryExceeded));

        $entries = $this->entries(EntryType::QUEUE);

        $this->assertSame(['worker_started', 'worker_stopped'], array_column(array_column($entries, 'content'), 'event'));

        $stopped = $entries[1];
        $this->assertSame('memory', $stopped->content['reason']);
        $this->assertSame(12, $stopped->content['status']);
        $this->assertTrue($stopped->content['abnormal']);
        $this->assertSame('redis', $stopped->content['connection']);
        $this->assertSame(1, $stopped->content['jobs_processed']);
        $this->assertSame(256, $stopped->content['memory_limit_mb']);
        $this->assertContains('queue:abnormal', $stopped->tags);
        $this->assertContains('queue_stop:memory', $stopped->tags);
    }

    public function test_queue_restart_is_a_normal_stop(): void
    {
        event(new Looping('redis', 'default'));
        event(new WorkerStopping(0, new WorkerOptions(), WorkerStopReason::ReceivedRestartSignal));

        $stopped = collect($this->entries(EntryType::QUEUE))->firstWhere('content.event', 'worker_stopped');

        $this->assertSame('restart_signal', $stopped->content['reason']);
        $this->assertFalse($stopped->content['abnormal']);
        $this->assertNotContains('queue:abnormal', $stopped->tags);
    }

    private function entries(string $type): array
    {
        Monitoring::flushAll();

        return $this->storedEntries($type);
    }
}

class WatchedEvent
{
    public function __construct(public string $orderId)
    {
    }
}

class WatchedNotification extends Notification
{
    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())->subject('Pedido enviado')->line('Seu pedido saiu para entrega.');
    }
}
