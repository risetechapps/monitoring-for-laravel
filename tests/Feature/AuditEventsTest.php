<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Events\MonitoringEntriesRedacted;
use RiseTechApps\Monitoring\Events\MonitoringEventResolved;
use RiseTechApps\Monitoring\Events\MonitoringEventUnresolved;
use RiseTechApps\Monitoring\Events\MonitoringExceptionTypeResolved;
use RiseTechApps\Monitoring\Events\MonitoringExported;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;
use RiseTechApps\Monitoring\Watchers\EventWatcher;

/** Ações sensíveis disparam eventos para a aplicação auditar. */
class AuditEventsTest extends TestCase
{
    private const array AUDIT_EVENTS = [
        MonitoringExported::class,
        MonitoringEventResolved::class,
        MonitoringEventUnresolved::class,
        MonitoringExceptionTypeResolved::class,
        MonitoringEntriesRedacted::class,
    ];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('monitoring.watchers.' . EventWatcher::class, ['enabled' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('viewMonitoring', fn ($user) => true);
        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');
    }

    public function test_http_export_reports_who_exported_what_and_how_many_rows(): void
    {
        Event::fake(self::AUDIT_EVENTS);
        $this->row('request', ['uri' => '/a']);
        $this->row('request', ['uri' => '/b']);

        $this->postJson('/monitoring/export', ['type' => 'request', 'format' => 'json'])->streamedContent();

        Event::assertDispatched(MonitoringExported::class, fn (MonitoringExported $e) => $e->user?->getAuthIdentifier() === 7
            && $e->filters === ['type' => 'request']
            && $e->format === 'json'
            && $e->rows === 2
            && $e->source === 'http');
    }

    public function test_resolve_and_unresolve_report_the_user_and_the_event(): void
    {
        Event::fake(self::AUDIT_EVENTS);
        $id = $this->row('exception', ['class' => 'RuntimeException']);

        $this->postJson("/monitoring/{$id}/resolve")->assertOk();
        $this->postJson("/monitoring/{$id}/unresolve")->assertOk();

        Event::assertDispatched(MonitoringEventResolved::class, fn ($e) => $e->eventId === $id && $e->user?->getAuthIdentifier() === 7);
        Event::assertDispatched(MonitoringEventUnresolved::class, fn ($e) => $e->eventId === $id && $e->user?->getAuthIdentifier() === 7);
    }

    public function test_nothing_is_reported_when_the_event_does_not_exist(): void
    {
        Event::fake(self::AUDIT_EVENTS);

        $this->postJson('/monitoring/' . Str::uuid() . '/resolve')->assertNotFound();

        Event::assertNotDispatched(MonitoringEventResolved::class);
    }

    public function test_bulk_resolve_reports_the_class_and_the_count(): void
    {
        Event::fake(self::AUDIT_EVENTS);

        // resolveExceptionType filtra por content.class (JSON) — no SQLite o
        // dialeto é o do JsonSql; aqui basta o evento com a contagem devolvida.
        $this->postJson('/monitoring/resolve-exception', ['exception_class' => 'App\\Exceptions\\PaymentException'])->assertOk();

        Event::assertDispatched(MonitoringExceptionTypeResolved::class, fn ($e) => $e->exceptionClass === 'App\\Exceptions\\PaymentException'
            && is_int($e->count)
            && $e->user?->getAuthIdentifier() === 7);
    }

    public function test_console_export_is_reported_without_user(): void
    {
        Event::fake(self::AUDIT_EVENTS);
        Storage::fake('local');
        $this->row('request', ['uri' => '/a']);

        $this->artisan('monitoring:export', ['--format' => 'csv', '--output' => 'local'])->assertSuccessful();

        Event::assertDispatched(MonitoringExported::class, fn ($e) => $e->user === null && $e->rows === 1 && $e->source === 'console');
    }

    public function test_redact_reports_what_it_changed(): void
    {
        Event::fake(self::AUDIT_EVENTS);
        $this->row('log', ['password' => 'segredo']);
        $this->row('log', ['message' => 'nada sensível']);

        $this->artisan('monitoring:redact', ['--dry-run' => true])->assertSuccessful();
        $this->artisan('monitoring:redact', ['--force' => true, '--days' => 30])->assertSuccessful();

        Event::assertDispatched(MonitoringEntriesRedacted::class, fn ($e) => $e->dryRun && $e->changed === 1 && $e->days === null);
        Event::assertDispatched(MonitoringEntriesRedacted::class, fn ($e) => !$e->dryRun && $e->changed === 1 && $e->days === 30);
    }

    public function test_audit_events_are_not_recorded_as_monitoring_entries(): void
    {
        // A aplicação ouve o evento (como faria para auditar)...
        Event::listen(MonitoringExported::class, fn () => null);

        event(new MonitoringExported(null, [], 'csv', 0, 'console'));
        Monitoring::flushAll();

        // ...mas o EventWatcher (ligado neste teste) não o grava: seria log do log.
        $names = array_column(array_column($this->storedEntries(EntryType::EVENT), 'content'), 'name');
        $this->assertNotContains(MonitoringExported::class, $names);
    }

    private function row(string $type, array $content): string
    {
        $id = (string) Str::orderedUuid();

        DB::table('monitoring')->insert([
            'id' => $id,
            'uuid' => (string) Str::uuid(),
            'batch_id' => (string) Str::uuid(),
            'type' => $type,
            'content' => json_encode($content),
            'tags' => json_encode([]),
            'created_at' => now()->toDateTimeString(),
        ]);

        return $id;
    }
}
