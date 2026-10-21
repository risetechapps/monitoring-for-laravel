<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Logs foram exportados (POST /monitoring/export ou `monitoring:export`).
 *
 * Disparado ao FIM da transmissão — só então a quantidade de linhas é
 * conhecida. O package não grava auditoria: a aplicação ouve este evento e
 * registra onde quiser.
 */
class MonitoringExported
{
    /**
     * @param Authenticatable|null $user   null no comando de console
     * @param array<string, mixed> $filters filtros aplicados
     * @param string               $source  'http' ou 'console'
     */
    public function __construct(
        public readonly ?Authenticatable $user,
        public readonly array $filters,
        public readonly string $format,
        public readonly int $rows,
        public readonly string $source = 'http',
    ) {}
}
