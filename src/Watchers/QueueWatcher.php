<?php

namespace RiseTechApps\Monitoring\Watchers;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerStopReason;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Monitoring;

/**
 * Ciclo de vida do worker de fila: quando sobe e por que para.
 *
 * - `worker_started`: primeiro loop do processo (conexão, fila, pid).
 * - `worker_stopped`: motivo da parada (WorkerStopReason do Laravel: memória,
 *   timeout, sinal de restart, max_jobs...), exit status, tempo no ar e jobs
 *   processados. Parada anormal recebe a tag `queue:abnormal`.
 *
 * Antes este watcher só criava e apagava um arquivo em storage/framework, sem
 * gravar nada — e o arquivo era compartilhado entre todos os workers do host.
 *
 * Só tem efeito em processos de worker: entra em `monitoring.workers.watchers`.
 */
class QueueWatcher extends Watcher
{
    /** Motivos que não são o ciclo normal (restart, max_jobs, max_time, fila vazia). */
    private const array ABNORMAL_REASONS = ['memory', 'timed_out', 'lost_connection'];

    private ?float $startedAt = null;

    private int $jobsProcessed = 0;

    private ?string $connection = null;

    private ?string $queue = null;

    /** @param \Illuminate\Contracts\Foundation\Application $app */
    public function register($app): void
    {
        $app->make('events')->listen(Looping::class, $this->recordStarted(...));
        $app->make('events')->listen(JobProcessed::class, fn () => $this->jobsProcessed++);
        $app->make('events')->listen(JobFailed::class, fn () => $this->jobsProcessed++);
        $app->make('events')->listen(WorkerStopping::class, $this->recordStopped(...));
    }

    /** Looping dispara a cada volta do worker: só a primeira vira entrada. */
    public function recordStarted(Looping $event): void
    {
        if ($this->startedAt !== null) {
            return;
        }

        $this->startedAt = microtime(true);
        $this->connection = $event->connectionName;
        $this->queue = $event->queue;

        if (!Monitoring::isEnabled() || !($this->options['record_started'] ?? true)) {
            return;
        }

        Monitoring::recordQueue(IncomingEntry::make([
            'event' => 'worker_started',
            'connection' => $this->connection,
            'queue' => $this->queue,
            'pid' => getmypid(),
        ])->tags(['queue:worker_started']));
    }

    public function recordStopped(WorkerStopping $event): void
    {
        if (!Monitoring::isEnabled()) {
            return;
        }

        $reason = $event->reason instanceof WorkerStopReason ? $event->reason->value : null;
        $abnormal = (int) $event->status !== 0 || in_array($reason, self::ABNORMAL_REASONS, true);
        $options = $event->workerOptions;

        Monitoring::recordQueue(IncomingEntry::make([
            'event' => 'worker_stopped',
            'reason' => $reason,
            'status' => (int) $event->status,
            'abnormal' => $abnormal,
            'connection' => $this->connection,
            'queue' => $this->queue,
            'pid' => getmypid(),
            'uptime_seconds' => $this->startedAt !== null ? (int) round(microtime(true) - $this->startedAt) : null,
            'jobs_processed' => $this->jobsProcessed,
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1024 / 1024, 2),
            'memory_limit_mb' => $options?->memory,
            'timeout_seconds' => $options?->timeout,
        ])->tags(array_values(array_filter([
            'queue:worker_stopped',
            $reason !== null ? "queue_stop:{$reason}" : null,
            $abnormal ? 'queue:abnormal' : null,
        ]))));

        // No timeout o Laravel encerra o processo com SIGKILL logo depois deste
        // evento: nem o register_shutdown_function roda. Grava agora.
        Monitoring::flushAll();
    }
}
