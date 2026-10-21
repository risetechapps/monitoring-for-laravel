<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;

/** Form Requests das rotas, /compare, /metrics e IDs inválidos. */
class HttpValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sem `authorize` as rotas exigem viewMonitoring, que nega por padrão.
        Gate::define('viewMonitoring', fn ($user) => true);
        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');
    }

    public function test_validation_errors_are_json_422_even_without_accept_header(): void
    {
        // get(), não getJson(): sem Accept: application/json o FormRequest
        // padrão redirecionaria (302).
        $this->get('/monitoring/search')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);
    }

    public function test_index_rejects_invalid_filters(): void
    {
        $this->getJson('/monitoring?from=31/01/2025')->assertJsonValidationErrors(['from']);
        $this->getJson('/monitoring?sort_column=password')->assertJsonValidationErrors(['sort_column']);
        $this->getJson('/monitoring?from=2025-02-01&to=2025-01-01')->assertJsonValidationErrors(['to']);
        $this->getJson('/monitoring?to=2025-01-01')->assertOk();
        $this->getJson('/monitoring?unresolved=true&pagesize=25&sort_column=type&sort_direction=asc')->assertOk();
    }

    public function test_body_endpoints_validate_their_payload(): void
    {
        $this->postJson('/monitoring/tags', ['tags' => []])->assertJsonValidationErrors(['tags']);
        $this->postJson('/monitoring/tags', ['tags' => ['a' => ['nested']]])->assertJsonValidationErrors(['tags.a']);
        $this->postJson('/monitoring/export', ['format' => 'xml'])->assertJsonValidationErrors(['format']);
        $this->postJson('/monitoring/resolve-exception', [])->assertJsonValidationErrors(['exception_class']);
        $this->getJson('/monitoring/timeline/pedido_id/1?period=2%20years')->assertJsonValidationErrors(['period']);
        $this->getJson('/monitoring/compare?period1=ontem')->assertJsonValidationErrors(['period1']);
    }

    public function test_non_uuid_ids_are_not_found(): void
    {
        $this->getJson('/monitoring/nao-e-uuid')->assertNotFound();
        $this->postJson('/monitoring/nao-e-uuid/resolve')->assertNotFound();
        $this->postJson('/monitoring/nao-e-uuid/unresolve')->assertNotFound();
    }

    public function test_compare_counts_the_previous_window(): void
    {
        $this->row(now()->subDay());
        $this->row(now()->subDays(2));
        $this->row(now()->subDays(10));
        $this->row(now()->subDays(20));

        $this->getJson('/monitoring/compare')
            ->assertOk()
            ->assertJsonPath('data.period1.data.total', 2)
            // previous_7_days = 14 a 7 dias atrás. Antes contava sempre 0.
            ->assertJsonPath('data.period2.data.total', 1)
            ->assertJsonPath('data.changes.total_percent', 100);
    }

    public function test_metrics_endpoint_returns_aggregates_and_percentiles(): void
    {
        foreach ([10, 20, 30] as $value) {
            $this->row(now(), 'metric', ['metric_name' => 'checkout_ms', 'value' => $value]);
        }

        $this->getJson('/monitoring/metrics/checkout_ms?period=1%20hour')
            ->assertOk()
            ->assertJsonPath('data.name', 'checkout_ms')
            ->assertJsonPath('data.count', 3)
            ->assertJsonPath('data.p50', 20)
            ->assertJsonPath('data.p95', 30);

        $this->getJson('/monitoring/metrics/checkout_ms?period=amanha')->assertJsonValidationErrors(['period']);
    }

    private function row(\DateTimeInterface $at, string $type = 'log', array $content = []): void
    {
        DB::table('monitoring')->insert([
            'id' => (string) Str::orderedUuid(),
            'uuid' => (string) Str::uuid(),
            'batch_id' => (string) Str::uuid(),
            'type' => $type,
            'content' => json_encode((object) $content),
            'tags' => json_encode([]),
            'created_at' => $at->format('Y-m-d H:i:s'),
        ]);
    }
}
