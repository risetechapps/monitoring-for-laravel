<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RiseTechApps\Monitoring\Tests\Concerns\QueryDialectTests;
use RiseTechApps\Monitoring\Tests\TestCase;

/**
 * MySQL/MariaDB real (banco próprio, criado e apagado pelo teste): as consultas
 * de QueryDialectTests e a migration com a coluna gerada `tags_user_id`.
 *
 * Conexão via MYSQL_HOST, MYSQL_PORT, MYSQL_USERNAME, MYSQL_PASSWORD. Sem
 * servidor acessível os testes são pulados (o CI sobe um MySQL).
 */
class MysqlQueryTest extends TestCase
{
    use QueryDialectTests;

    private static string $database;

    protected function setUp(): void
    {
        self::$database = 'monitoring_test_' . getmypid();

        try {
            $pdo = $this->adminPdo();
            $pdo->exec('DROP DATABASE IF EXISTS `' . self::$database . '`');
            $pdo->exec('CREATE DATABASE `' . self::$database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $exception) {
            $this->markTestSkipped('MySQL not available: ' . $exception->getMessage());
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        // Pulado no setUp: a aplicação nem subiu.
        if (!isset($this->app)) {
            return;
        }

        DB::disconnect('monitoring_mysql');

        parent::tearDown();

        try {
            $this->adminPdo()->exec('DROP DATABASE IF EXISTS `' . self::$database . '`');
        } catch (\Throwable) {
        }
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('database.connections.monitoring_mysql', [
            'driver' => env('MYSQL_DRIVER', 'mysql'),
            'host' => env('MYSQL_HOST', '127.0.0.1'),
            'port' => env('MYSQL_PORT', 3306),
            'database' => self::$database,
            'username' => env('MYSQL_USERNAME', 'root'),
            'password' => env('MYSQL_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => null,
        ]);
    }

    protected function monitoringConnection(): string
    {
        return 'monitoring_mysql';
    }

    public function test_migrations_create_the_generated_user_id_column_and_index(): void
    {
        $schema = Schema::connection('monitoring_mysql');

        $this->assertTrue($schema->hasColumn('monitoring', 'tags_user_id'));
        $this->assertContains('monitoring_tags_user_id_idx', collect($schema->getIndexes('monitoring'))->pluck('name')->all());
    }

    public function test_long_user_id_does_not_break_the_insert(): void
    {
        // Antes a coluna gerada era VARCHAR(36): em modo estrito, "Data too long".
        $this->row(['user_id' => str_repeat('a', 120)]);

        $this->assertSame(1, DB::connection('monitoring_mysql')->table('monitoring')->count());
    }

    private function adminPdo(): \PDO
    {
        return new \PDO(
            sprintf('mysql:host=%s;port=%s', env('MYSQL_HOST', '127.0.0.1'), env('MYSQL_PORT', 3306)),
            env('MYSQL_USERNAME', 'root'),
            env('MYSQL_PASSWORD', ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 3],
        );
    }
}
