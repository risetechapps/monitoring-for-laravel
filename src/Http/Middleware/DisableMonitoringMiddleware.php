<?php

namespace RiseTechApps\Monitoring\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use RiseTechApps\Monitoring\Monitoring;
use Symfony\Component\HttpFoundation\Response;

/**
 * Não monitora o próprio request (rotas /monitoring).
 *
 * Usa suspend()/resume() em vez de disable(): o estado é estático e, em
 * processos persistentes (Octane, FrankenPHP), disable() deixava o worker
 * sem monitoramento para todos os requests seguintes. O resume() roda no
 * terminate() e, como rede de segurança, no terminating() do provider.
 *
 * Chamada estática: app(Monitoring::class) construía uma instância nova, e o
 * construtor religa o monitoring ($enabled = true) mesmo desligado por config.
 */
class DisableMonitoringMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        Monitoring::suspend();

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        Monitoring::resume();
    }
}
