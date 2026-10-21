<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** GET /monitoring/search */
class SearchMonitoringRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'q'    => ['required', 'string', 'max:200'],
            'type' => ['nullable', 'string', 'max:50'],
            // Janela da busca: limita o range antes do LIKE rodar.
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ];
    }
}
