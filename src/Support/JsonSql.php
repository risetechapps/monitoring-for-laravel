<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Support;

use Illuminate\Database\ConnectionInterface;

/**
 * Fragmentos SQL sobre as colunas JSON da tabela `monitoring`, no dialeto da
 * conexão: PostgreSQL, MySQL/MariaDB e SQLite (testes e dev).
 *
 * Ponto único: antes cada serviço tinha o seu `if pgsql ... else MySQL`, com
 * diferenças entre as cópias — MIN/MAX comparando texto no MySQL ("900" >
 * "1000"), ESCAPE '\' que é erro de sintaxe no MySQL, SQLite caindo no ramo
 * MySQL (JSON_UNQUOTE não existe nele).
 *
 * Chave e coluna entram no SQL (não dá para ser parâmetro em todos os
 * dialetos), então só passam por lista fechada.
 */
final class JsonSql
{
    public const array COLUMNS = ['content', 'tags', 'user', 'device'];

    /** Chave aceitável: letras, números, `_`, `-` e `:`. */
    public static function isSafeKey(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_:\-]{1,100}$/', $key);
    }

    /** Valor de uma chave de primeiro nível, como texto (NULL se ausente). */
    public static function text(ConnectionInterface $connection, string $column, string $key): string
    {
        self::guard($column, $key);

        return match (self::driver($connection)) {
            'pgsql'  => "{$column}->>'{$key}'",
            'sqlite' => "CAST(json_extract({$column}, '$.{$key}') AS TEXT)",
            default  => "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}'))",
        };
    }

    /** Valor de uma chave de primeiro nível, como número (agregações e comparações). */
    public static function number(ConnectionInterface $connection, string $column, string $key): string
    {
        self::guard($column, $key);

        return match (self::driver($connection)) {
            'pgsql'  => "({$column}->>'{$key}')::float",
            'sqlite' => "CAST(json_extract({$column}, '$.{$key}') AS REAL)",
            default  => "CAST(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}')) AS DECIMAL(30,6))",
        };
    }

    /**
     * `<coluna como texto> LIKE ?`, sem diferenciar maiúsculas, com `\` como
     * escape dos curingas (use escapeLike() no valor).
     */
    public static function like(ConnectionInterface $connection, string $column): string
    {
        self::guard($column);

        return match (self::driver($connection)) {
            'pgsql'  => "{$column}::text ILIKE ? ESCAPE '\\'",
            'sqlite' => "{$column} LIKE ? ESCAPE '\\'",
            // `\` já é o escape padrão do LIKE no MySQL — declarar ESCAPE '\'
            // é erro de sintaxe (a barra escapa a aspa). CAST AS CHAR troca a
            // collation binária do JSON pela da conexão (case-insensitive).
            default  => "CAST({$column} AS CHAR) LIKE ?",
        };
    }

    /** Escapa os curingas do LIKE (`%`, `_`) e o próprio escape (`\`). */
    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** pgsql, sqlite ou mysql (MySQL e MariaDB). */
    public static function driver(ConnectionInterface $connection): string
    {
        $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : 'mysql';

        return in_array($driver, ['pgsql', 'sqlite'], true) ? $driver : 'mysql';
    }

    private static function guard(string $column, ?string $key = null): void
    {
        if (!in_array($column, self::COLUMNS, true) || ($key !== null && !self::isSafeKey($key))) {
            throw new \InvalidArgumentException("Coluna/chave JSON inválida: {$column}" . ($key !== null ? ".{$key}" : ''));
        }
    }
}
