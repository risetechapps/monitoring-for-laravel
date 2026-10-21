<?php

namespace RiseTechApps\Monitoring\Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL real, num banco próprio criado e apagado pelo teste (conexão
 * `monitoring_pg`). Sem servidor, o teste é pulado. Credenciais em
 * tests/.env.testing (ver .env.testing.example).
 */
trait UsesPostgresDatabase
{
    private static string $database;

    protected function setUp(): void
    {
        self::$database = 'monitoring_test_' . getmypid();

        try {
            $pdo = $this->adminPdo();
            $pdo->exec('DROP DATABASE IF EXISTS "' . self::$database . '"');
            $pdo->exec('CREATE DATABASE "' . self::$database . '"');
        } catch (\Throwable $exception) {
            $this->markTestSkipped('PostgreSQL not available: ' . $exception->getMessage());
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        DB::disconnect('monitoring_pg');

        parent::tearDown();

        try {
            $pdo = $this->adminPdo();
            $pdo->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '" . self::$database . "' AND pid <> pg_backend_pid()");
            $pdo->exec('DROP DATABASE IF EXISTS "' . self::$database . '"');
        } catch (\Throwable) {
        }
    }

    protected function getPackageProviders($app): array
    {
        return array_merge([\Tpetry\PostgresqlEnhanced\PostgresqlEnhancedServiceProvider::class], parent::getPackageProviders($app));
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('database.connections.monitoring_pg', [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', 5432),
            'database' => self::$database,
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }

    protected function monitoringConnection(): string
    {
        return 'monitoring_pg';
    }

    private function adminPdo(): \PDO
    {
        return new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=postgres', env('DB_HOST', '127.0.0.1'), env('DB_PORT', 5432)),
            env('DB_USERNAME', 'postgres'),
            env('DB_PASSWORD', ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 3],
        );
    }
}
