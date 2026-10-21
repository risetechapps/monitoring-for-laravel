<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;

/** Rotas do painel, estado do monitoring entre requests e merge de tags. */
class ControllerAndStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sem `authorize` as rotas exigem viewMonitoring, que nega por padrão.
        Gate::define('viewMonitoring', fn ($user) => true);
        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');
    }

    public function test_monitoring_routes_do_not_leave_monitoring_disabled_for_the_next_request(): void
    {
        $this->assertTrue(Monitoring::isEnabled());

        $this->getJson('/monitoring/' . Str::uuid())->assertNotFound();

        // Octane/FrankenPHP: o mesmo processo atende o próximo request.
        $this->assertTrue(Monitoring::isEnabled());
    }

    public function test_show_returns_404_for_unknown_event(): void
    {
        $this->getJson('/monitoring/' . Str::uuid())
            ->assertNotFound()
            ->assertJson(['message' => 'Evento não encontrado.']);
    }

    public function test_resolved_by_is_the_authenticated_user_not_the_request_body(): void
    {
        $id = (string) Str::orderedUuid();

        DB::table('monitoring')->insert([
            'id' => $id,
            'uuid' => (string) Str::uuid(),
            'batch_id' => (string) Str::uuid(),
            'type' => 'exception',
            'content' => json_encode(['class' => 'RuntimeException']),
            'tags' => json_encode([]),
            'created_at' => now()->toDateTimeString(),
        ]);

        $this->postJson("/monitoring/{$id}/resolve", ['resolved_by' => 'outra-pessoa'])->assertOk();

        $this->assertSame('7', DB::table('monitoring')->where('id', $id)->value('resolved_by'));
    }

    public function test_kept_headers_come_from_config(): void
    {
        $headers = fn () => json_decode(
            IncomingEntry::make(['headers' => ['accept' => 'json', 'x-contexto' => 'abc', 'x-outro' => 'z']])->type('request')->toArray()['content'],
            true
        )['headers'];

        $this->assertSame(['accept' => 'json'], $headers());

        config(['monitoring.kept_headers' => ['accept', 'X-Contexto']]);

        $this->assertSame(['accept' => 'json', 'x-contexto' => 'abc'], $headers());
    }

    public function test_named_tags_with_equal_values_are_all_kept(): void
    {
        $entry = IncomingEntry::make([])
            ->type('log')
            ->tags(['metric:gauge', 'metric:gauge'])
            ->tags(['conta_id' => '1', 'user_id' => '1', 'status' => '1']);

        $this->assertSame(
            ['metric:gauge', 'conta_id' => '1', 'user_id' => '1', 'status' => '1'],
            $entry->toArray()['tags']
        );
    }
}
