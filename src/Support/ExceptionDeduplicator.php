<?php

namespace RiseTechApps\Monitoring\Support;

/**
 * Trace de exceção repetida gravado uma vez só.
 *
 * O mesmo erro se repete de dois jeitos: no mesmo request (ExceptionWatcher +
 * logglyError()->exception($e) no catch) e ao longo do tempo (bug em produção
 * disparando milhares de vezes). Cada linha levava os 30 frames e o preview do
 * código, sempre iguais.
 *
 * Agora toda exceção ganha um `fingerprint` (classe + local + frames — sem a
 * mensagem, que costuma trazer ids). A primeira ocorrência dentro da janela
 * grava completa; as seguintes gravam `occurrence_of` (uuid da primeira) sem
 * `trace` nem `line_preview`, e a API os recupera de lá.
 *
 * A primeira ocorrência é marcada no cache do monitoring (`add` atômico, vale
 * entre processos) e lembrada em memória no processo.
 */
final class ExceptionDeduplicator
{
    private const int SEEN_MAX = 500;

    /** fingerprint => uuid da primeira ocorrência, neste processo. */
    private static array $seen = [];

    /**
     * @param array<int, array<string, mixed>> $trace frames já reduzidos (file/line/class/function)
     */
    public static function fingerprint(string $class, string $file, int $line, array $trace): string
    {
        $frames = array_map(
            fn ($frame) => ($frame['file'] ?? '') . ':' . ($frame['line'] ?? '') . ':' . ($frame['class'] ?? '') . ($frame['function'] ?? ''),
            $trace
        );

        return sha1($class . '|' . $file . ':' . $line . '|' . implode('|', $frames));
    }

    /**
     * Acrescenta `fingerprint` aos dados da exceção e, se não for a primeira
     * ocorrência da janela, troca trace/line_preview por `occurrence_of`.
     *
     * @param array<string, mixed> $data  precisa de class, file, line e trace
     * @param string $uuid uuid da entrada que vai gravar estes dados
     * @return array<string, mixed>
     */
    public static function apply(array $data, string $uuid): array
    {
        if (!isset($data['trace']) || !is_array($data['trace'])) {
            return $data;
        }

        $fingerprint = self::fingerprint(
            (string) ($data['class'] ?? ''),
            (string) ($data['file'] ?? ''),
            (int) ($data['line'] ?? 0),
            $data['trace']
        );

        $data['fingerprint'] = $fingerprint;

        $minutes = (int) config('monitoring.exceptions.dedupe_window_minutes', 1440);

        if ($minutes <= 0) {
            return $data;
        }

        $first = self::$seen[$fingerprint] ?? self::claim($fingerprint, $uuid, $minutes);
        self::remember($fingerprint, $first);

        if ($first !== $uuid) {
            unset($data['trace'], $data['line_preview']);
            $data['occurrence_of'] = $first;
        }

        return $data;
    }

    /** Limpa a memória do processo (fim de request/job e testes). */
    public static function reset(): void
    {
        self::$seen = [];
    }

    /** Marca $uuid como primeira ocorrência, ou devolve a que já está marcada. */
    private static function claim(string $fingerprint, string $uuid, int $minutes): string
    {
        try {
            $cache = self::cache();
            $key = 'monitoring:exception:' . $fingerprint;

            if ($cache->add($key, $uuid, now()->addMinutes($minutes))) {
                return $uuid;
            }

            return (string) ($cache->get($key) ?: $uuid);
        } catch (\Throwable) {
            // Cache fora: grava completo (nunca perder o trace).
            return $uuid;
        }
    }

    private static function remember(string $fingerprint, string $uuid): void
    {
        unset(self::$seen[$fingerprint]);
        self::$seen[$fingerprint] = $uuid;

        if (count(self::$seen) > self::SEEN_MAX) {
            array_shift(self::$seen);
        }
    }

    private static function cache(): \Illuminate\Contracts\Cache\Repository
    {
        return MonitoringCache::store();
    }
}
