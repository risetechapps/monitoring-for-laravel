<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** GET /monitoring/metrics/{name}?period=1 hour */
class MetricsMonitoringRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'name'   => ['required', 'string', 'max:100'],
            // "<n> <unidade>": 15 minutes, 1 hour, 7 days, 2 weeks, 1 month
            'period' => ['nullable', 'regex:/^\d{1,4} ?(minute|hour|day|week|month)s?$/'],
        ];
    }

    /** O nome vem da rota. */
    public function validationData(): array
    {
        return array_merge($this->all(), ['name' => $this->route('name')]);
    }
}
