<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

use RiseTechApps\Monitoring\Support\Counters;

/** GET /monitoring/counters/{group}?hours=24&limit=50 */
class CountersMonitoringRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'group' => ['required', 'string', 'in:cache,gate'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:' . Counters::RETENTION_HOURS],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }

    /** O grupo vem da rota. */
    public function validationData(): array
    {
        return array_merge($this->all(), ['group' => $this->route('group')]);
    }
}
