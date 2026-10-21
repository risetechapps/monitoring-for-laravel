<?php

namespace RiseTechApps\Monitoring\Watchers;

use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Str;
use ReflectionFunction;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Services\BatchIdService;
use RiseTechApps\Monitoring\Services\ExtractProperties;
use RiseTechApps\Monitoring\Traits\FormatsClosure\FormatsClosure;

class EventWatcher extends Watcher
{
    use FormatsClosure;

    protected static bool $EventsFrameworkIgnore = true;

    /**
     * Namespaces de ferramentas de monitoramento/infra que NÃO são listeners
     * de negócio. Se um evento só tem listeners desses namespaces, ele já está
     * sendo coberto pela própria ferramenta — não precisamos duplicar.
     */
    private const array INTERNAL_LISTENER_NAMESPACES = [
        'Laravel\\Telescope\\',
        'Laravel\\Horizon\\',
        'Illuminate\\Foundation\\Testing\\',
        'Barryvdh\\Debugbar\\',
        'Clockwork\\',
    ];

    /** Nome da entrada gravada quando o batch atinge `max_per_batch`. */
    public const string LIMIT_REACHED = 'monitoring.events_limit_reached';

    /** Eventos gravados no batch em curso: ['batch' => id, 'count' => n]. */
    private static array $batchCount = ['batch' => null, 'count' => 0];

    /** @param \Illuminate\Contracts\Foundation\Application $app */
    public function register($app): void
    {
        static::$EventsFrameworkIgnore = (bool) ($this->options['ignore_framework'] ?? true);

        $app->make('events')->listen('*', $this->recordEvent(...));
    }

    public function recordEvent(string $eventName, array $payload): void
    {
        try {
            if (! Monitoring::isEnabled()) return;

            if ($this->shouldIgnore($eventName)) return;

            // Evento que ninguém escuta (fora o próprio '*' do watcher e as
            // ferramentas de infra) não muda nada no sistema — e era a maior
            // parte do volume: o '*' deste watcher contava como listener, então
            // todo evento disparado virava uma linha.
            $listeners = $this->businessListeners($eventName);

            if ($listeners === [] && ($this->options['ignore_without_listeners'] ?? true)) return;

            if (! $this->withinBatchLimit()) return;

            $entry = IncomingEntry::make([
                'name'      => $eventName,
                'payload'   => $this->limitPayload($this->extractPayload($eventName, $payload)),
                'listeners' => $this->formatListeners($listeners),
                'broadcast' => class_exists($eventName) && in_array(ShouldBroadcast::class, (array) class_implements($eventName)),
            ]);

            Monitoring::recordEvent($entry);
        } catch (\Exception $exception) {
            loggly()->to('file')->performedOn(self::class)->exception($exception)->level('error')->log($exception->getMessage());
        }
    }

    /**
     * Teto de eventos por batch (request/job). Um request que dispara milhares
     * de eventos (importação, loop sobre models) gravava milhares de linhas.
     * Ao atingir o teto grava UMA entrada avisando e descarta o resto do batch.
     */
    protected function withinBatchLimit(): bool
    {
        $max = (int) ($this->options['max_per_batch'] ?? 100);

        if ($max <= 0) {
            return true;
        }

        $batchId = (string) app(BatchIdService::class)->getBatchId();

        if (self::$batchCount['batch'] !== $batchId) {
            self::$batchCount = ['batch' => $batchId, 'count' => 0];
        }

        $count = ++self::$batchCount['count'];

        if ($count === $max + 1) {
            Monitoring::recordEvent(IncomingEntry::make([
                'name'      => self::LIMIT_REACHED,
                'payload'   => ['max_per_batch' => $max],
                'listeners' => [],
                'broadcast' => false,
            ]));
        }

        return $count <= $max;
    }

    /** Payload acima de `max_payload_kb` vira só um marcador com o tamanho. */
    protected function limitPayload(array $payload): ?array
    {
        if ($payload === []) {
            return null;
        }

        $maxKb = (int) ($this->options['max_payload_kb'] ?? 8);

        if ($maxKb <= 0) {
            return $payload;
        }

        $size = strlen((string) json_encode($payload, JSON_PARTIAL_OUTPUT_ON_ERROR));

        return $size > $maxKb * 1024
            ? ['_purged' => 'Payload too large (' . round($size / 1024, 1) . 'KB)']
            : $payload;
    }

    protected function extractPayload(string $eventName, array $payload): array
    {
        if (class_exists($eventName) && isset($payload[0]) && is_object($payload[0])) {
            try {
                return ExtractProperties::from($payload[0]);
            } catch (\Throwable) {
                return ['_error' => 'Could not extract event payload'];
            }
        }

        return collect($payload)->map(function ($value) {
            if (! is_object($value)) {
                return $value;
            }

            // Serialização segura com limite de tamanho
            $json = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($json && strlen($json) > 16384) {
                return ['class' => $value::class, '_purged' => 'Object too large'];
            }

            return [
                'class'      => $value::class,
                'properties' => json_decode($json ?: '{}', true),
            ];
        })->toArray();
    }

    /**
     * Listeners do evento que não são do monitoring nem de ferramentas de
     * infra (Telescope, Horizon, ...). Inclui os wildcard registrados pela
     * aplicação.
     *
     * @return array<int, mixed> listeners já desembrulhados do Dispatcher
     */
    protected function businessListeners(string $eventName): array
    {
        try {
            $listeners = [];

            foreach (app('events')->getListeners($eventName) as $raw) {
                $listener = (new ReflectionFunction($raw))->getStaticVariables()['listener'] ?? $raw;

                if (! $this->isInternalListener($listener)) {
                    $listeners[] = $listener;
                }
            }

            return $listeners;
        } catch (\Throwable) {
            // Sem conseguir inspecionar, trata como evento de negócio.
            return [true];
        }
    }

    protected function isInternalListener(mixed $listener): bool
    {
        $class = match (true) {
            is_string($listener)                            => explode('@', $listener)[0],
            is_array($listener) && is_string($listener[0])  => $listener[0],
            is_array($listener) && is_object($listener[0])  => $listener[0]::class,
            // Closure: o escopo diz de onde veio — o '*' deste watcher é um
            // first-class callable de EventWatcher.
            $listener instanceof \Closure                   => (new ReflectionFunction($listener))->getClosureScopeClass()?->getName(),
            default                                         => null,
        };

        if ($class === null) {
            return false;
        }

        $own = str_starts_with($class, 'RiseTechApps\\Monitoring\\')
            && ! str_starts_with($class, 'RiseTechApps\\Monitoring\\Tests\\');

        return $own
            || array_any(self::INTERNAL_LISTENER_NAMESPACES, fn ($ns) => str_starts_with($class, (string) $ns));
    }

    /** @param array<int, mixed> $listeners de businessListeners() */
    protected function formatListeners(array $listeners): array
    {
        try {
            return collect($listeners)
                ->filter(fn ($listener) => $listener !== true)
                ->map(function ($listener) {
                    if (is_string($listener)) {
                        return Str::contains($listener, '@') ? $listener : $listener . '@handle';
                    } elseif (is_array($listener) && is_string($listener[0])) {
                        return $listener[0] . '@' . $listener[1];
                    } elseif (is_array($listener) && is_object($listener[0])) {
                        return $listener[0]::class . '@' . $listener[1];
                    }

                    return $this->formatClosureListener($listener);
                })->map(function ($listener) {
                    $queued = false;
                    if (Str::contains($listener, '@')) {
                        $queued = in_array(ShouldQueue::class, class_implements(explode('@', $listener)[0]) ?: []);
                    }
                    return ['name' => $listener, 'queued' => $queued];
                })->values()->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    protected function shouldIgnore(string $eventName): bool
    {
        return $this->eventIsIgnored($eventName) ||
            (static::$EventsFrameworkIgnore && $this->eventIsFiredByTheFramework($eventName));
    }

    protected function eventIsFiredByTheFramework(string $eventName): bool
    {
        return Str::is(
            [
                'Illuminate\\*',
                'Laravel\\Octane\\*',
                'Laravel\\Horizon\\*',    // Todos os eventos internos do Horizon
                'Laravel\\Telescope\\*', // Todos os eventos internos do Telescope
                'Laravel\\Sanctum\\Events\\*', // TokenAuthenticated: um por request autenticado
                'Laravel\\Pulse\\*',
                'Laravel\\Scout\\Events\\ModelsImported',
                'eloquent*',
                'bootstrapped*',
                'bootstrapping*',
                'creating*',
                'composing*',
            ],
            $eventName
        );
    }

    protected function eventIsIgnored(string $eventName): bool
    {
        // Eventos do próprio monitoring (auditoria, alertas, relatórios):
        // gravá-los na tabela seria log do log.
        if (str_starts_with($eventName, 'RiseTechApps\\Monitoring\\Events\\')) {
            return true;
        }

        return Str::is($this->options['ignore'] ?? [], $eventName);
    }
}
