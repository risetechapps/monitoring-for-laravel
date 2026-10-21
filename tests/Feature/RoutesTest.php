<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Tests\TestCase;

/** As rotas expõem logs da aplicação inteira: autenticadas por padrão. */
class RoutesTest extends TestCase
{
    public function test_routes_require_authentication_by_default(): void
    {
        Monitoring::routes();

        $this->getJson('/monitoring')->assertUnauthorized();
        $this->getJson('/monitoring/user/1')->assertUnauthorized();
    }

    public function test_without_authorize_every_route_requires_view_monitoring(): void
    {
        Monitoring::routes();

        foreach (['monitoring.index', 'monitoring.export', 'monitoring.resolve', 'monitoring.show', 'monitoring.metrics'] as $name) {
            $this->assertContains('can:viewMonitoring', $this->middlewareOf($name), $name);
        }
    }

    public function test_without_authorize_a_logged_in_user_is_denied_by_default(): void
    {
        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');

        // Antes: qualquer usuário autenticado lia e exportava os logs.
        $this->getJson('/monitoring')->assertForbidden();
        $this->postJson('/monitoring/export')->assertForbidden();
    }

    public function test_the_application_opens_access_by_redefining_the_gate(): void
    {
        Gate::define('viewMonitoring', fn ($user) => $user->id === 7);

        Monitoring::routes();

        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');
        $this->getJson('/monitoring')->assertOk();

        $this->actingAs(new GenericUser(['id' => 8]), 'sanctum');
        $this->getJson('/monitoring')->assertForbidden();
    }

    public function test_rate_limits_are_on_by_default_with_tighter_limits_on_heavy_routes(): void
    {
        Monitoring::routes();

        $throttles = fn (string $name) => array_values(array_filter($this->middlewareOf($name), fn ($m) => str_starts_with($m, 'throttle:')));

        $this->assertSame(['throttle:120,1,monitoring'], $throttles('monitoring.index'));
        $this->assertSame(['throttle:120,1,monitoring'], $throttles('monitoring.show'));
        $this->assertSame(['throttle:120,1,monitoring', 'throttle:10,1,monitoring-export'], $throttles('monitoring.export'));
        $this->assertSame(['throttle:120,1,monitoring', 'throttle:30,1,monitoring-search'], $throttles('monitoring.search'));
    }

    public function test_rate_limits_can_be_changed_or_disabled(): void
    {
        config(['monitoring.routes.rate_limit_search' => null]);

        Monitoring::routes(['rate_limit' => '300,1', 'rate_limit_export' => null]);

        $throttles = fn (string $name) => array_values(array_filter($this->middlewareOf($name), fn ($m) => str_starts_with($m, 'throttle:')));

        $this->assertSame(['throttle:300,1,monitoring'], $throttles('monitoring.export'));
        $this->assertSame(['throttle:300,1,monitoring'], $throttles('monitoring.search'));
    }

    public function test_invalid_rate_limit_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Monitoring::routes(['rate_limit' => '120 por minuto']);
    }

    public function test_export_answers_429_after_its_own_limit_without_blocking_reads(): void
    {
        config(['monitoring.routes.rate_limit_export' => '2,1']);
        Gate::define('viewMonitoring', fn ($user) => true);

        Monitoring::routes();
        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');

        // Sem registros o export responde 404 — o limite conta a requisição mesmo assim.
        $this->postJson('/monitoring/export')->assertNotFound();
        $this->postJson('/monitoring/export')->assertNotFound();
        $this->postJson('/monitoring/export')->assertStatus(429)->assertHeader('Retry-After');

        // O contador do export é próprio: a leitura segue liberada.
        $this->getJson('/monitoring')->assertOk();
    }

    public function test_string_authorize_applies_the_same_ability_to_every_route(): void
    {
        Monitoring::routes(['authorize' => 'monitoring']);

        foreach (['monitoring.index', 'monitoring.export', 'monitoring.resolve', 'monitoring.show'] as $name) {
            $this->assertContains('can:monitoring', $this->middlewareOf($name), $name);
        }
    }

    public function test_map_authorize_applies_one_ability_per_action(): void
    {
        Monitoring::routes(['authorize' => [
            'view'    => 'monitoring',
            'resolve' => 'monitoring.resolve',
            'export'  => 'monitoring.export',
        ]]);

        $expected = [
            'monitoring.index'                  => 'can:monitoring',
            'monitoring.search'                 => 'can:monitoring',
            'monitoring.tags'                   => 'can:monitoring',
            'monitoring.timeline'               => 'can:monitoring',
            'monitoring.exceptions.unresolved'  => 'can:monitoring',
            'monitoring.show'                   => 'can:monitoring',
            'monitoring.export'                 => 'can:monitoring.export',
            'monitoring.resolve'                => 'can:monitoring.resolve',
            'monitoring.unresolve'              => 'can:monitoring.resolve',
            'monitoring.exceptions.resolve-type' => 'can:monitoring.resolve',
        ];

        foreach ($expected as $name => $ability) {
            $can = array_values(array_filter($this->middlewareOf($name), fn ($m) => str_starts_with($m, 'can:')));
            $this->assertSame([$ability], $can, $name);
        }
    }

    public function test_view_permission_does_not_grant_export_or_resolve(): void
    {
        Gate::define('monitoring', fn () => true);
        Gate::define('monitoring.export', fn () => false);
        Gate::define('monitoring.resolve', fn () => false);

        Monitoring::routes(['authorize' => [
            'view'    => 'monitoring',
            'resolve' => 'monitoring.resolve',
            'export'  => 'monitoring.export',
        ]]);

        $this->actingAs(new GenericUser(['id' => 7]), 'sanctum');

        $this->getJson('/monitoring')->assertOk();
        $this->postJson('/monitoring/export')->assertForbidden();
        $this->postJson('/monitoring/' . Str::uuid() . '/resolve')->assertForbidden();
        $this->postJson('/monitoring/resolve-exception', ['exception_class' => 'X'])->assertForbidden();
    }

    public function test_missing_actions_fall_back_to_view(): void
    {
        Monitoring::routes(['authorize' => ['view' => 'monitoring']]);

        $this->assertContains('can:monitoring', $this->middlewareOf('monitoring.export'));
        $this->assertContains('can:monitoring', $this->middlewareOf('monitoring.resolve'));
    }

    public function test_map_without_view_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Monitoring::routes(['authorize' => ['export' => 'monitoring.export']]);
    }

    public function test_unknown_action_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Monitoring::routes(['authorize' => ['view' => 'monitoring', 'delete' => 'x']]);
    }

    /** @return array<int, string> */
    private function middlewareOf(string $name): array
    {
        Route::getRoutes()->refreshNameLookups();

        return Route::getRoutes()->getByName($name)->gatherMiddleware();
    }
}
