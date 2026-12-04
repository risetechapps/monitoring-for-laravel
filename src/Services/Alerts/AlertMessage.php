<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Services\Alerts;

use RiseTechApps\Monitoring\Entry\IncomingEntry;

/**
 * Texto dos alertas — o mesmo para os canais padrão (Slack, Discord, e-mail)
 * e para AlertTriggered::formatMessage().
 *
 * Tipos por entrada: exception, request, job, query.
 * Tipos por taxa: exception_rate, job_failure_rate, slow_query_rate,
 * error_rate, volume (o content traz count/limit/window).
 */
final class AlertMessage
{
    /** @return array{subject: string, text: string} */
    public static function for(string $type, IncomingEntry $entry): array
    {
        $c = $entry->content;

        [$subject, $lines] = match ($type) {
            'exception' => ['🚨 Exceção', [
                'Classe' => $c['class'] ?? '?',
                'Mensagem' => self::cut((string) ($c['message'] ?? ''), 300),
                'Arquivo' => ($c['file'] ?? '?') . ':' . ($c['line'] ?? '?'),
            ]],
            'request' => ['⏱️ Requisição lenta', [
                'Rota' => ($c['method'] ?? '') . ' ' . ($c['uri'] ?? ''),
                'Duração' => ($c['duration'] ?? '?') . 'ms',
                'Controller' => $c['controller_action'] ?? 'N/A',
            ]],
            'job' => ['🔥 Job falhou', [
                'Job' => $c['displayName'] ?? $c['name'] ?? '?',
                'Fila' => ($c['connection'] ?? '?') . ' / ' . ($c['queue'] ?? '?'),
                'Erro' => self::cut((string) ($c['exception']['message'] ?? ''), 300),
            ]],
            'query' => ['🐢 Query lenta', [
                'Tempo' => ($c['time_ms'] ?? '?') . 'ms',
                'Conexão' => $c['connection'] ?? '?',
                'SQL' => self::cut((string) ($c['sql'] ?? ''), 200),
                'Origem' => ($c['caller_file'] ?? 'N/A') . ':' . ($c['caller_line'] ?? 'N/A'),
            ]],
            'exception_rate' => ['📈 Pico de exceções', [
                'Exceções' => self::rate($c),
                'Última' => ($c['class'] ?? '?') . ': ' . self::cut((string) ($c['message'] ?? ''), 200),
            ]],
            'job_failure_rate' => ['📈 Muitos jobs falhando', [
                'Falhas' => self::rate($c),
                'Último' => $c['displayName'] ?? $c['name'] ?? '?',
            ]],
            'slow_query_rate' => ['📈 Muitas queries lentas', [
                'Queries' => self::rate($c),
                'Última' => self::cut((string) ($c['sql'] ?? ''), 200),
            ]],
            'error_rate' => ['📈 Taxa de erro alta', [
                'Erros 5xx' => sprintf('%s%% (%d de %d requests no último minuto; limite %s%%)', $c['percent'] ?? '?', $c['errors'] ?? 0, $c['requests'] ?? 0, $c['limit'] ?? '?'),
            ]],
            'volume' => ['📦 Volume alto no monitoring', [
                'Tipo' => $c['entry_type'] ?? '?',
                'Linhas' => self::rate($c),
                'Ação' => 'veja php artisan monitoring:stats e as opções do watcher',
            ]],
            default => ["Alerta: {$type}", []],
        };

        $lines = array_filter($lines, fn ($value) => $value !== '');
        $lines += [
            'App' => sprintf('%s (%s) @ %s', config('app.name', 'app'), config('app.env', '?'), gethostname() ?: '?'),
            'Horário' => self::now(),
        ];

        $server = self::serverName();
        $text = ($server !== '' ? "🖥 {$server}\n" : '') . "*{$subject}*\n\n";
        foreach ($lines as $label => $value) {
            $text .= "*{$label}:* {$value}\n";
        }

        return ['subject' => $subject, 'text' => $text];
    }

    /** monitoring.alerts.server_name, sem espaços nas pontas ('' = não configurado). */
    public static function serverName(): string
    {
        return trim((string) config('monitoring.alerts.server_name', ''));
    }

    /** Agora no fuso de monitoring.alerts.timezone (inválido/vazio = o da app). */
    private static function now(): string
    {
        $now = now();
        $tz = (string) config('monitoring.alerts.timezone', '');

        if ($tz !== '') {
            try {
                $now = $now->setTimezone($tz);
            } catch (\Throwable) {
                // fuso inválido: um alerta nunca pode falhar por causa disso
            }
        }

        return $now->format('Y-m-d H:i:s T');
    }

    private static function rate(array $c): string
    {
        return sprintf('%d em %s (limite %d)', $c['count'] ?? 0, $c['window'] ?? '?', $c['limit'] ?? 0);
    }

    private static function cut(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) . '…' : $value;
    }
}
