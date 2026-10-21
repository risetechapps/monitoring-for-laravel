<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use RiseTechApps\Monitoring\Tests\TestCase;

/** Comandos agendados pelo provider. */
class ScheduleTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.retention.auto_schedule', true);
        $app['config']->set('monitoring.retention.keep_unresolved', true);
    }

    /** @return array<int, string> */
    private function commands(): array
    {
        return array_map(fn ($event) => (string) $event->command, app(Schedule::class)->events());
    }

    public function test_scheduled_retention_respects_keep_unresolved(): void
    {
        // Antes o agendamento não passava a flag: exceção não resolvida era apagada.
        $retention = array_values(array_filter($this->commands(), fn ($c) => str_contains($c, 'monitoring:retention')));

        $this->assertCount(1, $retention);
        $this->assertStringContainsString('--keep-unresolved', $retention[0]);
    }

    public function test_partition_maintenance_is_scheduled(): void
    {
        $this->assertNotEmpty(array_filter($this->commands(), fn ($c) => str_contains($c, 'monitoring:partition --maintain')));
    }
}
