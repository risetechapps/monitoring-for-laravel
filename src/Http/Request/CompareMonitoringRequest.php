<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** GET /monitoring/compare */
class CompareMonitoringRequest extends MonitoringRequest
{
    /** Janela de cada período: [início, fim] em dias atrás de agora. */
    public const array PERIODS = [
        'last_24_hours'     => [1, 0],
        '24h'               => [1, 0],
        'last_7_days'       => [7, 0],
        '7d'                => [7, 0],
        'last_30_days'      => [30, 0],
        '30d'               => [30, 0],
        'previous_24_hours' => [2, 1],
        'previous_7_days'   => [14, 7],
        'previous_30_days'  => [60, 30],
    ];

    public function rules(): array
    {
        $periods = 'in:' . implode(',', array_keys(self::PERIODS));

        return [
            'period1' => ['nullable', $periods],
            'period2' => ['nullable', $periods],
            'type'    => ['nullable', 'string', 'max:50'],
        ];
    }
}
