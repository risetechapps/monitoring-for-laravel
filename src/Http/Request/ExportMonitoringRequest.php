<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** POST /monitoring/export */
class ExportMonitoringRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'format'       => ['nullable', 'in:csv,json,CSV,JSON'],
            'type'         => ['nullable', 'string', 'max:50'],
            'user_id'      => ['nullable', 'string', 'max:191'],
            'batch_id'     => ['nullable', 'string', 'max:64'],
            'from'         => self::day(),
            'to'           => self::dayAfterFrom($this),
            'tags'         => ['nullable', 'array'],
            'tags.*'       => [self::scalar()],
            'expand_batch' => ['nullable', 'boolean'],
        ];
    }
}
