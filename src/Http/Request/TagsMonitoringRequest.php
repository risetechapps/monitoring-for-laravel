<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** POST /monitoring/tags — body {"tags": {"chave": "valor"}} */
class TagsMonitoringRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'tags'   => ['required', 'array', 'min:1'],
            'tags.*' => [self::scalar()],
        ];
    }
}
