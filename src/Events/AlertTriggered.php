<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Events;

use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Services\Alerts\AlertMessage;

/**
 * Evento disparado quando um alerta é acionado.
 *
 * Ouvindo este evento, você pode:
 * - Enviar notificações customizadas (Telegram, PagerDuty, etc.)
 * - Logar em sistemas externos
 * - Executar ações corretivas automáticas
 * - Modificar o comportamento padrão
 *
 * $type: exception, request, job, query (por entrada) ou exception_rate,
 * job_failure_rate, slow_query_rate, error_rate, volume (por taxa — o
 * content traz count/limit/window). $context: key, subject, message,
 * thresholds, timestamp.
 */
class AlertTriggered
{
    /**
     * Indica se o alerta foi processado (evita duplicidade).
     *
     * @var bool
     */
    public bool $handled = false;

    public function __construct(public string $type, public IncomingEntry $entry, public array $context = []
    )
    {
    }

    /**
     * Marca o alerta como processado.
     */
    public function markAsHandled(): void
    {
        $this->handled = true;
    }

    /**
     * Mensagem do alerta (a mesma enviada aos canais padrão).
     */
    public function formatMessage(): string
    {
        return (string) ($this->context['message'] ?? AlertMessage::for($this->type, $this->entry)['text']);
    }
}
