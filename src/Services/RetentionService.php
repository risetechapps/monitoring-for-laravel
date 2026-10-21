<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RiseTechApps\Monitoring\Entry\EntryType;

/**
 * Serviço de retenção de logs de monitoramento.
 *
 * Responsável por:
 * - Exportar logs antigos em JSON/CSV para o storage
 * - Remover do banco apenas após confirmação do backup
 * - Retornar estatísticas de execução
 * - Suporte a políticas granulares por tipo
 */
class RetentionService
{
    private const string DATE_FORMAT = 'Y-m-d';

    /** Tipos apagados sem exportar quando retention.no_export_types não está no config. */
    public const array NO_EXPORT_TYPES = [
        EntryType::EVENT,
        EntryType::CACHE,
        EntryType::GATE,
        EntryType::QUERY,
        EntryType::METRIC,
    ];

    /**
     * Mapeamento de tipos para configuração granular.
     *
     * Precisa cobrir TODOS os valores de EntryType: run() itera este mapa, então
     * qualquer tipo ausente nunca é podado e cresce para sempre no banco.
     * Ao adicionar um EntryType novo, adicione a entrada correspondente aqui e a
     * chave equivalente em config/config.php → retention.granular.
     */
    private const array TYPE_MAPPING = [
        EntryType::EXCEPTION => 'exceptions',
        EntryType::REQUEST => 'requests',
        EntryType::JOB => 'jobs',
        EntryType::QUERY => 'queries',
        EntryType::CACHE => 'cache',
        EntryType::METRIC => 'metrics',
        EntryType::EVENT => 'events',
        EntryType::LOG => 'logs',
        EntryType::MODEL => 'models',
        EntryType::MAIL => 'mails',
        EntryType::NOTIFICATION => 'notifications',
        EntryType::GATE => 'gates',
        EntryType::COMMAND => 'commands',
        EntryType::SCHEDULED_TASK => 'schedules',
        EntryType::CLIENT_REQUEST => 'client_requests',
        EntryType::QUEUE => 'queues',
    ];

    public function __construct(
        private readonly MonitoringQueryService $queryService
    )
    {
    }

    /**
     * Executa o ciclo completo de retenção com políticas granulares.
     *
     * @param int $retentionDays Padrão global (fallback)
     * @param string $format 'json' ou 'csv'
     * @param string $disk disco do Storage (config)
     * @param int $chunkSize Registros por lote
     * @param bool $keepUnresolved Manter exceções não resolvidas
     *
     * @return array{exported: int|float, deleted: int|float, files: array<int, string>, errors: array<int, string>, by_type: array<string, array<string, mixed>>}
     */
    public function run(
        int    $retentionDays = 90,
        string $format = 'json',
        string $disk = 'local',
        int    $chunkSize = 500,
        bool   $keepUnresolved = true
    ): array
    {
        $stats = [
            'exported' => 0,
            'deleted' => 0,
            'files' => [],
            'errors' => [],
            'by_type' => [],
        ];

        // Obtém políticas granulares
        $granularConfig = config('monitoring.retention.granular', []);

        // Processa cada tipo separadamente
        foreach (self::TYPE_MAPPING as $entryType => $configKey) {
            $days = $granularConfig[$configKey] ?? $retentionDays;

            $typeStats = $this->processType(
                $entryType,
                $days,
                $format,
                $disk,
                $chunkSize,
                $keepUnresolved
            );

            $stats['exported'] += $typeStats['exported'];
            $stats['deleted'] += $typeStats['deleted'];
            $stats['files'] = array_merge($stats['files'], $typeStats['files']);
            $stats['errors'] = array_merge($stats['errors'], $typeStats['errors']);
            $stats['by_type'][$entryType] = $typeStats;
        }

        return $stats;
    }

    /**
     * Processa um tipo específico de evento.
     */
    private function processType(
        string $entryType,
        int    $days,
        string $format,
        string $disk,
        int    $chunkSize,
        bool   $keepUnresolved
    ): array
    {
        $stats = [
            'exported' => 0,
            'deleted' => 0,
            'files' => [],
            'errors' => [],
        ];

        // Tipos de ruído (event, cache, gate, query, metric): ninguém consulta o
        // backup deles, e exportar milhões de linhas para JSON, lote a lote,
        // fazia a retenção não terminar. Apaga direto, só pelo id.
        if (!$this->shouldExport($entryType)) {
            try {
                $stats['deleted'] = $this->queryService->deleteExpiredByType(
                    $entryType,
                    $days,
                    $keepUnresolved,
                    (int) config('monitoring.retention.delete_chunk_size', 5000)
                );
            } catch (\Throwable $e) {
                $stats['errors'][] = "Erro ao remover {$entryType}: {$e->getMessage()}";
                Log::error('[Monitoring Retention] Erro ao remover sem exportar', [
                    'type' => $entryType,
                    'error' => $e->getMessage(),
                ]);
            }

            return $stats;
        }

        $cutoff = Carbon::now()->subDays($days);
        $dateLabel = $cutoff->format(self::DATE_FORMAT);
        $runLabel = Carbon::now()->format('Ymd_His');
        $batchIndex = 0;

        $this->queryService->chunkForRetentionByType(
            $entryType,
            $days,
            $chunkSize,
            $keepUnresolved,
            function (Collection $rows) use (
                &$stats, $format, $disk, $dateLabel, $runLabel, &$batchIndex, $entryType
            ) {
                $batchIndex++;
                $ids = $rows->pluck('id')->toArray();

                // 1. Tenta exportar o lote
                $filename = "monitoring/retention/{$entryType}/{$dateLabel}/{$runLabel}_batch{$batchIndex}.{$format}";

                try {
                    $content = $format === 'csv'
                        ? $this->toCsv($rows)
                        : $this->toJson($rows);

                    $written = Storage::disk($disk)->put($filename, $content);

                    if (!$written) {
                        $stats['errors'][] = "Falha ao gravar arquivo: {$filename}";
                        return;
                    }

                    $stats['files'][] = $filename;
                    $stats['exported'] += count($ids);

                } catch (\Throwable $e) {
                    $stats['errors'][] = "Erro no lote {$batchIndex}: {$e->getMessage()}";
                    Log::error('[Monitoring Retention] Erro ao exportar lote', [
                        'batch' => $batchIndex,
                        'type' => $entryType,
                        'error' => $e->getMessage(),
                        'filename' => $filename,
                    ]);
                    return;
                }

                // 2. Remove do banco somente após backup confirmado
                try {
                    $deleted = $this->queryService->deleteByIds($ids);
                    $stats['deleted'] += $deleted;
                } catch (\Throwable $e) {
                    $stats['errors'][] = "Erro ao remover lote {$batchIndex} do banco: {$e->getMessage()}";
                    Log::error('[Monitoring Retention] Erro ao remover lote do banco', [
                        'batch' => $batchIndex,
                        'type' => $entryType,
                        'ids' => $ids,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        );

        return $stats;
    }

    /**
     * Exporta antes de apagar? retention.export=false desliga para todos (em
     * container o disco 'local' é efêmero — parece backup sem ser);
     * retention.no_export_types lista os tipos que nunca exportam.
     */
    private function shouldExport(string $entryType): bool
    {
        if (!config('monitoring.retention.export', true)) {
            return false;
        }

        $skip = (array) config('monitoring.retention.no_export_types', self::NO_EXPORT_TYPES);

        return !in_array($entryType, $skip, true);
    }

    /**
     * Executa retenção padrão (compatibilidade com versão anterior).
     */
    #[\Deprecated(message: 'Use run() com configuração granular')]
    public function runLegacy(
        int    $retentionDays = 90,
        string $format = 'json',
        string $disk = 'local',
        int    $chunkSize = 500
    ): array
    {
        return $this->run($retentionDays, $format, $disk, $chunkSize, true);
    }

    // ---------------------------------------------------------------
    // Formatação de saída
    // ---------------------------------------------------------------

    private function toJson(Collection $rows): string
    {
        $data = $rows->map(fn($r) => (array)$r)->toArray();
        return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private function toCsv(Collection $rows): string
    {
        if ($rows->isEmpty()) {
            return '';
        }

        $output = fopen('php://temp', 'r+b');

        if ($output === false) {
            throw new \RuntimeException('Não foi possível abrir php://temp para o CSV.');
        }

        $headers = array_keys((array)$rows->first());
        fputcsv($output, $headers, escape: '\\');

        foreach ($rows as $row) {
            $values = array_map(
                fn($v) => is_array($v) || is_object($v) ? json_encode($v) : $v,
                (array)$row
            );
            fputcsv($output, $values, escape: '\\');
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return (string) $csv;
    }
}
