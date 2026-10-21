<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** GET /monitoring — listagem paginada. */
class IndexMonitoringRequest extends MonitoringRequest
{
    public function rules(): array
    {
        return [
            'type'           => ['nullable', 'string', 'max:50'],
            'from'           => self::day(),
            'to'             => self::dayAfterFrom($this),
            'unresolved'     => self::flag(),
            'search'         => ['nullable', 'string', 'max:200'],
            'tags'           => ['nullable', 'array'],
            'tags.*'         => ['nullable', 'string', 'max:200'],
            'sort_column'    => ['nullable', 'in:created_at,type'],
            'sort'           => ['nullable', 'in:created_at,type'],
            'sort_direction' => ['nullable', 'in:asc,desc,ASC,DESC'],
            'order'          => ['nullable', 'in:asc,desc,ASC,DESC'],
            'page'           => ['nullable', 'integer', 'min:1'],
            // Sem max: acima do teto (200) o repositório limita, não recusa.
            'pagesize'       => ['nullable', 'integer', 'min:1'],
            'per_page'       => ['nullable', 'integer', 'min:1'],
        ];
    }
}
