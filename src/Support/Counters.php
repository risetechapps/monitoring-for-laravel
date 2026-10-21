<?php

namespace RiseTechApps\Monitoring\Support;

/**
 * Contadores agregados por hora, no cache do monitoring — no lugar de uma
 * linha no banco por operação de cache ou checagem de permissão.
 *
 * increment() só soma num array do processo; flush() (fim do request/job, via
 * Monitoring::flushAll) manda tudo de uma vez: no Redis, um HINCRBY por campo
 * num pipeline, num hash por grupo e hora com TTL. Em outros stores, um
 * increment por chave e uma lista dos campos da hora.
 */
final class Counters
{
    /** Horas guardadas no cache. */
    public const int RETENTION_HOURS = 168;

    private const string PREFIX = 'monitoring:counters:';

    /** group => field => n, ainda não enviados. */
    private static array $pending = [];

    public static function increment(string $group, string $field, int $by = 1): void
    {
        self::$pending[$group][$field] = (self::$pending[$group][$field] ?? 0) + $by;
    }

    public static function flush(): void
    {
        if (self::$pending === []) {
            return;
        }

        $pending = self::$pending;
        self::$pending = [];
        $hour = self::hour(time());

        try {
            $redis = MonitoringCache::redis();

            if ($redis !== null) {
                [$connection, $prefix] = $redis;

                $connection->pipeline(function ($pipe) use ($pending, $prefix, $hour) {
                    foreach ($pending as $group => $fields) {
                        $key = $prefix . self::PREFIX . $group . ':' . $hour;

                        foreach ($fields as $field => $count) {
                            $pipe->hincrby($key, (string) $field, $count);
                        }

                        $pipe->expire($key, self::RETENTION_HOURS * 3600);
                    }
                });

                return;
            }

            $cache = MonitoringCache::store();
            $ttl = now()->addHours(self::RETENTION_HOURS);

            foreach ($pending as $group => $fields) {
                $base = self::PREFIX . $group . ':' . $hour;
                $known = (array) $cache->get($base . ':fields', []);

                foreach ($fields as $field => $count) {
                    $cache->add($base . ':' . $field, 0, $ttl);
                    $cache->increment($base . ':' . $field, $count);
                    $known[$field] = true;
                }

                $cache->put($base . ':fields', $known, $ttl);
            }
        } catch (\Throwable) {
            // Contador é estatística: cache fora não derruba nada.
        }
    }

    /**
     * Totais do grupo nas últimas $hours horas (incluindo a atual).
     *
     * @return array<string, int> field => total, do maior para o menor
     */
    public static function totals(string $group, int $hours = 24): array
    {
        $hours = max(1, min($hours, self::RETENTION_HOURS));
        $now = time();
        $totals = [];

        try {
            for ($i = 0; $i < $hours; $i++) {
                foreach (self::hourFields($group, self::hour($now - $i * 3600)) as $field => $count) {
                    $totals[$field] = ($totals[$field] ?? 0) + (int) $count;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        arsort($totals);

        return $totals;
    }

    /** @return array<string, int|string> campos de uma hora do grupo */
    private static function hourFields(string $group, string $hour): array
    {
        $redis = MonitoringCache::redis();

        if ($redis !== null) {
            [$connection, $prefix] = $redis;

            return (array) $connection->hgetall($prefix . self::PREFIX . $group . ':' . $hour);
        }

        $cache = MonitoringCache::store();
        $base = self::PREFIX . $group . ':' . $hour;
        $fields = [];

        foreach (array_keys((array) $cache->get($base . ':fields', [])) as $field) {
            $fields[$field] = $cache->get($base . ':' . $field, 0);
        }

        return $fields;
    }

    /**
     * Chave de cache sem a parte variável: `pedido:123`, `user.9f1c…` →
     * `pedido:*`, `user.*`. Sem isso cada id viraria um campo do hash.
     */
    public static function normalizeKey(string $key): string
    {
        $key = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '*', $key);
        $key = (string) preg_replace('/\b[0-9a-f]{32,64}\b/i', '*', $key);
        $key = (string) preg_replace('/\d+/', '*', $key);

        return mb_substr($key, 0, 120);
    }

    /** Descarta o que não foi enviado (testes). */
    public static function reset(): void
    {
        self::$pending = [];
    }

    private static function hour(int $timestamp): string
    {
        return date('YmdH', $timestamp);
    }
}
