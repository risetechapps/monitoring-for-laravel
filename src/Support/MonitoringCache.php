<?php

namespace RiseTechApps\Monitoring\Support;

use Illuminate\Contracts\Cache\Repository;

/**
 * Store de cache do monitoring (`monitoring.cache_store`), sem o prefixo de
 * contexto da aplicação: métrica, contador e marca de exceção são do serviço,
 * não de quem fez a requisição.
 *
 * `CacheManager::resolve()` monta o store direto da config — mas um novo a
 * cada chamada (o store em cache do manager é o com prefixo). Por isso a
 * instância fica no container: uma por aplicação/worker, não uma por métrica.
 */
final class MonitoringCache
{
    private const string BINDING = 'monitoring.cache';

    public static function store(): Repository
    {
        $app = app();

        if (!$app->bound(self::BINDING)) {
            $store = config('monitoring.cache_store') ?: config('cache.default');

            try {
                $repository = $app['cache']->resolve($store);
            } catch (\Throwable) {
                $repository = $app['cache']->store();
            }

            $app->instance(self::BINDING, $repository);
        }

        return $app->make(self::BINDING);
    }

    /**
     * Conexão Redis + prefixo do store, quando ele é Redis (para EVAL/HINCRBY
     * atômicos). null em outros stores.
     *
     * @return array{0: \Illuminate\Redis\Connections\Connection, 1: string}|null
     */
    public static function redis(): ?array
    {
        try {
            $store = self::store()->getStore();

            if ($store instanceof \Illuminate\Cache\RedisStore) {
                return [$store->connection(), $store->getPrefix()];
            }
        } catch (\Throwable) {
        }

        return null;
    }
}
