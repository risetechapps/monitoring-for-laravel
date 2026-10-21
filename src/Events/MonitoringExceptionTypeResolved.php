<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Todas as exceções pendentes de uma classe foram resolvidas de uma vez
 * (POST /monitoring/resolve-exception).
 */
class MonitoringExceptionTypeResolved
{
    public function __construct(
        public readonly ?Authenticatable $user,
        public readonly string $exceptionClass,
        public readonly int $count,
    ) {}
}
