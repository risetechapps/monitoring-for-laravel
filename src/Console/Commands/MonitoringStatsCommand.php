<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Console\Commands;

use Illuminate\Console\Command;
use RiseTechApps\Monitoring\Services\StatsService;

/**
 * Quanto a tabela ocupa e quem gera o volume.
 *
 * Uso:
 *   php artisan monitoring:stats             (últimas 24h por tipo, 7 dias por dia)
 *   php artisan monitoring:stats --days=7
 *   php artisan monitoring:stats --all       (por tipo na tabela inteira — lento em tabela grande)
 *   php artisan monitoring:stats --json
 */
class MonitoringStatsCommand extends Command
{
    protected $signature = 'monitoring:stats
                            {--days=1 : Janela, em dias, do volume por tipo}
                            {--all    : Volume por tipo na tabela inteira (lento em tabela grande)}
                            {--json   : Saída em JSON}';

    protected $description = 'Tamanho da tabela do monitoring, volume por tipo/dia, índices e watchers de alto volume';

    public function handle(StatsService $stats): int
    {
        $days = $this->option('all') ? null : max(1, (int) $this->option('days'));

        $data = [
            'table' => $stats->tableSize(),
            'estimated_rows' => $stats->estimatedRows(),
            'window_days' => $days,
            'by_type' => $stats->byType($days),
            'per_day' => $stats->perDay(7),
            'indexes' => $stats->indexes(),
            'warnings' => $stats->highVolumeWarnings(),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->newLine();

        if ($data['table'] !== null) {
            $this->table(['Total', 'Dados', 'Índices', 'Linhas (estimativa)'], [[
                $this->bytes($data['table']['total']),
                $this->bytes($data['table']['data']),
                $this->bytes($data['table']['indexes']),
                number_format($data['estimated_rows'], 0, ',', '.'),
            ]]);
        } else {
            $this->line('Linhas: ' . number_format($data['estimated_rows'], 0, ',', '.'));
        }

        $this->line($days === null ? '<fg=yellow>Por tipo — tabela inteira</>' : "<fg=yellow>Por tipo — últimos {$days} dia(s)</>");
        $this->table(['Tipo', 'Linhas', 'content', 'user + device'], array_map(fn ($row) => [
            $row['type'],
            number_format($row['rows'], 0, ',', '.'),
            $this->bytes($row['content_bytes']),
            $this->bytes($row['context_bytes']),
        ], $data['by_type']));

        if ($data['per_day'] !== []) {
            $types = array_values(array_unique(array_merge(...array_map('array_keys', array_values($data['per_day'])))));
            sort($types);

            $this->line('<fg=yellow>Linhas por dia</>');
            $this->table(['Dia', ...$types], array_map(
                fn ($day, $counts) => [$day, ...array_map(fn ($type) => number_format($counts[$type] ?? 0, 0, ',', '.'), $types)],
                array_keys($data['per_day']),
                $data['per_day']
            ));
        }

        if ($data['indexes'] !== []) {
            $this->line('<fg=yellow>Índices</> (scans = usos desde o último reset de estatísticas; 0 = candidato a remover)');
            $this->table(['Índice', 'Tamanho', 'Scans'], array_map(fn ($index) => [
                $index['name'],
                $this->bytes($index['bytes']),
                number_format($index['scans'], 0, ',', '.'),
            ], $data['indexes']));
        }

        foreach ($data['warnings'] as $warning) {
            $this->warn('⚠  ' . $warning);
        }

        return self::SUCCESS;
    }

    private function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return round($value, $i === 0 ? 0 : 1) . ' ' . $units[$i];
    }
}
