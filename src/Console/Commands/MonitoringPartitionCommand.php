<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Console\Commands;

use Illuminate\Console\Command;
use RiseTechApps\Monitoring\Services\PartitionService;
use RiseTechApps\Monitoring\Services\StatsService;

/**
 * Tabela `monitoring` particionada por dia (PostgreSQL) — ver PartitionService.
 *
 * Uso:
 *   php artisan monitoring:partition --dry-run      (o que seria feito)
 *   php artisan monitoring:partition                (converte; pede confirmação)
 *   php artisan monitoring:partition --maintain     (cria as próximas, apaga vazias, VACUUM FULL; agendado)
 *   php artisan monitoring:partition --drop-legacy  (apaga monitoring_legacy_* deixadas pela conversão)
 *   php artisan monitoring:partition --abort        (desfaz uma conversão interrompida no meio)
 */
class MonitoringPartitionCommand extends Command
{
    protected $signature = 'monitoring:partition
                            {--days=      : Copia só os últimos N dias (padrão: maior retenção do config)}
                            {--batch=5000 : Linhas por lote na cópia}
                            {--maintain   : Só a manutenção diária das partições}
                            {--drop-legacy : Apaga as tabelas monitoring_legacy_* (irreversível)}
                            {--abort      : Desfaz uma conversão interrompida (trigger e monitoring_partitioned)}
                            {--dry-run    : Mostra o plano sem alterar nada}
                            {--force      : Sem confirmação}';

    protected $description = 'Converte a tabela monitoring em particionada por dia (PostgreSQL) e mantém as partições';

    public function handle(PartitionService $partitions, StatsService $stats): int
    {
        if (!$partitions->isSupported()) {
            $this->warn('Particionamento só no PostgreSQL — nada a fazer.');

            return self::SUCCESS;
        }

        if ($this->option('maintain')) {
            return $this->maintain($partitions);
        }

        if ($this->option('drop-legacy')) {
            return $this->dropLegacy($partitions);
        }

        if ($this->option('abort')) {
            $partitions->abort();
            $this->info('Conversão interrompida desfeita: trigger e monitoring_partitioned removidos. A monitoring segue como estava.');

            return self::SUCCESS;
        }

        if ($partitions->isPartitioned()) {
            $this->info('A tabela monitoring já é particionada. Partições: ' . count($partitions->partitions()));

            return self::SUCCESS;
        }

        $days = (int) ($this->option('days') ?: $this->maxRetentionDays());
        $size = $stats->tableSize();

        $this->table(['', ''], [
            ['Tabela atual', $size ? round($size['total'] / 1024 ** 3, 1) . ' GB' : '?'],
            ['Linhas (estimativa)', number_format($stats->estimatedRows(), 0, ',', '.')],
            ['Copia', "últimos {$days} dias (o resto já passou da retenção)"],
            ['Nova tabela', 'particionada por dia, JSON em jsonb'],
            ['Tabela antiga', 'mantida como monitoring_legacy_* (apague com --drop-legacy)'],
        ]);

        if ($partitions->interrupted()) {
            $this->warn('Há uma conversão interrompida: o trigger dela segue duplicando cada escrita na monitoring_partitioned. Rode de novo para concluir, ou --abort para desfazer.');
        }

        $this->line('A aplicação continua gravando durante a cópia; no fim a escrita fica travada só pela troca de nomes.');
        $this->line('Espaço em disco: a cópia ocupa o tamanho do que for copiado até a antiga ser apagada.');

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm('Converter agora?')) {
            return self::SUCCESS;
        }

        $result = $partitions->migrate($days, max(100, (int) $this->option('batch')), fn (string $message) => $this->line($message));

        $this->info(sprintf(
            'Convertida: %s linhas copiadas, %d partições. Antiga: %s',
            number_format($result['copied'], 0, ',', '.'),
            $result['partitions'],
            $result['legacy']
        ));

        if ($result['skipped'] > 0) {
            $this->warn("{$result['skipped']} linha(s) com JSON inválido para jsonb não foram copiadas (continuam em {$result['legacy']}).");
        }

        return self::SUCCESS;
    }

    private function maintain(PartitionService $partitions): int
    {
        if (!$partitions->isPartitioned()) {
            return self::SUCCESS;
        }

        $result = $partitions->maintain(
            (int) config('monitoring.partitioning.days_ahead', 7),
            (bool) config('monitoring.partitioning.vacuum_full', true),
            (int) config('monitoring.partitioning.vacuum_min_dead_tuples', 10000)
        );

        $this->line(sprintf(
            'Partições — criadas: %d, apagadas (vazias): %d, VACUUM FULL: %d',
            count($result['created']),
            count($result['dropped']),
            count($result['vacuumed'])
        ));

        return self::SUCCESS;
    }

    private function dropLegacy(PartitionService $partitions): int
    {
        $legacy = $partitions->legacyTables();

        if ($legacy === []) {
            $this->info('Nenhuma tabela monitoring_legacy_*.');

            return self::SUCCESS;
        }

        $this->line('Serão APAGADAS: ' . implode(', ', $legacy));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm('Apagar? Não tem volta.')) {
            return self::SUCCESS;
        }

        foreach ($legacy as $table) {
            $partitions->dropLegacy($table);
            $this->line("  apagada: {$table}");
        }

        return self::SUCCESS;
    }

    /** Maior prazo da retenção (global ou por tipo). */
    private function maxRetentionDays(): int
    {
        $granular = array_map('intval', (array) config('monitoring.retention.granular', []));

        return max([(int) config('monitoring.retention.days', 30), ...$granular]);
    }
}
