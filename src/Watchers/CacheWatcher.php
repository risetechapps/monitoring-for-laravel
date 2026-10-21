<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Watchers;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Support\Counters;

class CacheWatcher extends Watcher
{
    /**
     * Registra os ouvintes para eventos de cache.
     * @param \Illuminate\Contracts\Foundation\Application $app
     */
    public function register($app): void
    {
        // Eventos de hit/miss
        if ($this->options['track_hits'] ?? true) {
            $app->make('events')->listen(CacheHit::class, $this->recordCacheHit(...));
        }

        if ($this->options['track_misses'] ?? true) {
            $app->make('events')->listen(CacheMissed::class, $this->recordCacheMiss(...));
        }

        // Eventos de escrita e deleção
        $app->make('events')->listen(KeyWritten::class, $this->recordCacheWrite(...));
        $app->make('events')->listen(KeyForgotten::class, $this->recordCacheDelete(...));
    }

    public function recordCacheHit(CacheHit $event): void
    {
        $this->record('hit', $event->key, $event->storeName, ['hit' => true]);
    }

    public function recordCacheMiss(CacheMissed $event): void
    {
        $this->record('miss', $event->key, $event->storeName, ['hit' => false]);
    }

    public function recordCacheWrite(KeyWritten $event): void
    {
        $this->record('write', $event->key, $event->storeName, [
            'ttl_seconds' => $event->seconds,
            'tags' => $event->tags,
        ]);
    }

    public function recordCacheDelete(KeyForgotten $event): void
    {
        $this->record('delete', $event->key, $event->storeName);
    }

    /**
     * mode=counters (padrão): soma em Support\Counters (por operação e por
     * chave normalizada) — uma request com Redis faz centenas de operações, e
     * cada uma era uma linha no banco. mode=entries: uma linha por operação.
     */
    private function record(string $operation, string $key, ?string $store, array $extra = []): void
    {
        if ($this->shouldIgnoreKey($key)) {
            return;
        }

        if (($this->options['mode'] ?? 'counters') !== 'entries') {
            Counters::increment('cache', $operation);
            Counters::increment('cache', $operation . '|' . Counters::normalizeKey($key));

            return;
        }

        $entry = IncomingEntry::make([
            'operation' => $operation,
            'key' => $key,
            'store' => $store ?? config('cache.default'),
            ...$extra,
        ])->tags(["cache:{$operation}", "cache_key:{$key}"]);

        Monitoring::recordCache($entry);
    }

    /**
     * Verifica se uma chave deve ser ignorada.
     */
    private function shouldIgnoreKey(string $key): bool
    {
        // Chaves do próprio monitoring (métricas, contadores, marcas de exceção):
        // sempre, mesmo que a aplicação troque ignore_keys — senão o flush dos
        // contadores gera contadores.
        if (str_starts_with($key, 'monitoring:')) {
            return true;
        }

        $ignoreKeys = $this->options['ignore_keys'] ?? [];

        foreach ($ignoreKeys as $pattern) {
            if (str_contains($key, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }
}
