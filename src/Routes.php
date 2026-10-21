<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use RiseTechApps\Monitoring\Http\Controllers\MonitoringController;

class Routes
{
    /** Ações autorizáveis separadamente via `authorize` em forma de mapa. */
    public const array ABILITIES = ['view', 'resolve', 'export'];

    /**
     * Ability aplicada quando `authorize` não é informado. O provider a define
     * negando todos: sem configuração, ninguém acessa (403), em vez de qualquer
     * usuário autenticado ler e exportar os logs. Mesmo modelo do viewTelescope.
     */
    public const string DEFAULT_ABILITY = 'viewMonitoring';

    /**
     * @param array{
     *     middleware?: string|array,
     *     authorize?: string|array{view: string, resolve?: string, export?: string},
     *     rate_limit?: string|null,
     *     rate_limit_export?: string|null,
     *     rate_limit_search?: string|null,
     *     as?: string,
     * } $options
     *
     * `authorize` como string vale para todas as rotas. Como mapa, cada ação
     * tem a sua ability: `view` (leitura) é obrigatória; `resolve` e `export`
     * ausentes caem na de `view`. Sem `authorize`, vale a ability
     * `viewMonitoring` (DEFAULT_ABILITY), que nega todos até a aplicação
     * redefini-la.
     *
     * Limites de requisição ("max,minutos", por usuário — ou IP sem login):
     * `rate_limit` vale para todas as rotas; `rate_limit_export` e
     * `rate_limit_search` somam um limite próprio às rotas pesadas. Padrões em
     * `monitoring.routes`; null desliga.
     */
    public static function register(array $options = []): void
    {
        $prefix     = 'monitoring';
        // Padrão AUTENTICADO: estas rotas expõem payloads, respostas e logs de
        // toda a aplicação. Quem precisar de outro guard passa 'middleware'.
        $middleware = Arr::wrap($options['middleware'] ?? ['api', 'auth:sanctum']);
        $middleware[] = 'monitoring.disable';

        $limits = static::rateLimits($options);

        if ($limits['all'] !== null) {
            $middleware[] = $limits['all'];
        }

        $can = static::abilityMiddleware($options['authorize'] ?? null);

        $group = array_merge($options, [
            'prefix'     => $prefix,
            'middleware' => $middleware,
            'as'         => $options['as'] ?? 'monitoring.',
        ]);

        unset($group['authorize'], $group['rate_limit'], $group['rate_limit_export'], $group['rate_limit_search']);

        $search = array_filter([$limits['search']]);
        $export = array_filter([$limits['export']]);

        Route::group($group, function () use ($can, $search, $export) {
            Route::middleware($can['view'])->group(function () use ($search) {
                Route::get('/', [MonitoringController::class, 'index'])->name('index');
                Route::get('/health', [MonitoringController::class, 'health'])->name('health');
                Route::get('/search', [MonitoringController::class, 'search'])->middleware($search)->name('search');
                Route::get('/compare', [MonitoringController::class, 'compare'])->name('compare');
                Route::get('/type/{type}', [MonitoringController::class, 'types'])->name('type');
                Route::post('/tags', [MonitoringController::class, 'tags'])->name('tags');
                Route::get('/user/{userId}', [MonitoringController::class, 'byUser'])->name('user');
                Route::get('/exceptions/unresolved', [MonitoringController::class, 'unresolvedExceptions'])->name('exceptions.unresolved');
                Route::get('/metrics/{name}', [MonitoringController::class, 'metrics'])->name('metrics');
                Route::get('/counters/{group}', [MonitoringController::class, 'counters'])->name('counters');

                // Timeline por tag
                Route::get('/timeline/{tag}/{value}', [MonitoringController::class, 'timeline'])->name('timeline');
            });

            Route::middleware($can['export'])->group(function () use ($export) {
                Route::post('/export', [MonitoringController::class, 'export'])->middleware($export)->name('export');
            });

            // Rotas de resolução de exceções
            Route::middleware($can['resolve'])->group(function () {
                Route::post('/resolve-exception', [MonitoringController::class, 'resolveExceptionType'])->name('exceptions.resolve-type');
                Route::post('/{id}/resolve', [MonitoringController::class, 'resolve'])->name('resolve');
                Route::post('/{id}/unresolve', [MonitoringController::class, 'unresolve'])->name('unresolve');
            });

            // GET /{id} deve vir por último para não conflitar com as rotas acima
            Route::middleware($can['view'])->get('/{id}', [MonitoringController::class, 'show'])->name('show');
        });
    }

    /**
     * Middleware `throttle:` de cada limite (null = desligado).
     *
     * Cada limite tem o seu prefixo de chave: sem ele, os dois throttles da
     * mesma rota (geral + pesado) dividiriam o contador do usuário.
     *
     * @return array{all: string|null, export: string|null, search: string|null}
     */
    protected static function rateLimits(array $options): array
    {
        $limit = function (string $key, string $prefix) use ($options): ?string {
            $value = array_key_exists($key, $options) ? $options[$key] : config("monitoring.routes.{$key}");

            if ($value === null || $value === '' || $value === false) {
                return null;
            }

            if (!preg_match('/^\d+,\d+$/', (string) $value)) {
                throw new \InvalidArgumentException(
                    "Monitoring::routes(): {$key} inválido ({$value}). Use \"max,minutos\", ex.: \"120,1\"."
                );
            }

            return "throttle:{$value},{$prefix}";
        };

        return [
            'all'    => $limit('rate_limit', 'monitoring'),
            'export' => $limit('rate_limit_export', 'monitoring-export'),
            'search' => $limit('rate_limit_search', 'monitoring-search'),
        ];
    }

    /**
     * Middleware `can:` de cada ação.
     *
     * @return array{view: array<int, string>, resolve: array<int, string>, export: array<int, string>}
     */
    protected static function abilityMiddleware(string|array|null $authorize): array
    {
        if ($authorize === null || $authorize === '' || $authorize === []) {
            $authorize = self::DEFAULT_ABILITY;
        }

        if (is_string($authorize)) {
            return array_fill_keys(self::ABILITIES, ['can:' . $authorize]);
        }

        $unknown = array_diff(array_keys($authorize), self::ABILITIES);

        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                'Monitoring::routes(): ação desconhecida em authorize: ' . implode(', ', $unknown)
                . '. Use ' . implode(', ', self::ABILITIES) . '.'
            );
        }

        // Sem `view` as rotas de leitura ficariam sem autorização — erro de
        // configuração, não um padrão aceitável.
        if (empty($authorize['view']) || !is_string($authorize['view'])) {
            throw new \InvalidArgumentException("Monitoring::routes(): authorize['view'] é obrigatório.");
        }

        $middleware = [];

        foreach (self::ABILITIES as $action) {
            $ability = $authorize[$action] ?? $authorize['view'];

            if (!is_string($ability) || $ability === '') {
                throw new \InvalidArgumentException("Monitoring::routes(): authorize['{$action}'] deve ser uma string.");
            }

            $middleware[$action] = ['can:' . $ability];
        }

        return $middleware;
    }
}
