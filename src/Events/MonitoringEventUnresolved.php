<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Events;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A resolução de um evento foi desfeita (POST /monitoring/{id}/unresolve).
 *
 * O unresolve zera `resolved_by`/`resolved_at`: sem este evento, quem tinha
 * resolvido e quem desfez se perdem.
 */
class MonitoringEventUnresolved
{
    public function __construct(
        public readonly ?Authenticatable $user,
        public readonly string $eventId,
    ) {}
}
