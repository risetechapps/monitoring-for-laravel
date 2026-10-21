<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Services\Alerts;

use RiseTechApps\Monitoring\Contracts\AlertHandlerInterface;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Events\AlertTriggered;
use RiseTechApps\Monitoring\Jobs\SendMonitoringAlertJob;
use RiseTechApps\Monitoring\Support\Counters;
use RiseTechApps\Monitoring\Support\MonitoringCache;

/**
 * Alertas em tempo de execução (`monitoring.alerts`).
 *
 * Por entrada — uma vez por chave a cada cooldown:
 *  - exception: por fingerprint (a mesma exceção repetindo não volta a
 *    avisar; uma diferente avisa na hora), `exception_cooldown_minutes`;
 *  - request lenta (`slow_request_ms`), por método + rota;
 *  - job que falhou, por classe do job;
 *  - query lenta (`slow_query_ms`), por SQL normalizado.
 *
 * Por taxa — janela fixa, contador atômico no cache do monitoring:
 *  - exception_rate (`exceptions_per_minute`), job_failure_rate
 *    (`failed_jobs_per_hour`), slow_query_rate (`slow_queries_per_minute`);
 *  - error_rate: % de 5xx no minuto (`error_rate_percent`, a partir de
 *    `error_rate_min_requests`) — conta todo request, antes da amostragem;
 *  - volume: linhas gravadas por tipo na hora (`entries_per_hour`,
 *    `entries_per_hour_by_type`), conferido no flush.
 *
 * Limite 0 desliga o alerta. Cooldown com Cache::add — atômico, então dois
 * workers não mandam o mesmo alerta.
 */
class AlertService
{
    /** Handlers customizados registrados */
    private static array $customHandlers = [];

    /** Desabilita notificações padrão */
    private static bool $disableDefaultNotifications = false;

    /** Último volume conferido neste processo (unix). */
    private static int $volumeCheckedAt = 0;

    private const string PREFIX = 'monitoring:alerts:';

    /**
     * Registra um handler de alerta customizado.
     */
    public static function registerHandler(string $name, AlertHandlerInterface $handler): void
    {
        self::$customHandlers[$name] = $handler;
    }

    /**
     * Remove um handler registrado.
     */
    public static function unregisterHandler(string $name): void
    {
        unset(self::$customHandlers[$name]);
    }

    /**
     * Desabilita notificações padrão (Slack, Discord, Email).
     * Útil quando você quer usar apenas notificações customizadas.
     */
    public static function disableDefaultNotifications(): void
    {
        self::$disableDefaultNotifications = true;
    }

    /**
     * Habilita notificações padrão.
     */
    public static function enableDefaultNotifications(): void
    {
        self::$disableDefaultNotifications = false;
    }

    public static function enabled(): bool
    {
        return (bool) config('monitoring.alerts.enabled', false);
    }

    /**
     * Confere uma entrada recém-registrada (Monitoring::record).
     */
    public function checkAndAlert(IncomingEntry $entry, string $type): void
    {
        if (!self::enabled()) {
            return;
        }

        $t = (array) config('monitoring.alerts.thresholds', []);
        $c = $entry->content;

        if ($this->volumeLimit($type, $t) > 0) {
            Counters::increment('entries', $type);
        }

        switch ($type) {
            case 'exception':
                if (config('monitoring.alerts.notify_each_exception', true)) {
                    $this->once('exception:' . $this->exceptionKey($c), (int) config('monitoring.alerts.exception_cooldown_minutes', 60), 'exception', $entry);
                }
                $this->rate('exception_rate', (int) ($t['exceptions_per_minute'] ?? 10), 60, $entry);
                break;

            case 'request':
                $limit = (int) ($t['slow_request_ms'] ?? 5000);
                if ($limit > 0 && (float) ($c['duration'] ?? 0) >= $limit) {
                    $route = $c['controller_action'] ?? Counters::normalizeKey(strtok((string) ($c['uri'] ?? ''), '?') ?: '/');
                    $this->once('request:' . ($c['method'] ?? '') . ' ' . $route, $this->cooldown(), 'request', $entry);
                }
                break;

            case 'job':
                if (($c['status'] ?? null) === 'failed') {
                    $this->once('job:' . ($c['displayName'] ?? $c['name'] ?? '?'), $this->cooldown(), 'job', $entry);
                    $this->rate('job_failure_rate', (int) ($t['failed_jobs_per_hour'] ?? 5), 3600, $entry);
                }
                break;

            case 'query':
                // `slow_query_threshold_ms` era lido aqui mas nunca existiu no config.
                $limit = (int) ($t['slow_query_ms'] ?? $t['slow_query_threshold_ms'] ?? 1000);
                if ($limit > 0 && (float) ($c['time_ms'] ?? 0) >= $limit) {
                    $this->once('query:' . Counters::normalizeKey((string) ($c['sql'] ?? '')), $this->cooldown(), 'query', $entry);
                    $this->rate('slow_query_rate', (int) ($t['slow_queries_per_minute'] ?? 10), 60, $entry);
                }
                break;
        }
    }

    /**
     * Todo request (RequestWatcher, antes da amostragem): taxa de 5xx no minuto.
     */
    public function trackRequest(int $status): void
    {
        if (!self::enabled()) {
            return;
        }

        $t = (array) config('monitoring.alerts.thresholds', []);
        $limit = (float) ($t['error_rate_percent'] ?? 5.0);

        if ($limit <= 0) {
            return;
        }

        try {
            $bucket = intdiv(now()->getTimestamp(), 60);
            $requests = $this->hit("requests:{$bucket}", 120);

            if ($status < 500) {
                return;
            }

            $errors = $this->hit("errors:{$bucket}", 120);
            $percent = round($errors / max(1, $requests) * 100, 1);

            if ($requests >= max(1, (int) ($t['error_rate_min_requests'] ?? 20)) && $percent >= $limit) {
                $this->once('error_rate', $this->cooldown(), 'error_rate', IncomingEntry::make([
                    'percent' => $percent, 'errors' => $errors, 'requests' => $requests, 'limit' => $limit,
                ]));
            }
        } catch (\Throwable) {
            // Alerta não derruba request.
        }
    }

    /**
     * Linhas por tipo na hora atual (Monitoring::flushAll, depois dos
     * Counters). No máximo uma leitura por minuto por processo.
     */
    public function checkVolume(): void
    {
        if (!self::enabled() || now()->getTimestamp() - self::$volumeCheckedAt < 60) {
            return;
        }

        self::$volumeCheckedAt = now()->getTimestamp();
        $t = (array) config('monitoring.alerts.thresholds', []);

        foreach (Counters::totals('entries', 1) as $type => $count) {
            $limit = $this->volumeLimit((string) $type, $t);

            if ($limit > 0 && $count >= $limit) {
                $this->once("volume:{$type}", 60, 'volume', IncomingEntry::make([
                    'entry_type' => $type, 'count' => $count, 'limit' => $limit, 'window' => '1h',
                ]));
            }
        }
    }

    /** Estado do processo (testes). */
    public static function reset(): void
    {
        self::$volumeCheckedAt = 0;
    }

    // ---------------------------------------------------------------

    /** Taxa por janela fixa: alerta (uma vez por cooldown) ao passar do limite. */
    private function rate(string $type, int $limit, int $window, IncomingEntry $entry): void
    {
        if ($limit <= 0) {
            return;
        }

        $count = $this->hit($type . ':' . intdiv(now()->getTimestamp(), $window), $window * 2);

        if ($count >= $limit) {
            $entry = IncomingEntry::make($entry->content + [
                'count' => $count, 'limit' => $limit, 'window' => $window >= 3600 ? '1h' : '1min',
            ]);
            $this->once($type, $this->cooldown(), $type, $entry);
        }
    }

    /** Dispara o alerta se a chave não alertou dentro do cooldown. */
    private function once(string $key, int $minutes, string $type, IncomingEntry $entry): void
    {
        if (!MonitoringCache::store()->add(self::PREFIX . 'sent:' . sha1($key), 1, now()->addMinutes(max(1, $minutes)))) {
            return;
        }

        $this->trigger($type, $entry, $key);
    }

    private function trigger(string $type, IncomingEntry $entry, string $key): void
    {
        $message = AlertMessage::for($type, $entry);

        // Listeners externos podem tratar e pular o envio padrão (markAsHandled).
        $event = new AlertTriggered($type, $entry, [
            'key' => $key,
            'subject' => $message['subject'],
            'message' => $message['text'],
            'thresholds' => config('monitoring.alerts.thresholds', []),
            'timestamp' => now(),
        ]);

        event($event);

        if ($event->handled) {
            return;
        }

        $this->processCustomHandlers($type, $entry);

        if (!self::$disableDefaultNotifications) {
            // Um job por canal, fora da request: o retry de um canal não
            // reenvia aos outros.
            foreach (SendMonitoringAlertJob::configuredChannels() as $channel) {
                SendMonitoringAlertJob::dispatch($message['text'], $message['subject'], $channel);
            }
        }
    }

    /**
     * Processa handlers customizados registrados.
     */
    private function processCustomHandlers(string $type, IncomingEntry $entry): void
    {
        $handlersConfig = config('monitoring.alerts.custom_handlers', []);

        foreach (self::$customHandlers as $name => $handler) {
            $config = $handlersConfig[$name] ?? [];

            if (!$handler->isConfigured($config)) {
                continue;
            }

            try {
                $handler->send($type, $entry, $config);
            } catch (\Throwable $e) {
                \Log::error("Falha no handler de alerta customizado: {$name}", [
                    'error' => $e->getMessage(),
                    'type' => $type,
                ]);
            }
        }
    }

    /** Incremento atômico com TTL. */
    private function hit(string $key, int $ttlSeconds): int
    {
        $store = MonitoringCache::store();
        $key = self::PREFIX . 'rate:' . $key;
        $store->add($key, 0, $ttlSeconds);

        return (int) $store->increment($key);
    }

    private function exceptionKey(array $content): string
    {
        return (string) ($content['fingerprint']
            ?? sha1(($content['class'] ?? '') . '|' . ($content['file'] ?? '') . ':' . ($content['line'] ?? '')));
    }

    private function volumeLimit(string $type, array $thresholds): int
    {
        return (int) ($thresholds['entries_per_hour_by_type'][$type] ?? $thresholds['entries_per_hour'] ?? 0);
    }

    private function cooldown(): int
    {
        return (int) config('monitoring.alerts.cooldown_minutes', 5);
    }
}
