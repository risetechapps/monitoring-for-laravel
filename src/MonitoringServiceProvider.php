<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use RiseTechApps\Monitoring\Console\Commands\MonitoringDiagnoseCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringExportCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringPartitionCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringRedactCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringReportCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringRetentionCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringSpoolRecoverCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringStatsCommand;
use RiseTechApps\Monitoring\Console\Commands\MonitoringTestWatchersCommand;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Http\Middleware\DisableMonitoringMiddleware;
use RiseTechApps\Monitoring\Loggly\Loggly;
use RiseTechApps\Monitoring\Repository\Contracts\MonitoringRepositoryInterface;
use RiseTechApps\Monitoring\Repository\MonitoringRepositoryDatabase;
use RiseTechApps\Monitoring\Repository\MonitoringRepositorySingle;
use RiseTechApps\Monitoring\Services\Alerts\AlertService;
use RiseTechApps\Monitoring\Services\BatchIdService;
use RiseTechApps\Monitoring\Services\ExportService;
use RiseTechApps\Monitoring\Services\MonitoringQueryService;
use RiseTechApps\Monitoring\Services\Reporting\ReportService;
use RiseTechApps\Monitoring\Services\RetentionService;
use RiseTechApps\RiseTools\Features\Device\Device;

class MonitoringServiceProvider extends ServiceProvider
{
    /**
     * Comandos internos do framework que não devem inicializar o monitoramento.
     */
    private const array IGNORED_COMMANDS = [
        'package:discover',
        'vendor:publish',
        'config:cache',
        'config:clear',
        'route:cache',
        'route:clear',
        'view:cache',
        'view:clear',
        'optimize',
        'optimize:clear',
        'event:cache',
        'event:clear',
        'storage:link',
        'migrate',
        'migrate:fresh',
        'migrate:rollback',
        'migrate:run',
        'migrate:status',
        'db:seed',
        'horizon:publish',
        'horizon:terminate',
        'telescope:publish',
        // Os próprios comandos do package não precisam de monitoramento
        'monitoring:retention',
        'monitoring:export',
        'monitoring:diagnose',
        'monitoring:redact',
        'monitoring:spool-recover',
    ];

    /**
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        $router = $this->app->make('router');
        $router->aliasMiddleware('monitoring.disable', DisableMonitoringMiddleware::class);

        // Padrão FECHADO das rotas sem `authorize` (ver Routes::DEFAULT_ABILITY).
        // Só define se a aplicação ainda não definiu; se ela definir depois, a
        // dela prevalece (Gate::define sobrescreve).
        if (!Gate::has(Routes::DEFAULT_ABILITY)) {
            Gate::define(Routes::DEFAULT_ABILITY, fn ($user = null) => false);
        }

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'monitoring');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/config.php' => config_path('monitoring.php'),
            ], ['monitoring-config', 'config']);

            // Registra os comandos Artisan do package
            $this->commands([
                MonitoringRetentionCommand::class,
                MonitoringExportCommand::class,
                MonitoringDiagnoseCommand::class,
                MonitoringReportCommand::class,
                MonitoringTestWatchersCommand::class,
                MonitoringRedactCommand::class,
                MonitoringSpoolRecoverCommand::class,
                MonitoringStatsCommand::class,
                MonitoringPartitionCommand::class,
            ]);

            if ($this->isIgnoredArtisanCommand()) {
                return;
            }
        }

        // start() inicializa o repositório, watchers e o register_shutdown_function
        // como safety net (garante flush mesmo que terminating() não dispare).
        Monitoring::start($this->app);

        // Agendamento automático da retenção (configurável via config)
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // Rascunho em disco: grava o que processos mortos / flush com falha
            // deixaram (ver Support\Spool). O container do scheduler precisa
            // enxergar a mesma pasta (volume) que app, worker e orchestrator.
            if (config('monitoring.spool.enabled', true) && config('monitoring.spool.auto_recover', true)) {
                $schedule->command('monitoring:spool-recover')
                    ->everyMinute()
                    ->withoutOverlapping()
                    ->runInBackground();
            }

            if (config('monitoring.retention.auto_schedule', false)) {
                $days   = config('monitoring.retention.days', 90);
                $format = config('monitoring.retention.format', 'json');
                $disk   = config('monitoring.retention.disk', 'local');

                // --keep-unresolved vem do config: sem ele a retenção agendada
                // apagava exceções NÃO resolvidas, ignorando keep_unresolved.
                $keep = config('monitoring.retention.keep_unresolved', true) ? ' --keep-unresolved' : '';

                $schedule->command(
                    "monitoring:retention --days={$days} --format={$format} --disk={$disk} --granular --force{$keep}"
                )
                ->dailyAt(config('monitoring.retention.time', '02:00'))
                ->withoutOverlapping()
                ->runInBackground()
                ->appendOutputTo(storage_path('logs/monitoring-retention.log'));
            }

            // Partições (PostgreSQL, depois de monitoring:partition): cria as dos
            // próximos dias, apaga as que a retenção esvaziou e devolve o espaço
            // das que sobraram. Sem tabela particionada o comando não faz nada.
            if (config('monitoring.partitioning.auto_maintain', true)) {
                $schedule->command('monitoring:partition --maintain')
                    ->dailyAt(config('monitoring.partitioning.time', '03:00'))
                    ->withoutOverlapping()
                    ->runInBackground()
                    ->appendOutputTo(storage_path('logs/monitoring-retention.log'));
            }

            // Agendamento automático de relatórios
            if (config('monitoring.reports.auto_schedule', false)) {
                $timezone = config('monitoring.reports.timezone', 'America/Sao_Paulo');

                // Relatório diário
                if (config('monitoring.reports.daily.enabled', true)) {
                    $schedule->command('monitoring:report daily --send')
                        ->dailyAt(config('monitoring.reports.daily.send_at', '08:00'))
                        ->timezone($timezone)
                        ->withoutOverlapping()
                        ->runInBackground();
                }

                // Relatório semanal
                if (config('monitoring.reports.weekly.enabled', true)) {
                    $day = config('monitoring.reports.weekly.day', 'monday');
                    $schedule->command('monitoring:report weekly --send')
                        ->weeklyOn(match($day) {
                            'monday' => 1, 'tuesday' => 2, 'wednesday' => 3,
                            'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 0,
                            default => 1,
                        }, config('monitoring.reports.weekly.send_at', '08:00'))
                        ->timezone($timezone)
                        ->withoutOverlapping()
                        ->runInBackground();
                }

                // Relatório mensal
                if (config('monitoring.reports.monthly.enabled', true)) {
                    $schedule->command('monitoring:report monthly --send')
                        ->monthlyOn(1, config('monitoring.reports.monthly.send_at', '08:00'))
                        ->timezone($timezone)
                        ->withoutOverlapping()
                        ->runInBackground();
                }
            }
        });

        // Resposta enviada ao cliente → flush assíncrono
        $this->app->terminating(function () {
            Monitoring::flushAll();

            // Estado por request que vive em propriedades estáticas / singletons.
            // Em Octane e FrankenPHP o processo sobrevive ao request e, sem esta
            // limpeza, o batch_id e o device do primeiro request atendido pelo
            // worker vazariam para todos os seguintes.
            $this->app->make(BatchIdService::class)->forceDelete();
            IncomingEntry::resetDeviceCache();

            // Desfaz o suspend() do DisableMonitoringMiddleware caso o
            // terminate() do middleware não tenha rodado.
            Monitoring::resume();
        });

        Log::extend('monitoring', function ($app, array $config) {
            $path   = storage_path('logs/monitoring.log');
            $logger = new Logger('monitoring');
            $logger->pushHandler(new StreamHandler($path, 'debug'));
            return $logger;
        });
    }

    #[\Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/config.php', 'monitoring');

        // Registra o canal de log customizado
        $channels         = Config::get('logging.channels', []);
        $newChannelConfig = [
            'monitoring' => [
                'driver' => 'monitoring',
                'level'  => 'debug',
                'path'   => Config::get('monitoring.drivers.single.path'),
            ],
        ];
        Config::set('logging.channels', array_merge($channels, $newChannelConfig));

        // Binding do repositório conforme driver configurado
        $this->app->bind(MonitoringRepositoryInterface::class, function ($app) {
            $driver        = config('monitoring.driver');
            $driversConfig = config('monitoring.drivers', []);

            return match ($driver) {
                'database' => new MonitoringRepositoryDatabase($driversConfig['database']['connection']),
                'single'   => new MonitoringRepositorySingle(),
                default    => throw new \Exception("Driver {$driver} não é suportado."),
            };
        });

        // MonitoringQueryService — necessário para os serviços de retenção e exportação
        $this->app->bind(MonitoringQueryService::class, function ($app) {
            $connection = config('monitoring.drivers.database.connection', config('database.default'));
            return new MonitoringQueryService($connection);
        });

        // RetentionService
        $this->app->bind(RetentionService::class, fn($app) => new RetentionService($app->make(MonitoringQueryService::class)));

        // ExportService
        $this->app->bind(ExportService::class, fn($app) => new ExportService($app->make(MonitoringQueryService::class)));

        // AlertService
        $this->app->singleton(AlertService::class, fn($app) => new AlertService());

        // ReportService
        $this->app->singleton(ReportService::class, fn($app) => new ReportService());

        $this->app->singleton('monitoring', fn() => new Monitoring(app(MonitoringRepositoryInterface::class)));

        $this->app->singleton(BatchIdService::class, fn($app) => new BatchIdService());

        /**
         * CORREÇÃO BUG #1 (v2.1): Loggly registrado como singleton.
         *
         * Sem este binding, app(Loggly::class) criava uma nova instância
         * descartável a cada chamada helper (logglyError, logglyInfo, etc.).
         * O $logBuffer interno nunca acumulava mais de 1 item e flushLogs()
         * jamais era acionado em contexto HTTP — todos os logs eram perdidos.
         *
         * Com o singleton:
         * - O estado fluente (level, tags, exception...) é isolado por resetState()
         *   ao final de cada log(), garantindo que chamadas consecutivas não vazem estado.
         * - O Monitoring já gerencia o buffer estático e o terminating() hook,
         *   portanto o buffer interno da Loggly foi removido (BUG #3).
         */
        $this->app->singleton(Loggly::class, fn($app) => new Loggly());

        $this->app->singleton(Device::class, fn($app) => new Device());
    }

    private function isIgnoredArtisanCommand(): bool
    {
        $command = $_SERVER['argv'][1] ?? '';
        return in_array($command, self::IGNORED_COMMANDS, true);
    }
}
