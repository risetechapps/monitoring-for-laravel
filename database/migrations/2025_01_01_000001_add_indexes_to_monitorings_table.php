<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected Builder $schema;

    public function __construct()
    {
        $this->schema = Schema::connection($this->getConnection());
    }

    public function getConnection(): ?string
    {
        return config('monitoring.drivers.database.connection');
    }

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());
        $driver = $connection->getDriverName();
        $schema = Schema::connection($this->getConnection());

        if ($driver === 'pgsql') {
            // 🔥 GIN index com cast para jsonb (resolve seu erro)
            $connection->statement(
                'CREATE INDEX IF NOT EXISTS monitoring_tags_gin_idx
                 ON monitoring USING GIN ((tags::jsonb))'
            );

            // Índice para busca por user_id dentro do JSON
            $connection->statement(
                "CREATE INDEX IF NOT EXISTS monitoring_tags_user_id_idx
                 ON monitoring ((tags->>'user_id'))"
            );

        } elseif (in_array($driver, ['mysql', 'mariadb'])) {
            // Checagem no PHP: `ADD COLUMN IF NOT EXISTS` e `CREATE INDEX IF
            // NOT EXISTS` só existem no MariaDB — no MySQL 8 eram erro de
            // sintaxe e a instalação parava aqui.
            //
            // Coluna virtual para indexar user_id dentro do JSON. 191, não 36:
            // em modo estrito um user_id maior que a coluna fazia o INSERT do
            // log falhar ("Data too long").
            if (!$schema->hasColumn('monitoring', 'tags_user_id')) {
                $connection->statement(
                    "ALTER TABLE monitoring
                     ADD COLUMN tags_user_id VARCHAR(191)
                     GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(tags, '$.user_id'))) VIRTUAL"
                );
            }

            if (!$this->hasIndex('monitoring_tags_user_id_idx')) {
                $connection->statement('CREATE INDEX monitoring_tags_user_id_idx ON monitoring (tags_user_id)');
            }
        }

        // Índice composto (type + created_at)
        if (!$this->hasIndex('monitoring_type_created_at_idx')) {
            $schema->table('monitoring', function ($table) {
                $table->index(['type', 'created_at'], 'monitoring_type_created_at_idx');
            });
        }
    }

    private function hasIndex(string $name): bool
    {
        return collect($this->schema->getIndexes('monitoring'))->pluck('name')->contains($name);
    }

    public function down(): void
    {
        $connection = DB::connection($this->getConnection());
        $driver = $connection->getDriverName();

        if ($driver === 'pgsql') {
            $connection->statement('DROP INDEX IF EXISTS monitoring_tags_gin_idx');
            $connection->statement('DROP INDEX IF EXISTS monitoring_tags_user_id_idx');

        } elseif (in_array($driver, ['mysql', 'mariadb'])) {
            if ($this->hasIndex('monitoring_tags_user_id_idx')) {
                $connection->statement('DROP INDEX monitoring_tags_user_id_idx ON monitoring');
            }

            // `DROP COLUMN IF EXISTS` também não existe no MySQL 8
            if ($this->schema->hasColumn('monitoring', 'tags_user_id')) {
                $connection->statement('ALTER TABLE monitoring DROP COLUMN tags_user_id');
            }
        }

        if ($this->hasIndex('monitoring_type_created_at_idx')) {
            $this->schema->table('monitoring', function ($table) {
                $table->dropIndex('monitoring_type_created_at_idx');
            });
        }
    }
};
