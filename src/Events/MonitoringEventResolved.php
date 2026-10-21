<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Um evento do monitoring foi marcado como resolvido (POST /monitoring/{id}/resolve).
 *
 * A tabela guarda só o último `resolved_by`; o histórico fica com quem ouve.
 */
class MonitoringEventResolved
{
    public function __construct(
        public readonly ?Authenticatable $user,
        public readonly string $eventId,
    ) {}
}
