<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** POST /monitoring/resolve-exception — body {"exception_class": "..."} */
class ResolveExceptionTypeRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'exception_class' => ['required', 'string', 'max:255'],
        ];
    }
}
