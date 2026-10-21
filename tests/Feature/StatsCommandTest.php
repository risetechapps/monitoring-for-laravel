<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use RiseTechApps\Monitoring\Tests\TestCase;
use RiseTechApps\Monitoring\Watchers;

/** monitoring:stats e o aviso de volume do monitoring:diagnose. */
class StatsCommandTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Como um config publicado antigo: event ligado, cache em entries.
        $app['config']->set('monitoring.watchers.' . Watchers\EventWatcher::class, ['enabled' => true]);
        $app['config']->set('monitoring.watchers.' . Watchers\CacheWatcher::class, ['enabled' => true, 'options' => ['mode' => 'entries']]);
    }

    public function test_stats_command_prints_volume_and_warnings(): void
    {
        logglyInfo()->log('um log');
        \RiseTechApps\Monitoring\Monitoring::flushAll();

        $this->artisan('monitoring:stats')
            ->expectsOutputToContain('Por tipo')
            ->expectsOutputToContain('EventWatcher ligado')
            ->expectsOutputToContain('CacheWatcher em mode=entries')
            ->assertSuccessful();
    }

    public function test_stats_json(): void
    {
        $this->artisan('monitoring:stats', ['--json' => true, '--all' => true])
            ->expectsOutputToContain('"by_type"')
            ->assertSuccessful();
    }

    public function test_diagnose_warns_about_high_volume_watchers(): void
    {
        $this->artisan('monitoring:diagnose')
            ->expectsOutputToContain('EventWatcher ligado')
            ->expectsOutputToContain('monitoring:stats');
    }
}
