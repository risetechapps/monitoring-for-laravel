<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

/** GET /monitoring/timeline/{tag}/{value} */
class TimelineMonitoringRequest extends MonitoringRequest
{
    /** Períodos aceitos (ver MonitoringRepository::parsePeriod). */
    public const array PERIODS = [
        '1 hour', '6 hours', '12 hours', '24 hours', '1 day',
        '7 days', '1 week', '30 days', '1 month', '90 days', '3 months',
    ];

    public function rules(): array
    {
        return [
            'period' => ['nullable', 'in:' . implode(',', self::PERIODS)],
        ];
    }
}
