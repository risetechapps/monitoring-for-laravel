<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RiseTechApps\Monitoring\Services\Alerts\AlertMessage;

/**
 * Envia as notificações de alerta (Slack/Discord/Telegram/Webhook/Email) FORA da request.
 *
 * Antes, o AlertService disparava os 2 POST de webhook + o e-mail de forma
 * SÍNCRONA dentro da request que gerou o alerta — atrasando o envio da resposta
 * ao usuário e piorando justamente as requisições já lentas. Agora o AlertService
 * apenas enfileira; o I/O externo acontece no worker.
 *
 * Um job POR CANAL, com retry e backoff (`monitoring.alerts.retry`). Antes era
 * um job para os três canais com `$tries = 1` e cada envio num try/catch: uma
 * falha momentânea do webhook perdia o alerta. Com um canal por job, a nova
 * tentativa não reenvia o que já foi entregue nos outros canais. O teto de
 * tentativas e o cooldown do AlertService impedem a tempestade de jobs.
 */
class SendMonitoringAlertJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const array CHANNELS = ['slack', 'discord', 'telegram', 'webhook', 'email'];

    /** *negrito* do AlertMessage: só no início da linha (título e rótulos). */
    private const string BOLD = '/^\*([^*\n]+)\*/mu';

    /**
     * @param string|null $channel null = todos os canais configurados, sem retry
     *                             (formato antigo; jobs enfileirados antes do
     *                             deploy chegam assim).
     */
    public function __construct(
        public readonly string $message,
        public readonly string $subject,
        public readonly ?string $channel = null,
    ) {}

    /** Canais com destino configurado. */
    public static function configuredChannels(): array
    {
        $email = (array) config('monitoring.alerts.email', []);

        return array_values(array_filter([
            config('monitoring.alerts.slack_webhook') ? 'slack' : null,
            config('monitoring.alerts.discord_webhook') ? 'discord' : null,
            config('monitoring.alerts.telegram.bot_token') && config('monitoring.alerts.telegram.chat_id') ? 'telegram' : null,
            config('monitoring.alerts.webhook.url') ? 'webhook' : null,
            ($email['enabled'] ?? false) && !empty(array_filter((array) ($email['to'] ?? []))) ? 'email' : null,
        ]));
    }

    public function tries(): int
    {
        return $this->channel === null ? 1 : max(1, (int) config('monitoring.alerts.retry.tries', 3));
    }

    /** @return array<int, int> segundos entre as tentativas */
    public function backoff(): array
    {
        return array_map('intval', (array) config('monitoring.alerts.retry.backoff', [10, 60, 300]));
    }

    public function handle(): void
    {
        if ($this->channel === null) {
            foreach (self::configuredChannels() as $channel) {
                try {
                    $this->send($channel);
                } catch (\Throwable $e) {
                    $this->report($channel, $e);
                }
            }

            return;
        }

        // Falha propaga: a fila tenta de novo conforme tries()/backoff().
        $this->send($this->channel);
    }

    /** Última tentativa esgotada. */
    public function failed(\Throwable $e): void
    {
        $this->report((string) $this->channel, $e);
    }

    private function send(string $channel): void
    {
        match ($channel) {
            'slack'   => $this->sendSlack(),
            'discord' => $this->sendDiscord(),
            'telegram' => $this->sendTelegram(),
            'webhook' => $this->sendWebhook(),
            'email'   => $this->sendEmail(),
            default   => throw new \InvalidArgumentException("Canal de alerta desconhecido: {$channel}"),
        };
    }

    private function sendSlack(): void
    {
        $webhook = config('monitoring.alerts.slack_webhook');

        if (!$webhook) {
            return;
        }

        Http::timeout(10)->post($webhook, [
            'text'       => $this->message,
            'username'   => 'Monitoring Alerts',
            'icon_emoji' => ':warning:',
        ])->throw();
    }

    private function sendDiscord(): void
    {
        $webhook = config('monitoring.alerts.discord_webhook');

        if (!$webhook) {
            return;
        }

        Http::timeout(10)->post($webhook, [
            'content'  => $this->message,
            'username' => 'Monitoring Alerts',
        ])->throw();
    }

    private function sendTelegram(): void
    {
        $token = (string) config('monitoring.alerts.telegram.bot_token');
        $chat  = (string) config('monitoring.alerts.telegram.chat_id');

        if ($token === '' || $chat === '') {
            return;
        }

        // O texto vem em markdown simples (*negrito*). No Telegram vai como HTML:
        // o parse_mode Markdown recusa a mensagem inteira se uma exceção tiver
        // um _ ou * solto, e HTML só exige escapar <, > e &.
        $text = mb_substr($this->message, 0, 3500);
        // Negrito só no começo da linha (título e "*Rótulo:*"): um * dentro do
        // valor (SQL, mensagem de exceção) fica como está.
        $html = (string) preg_replace(self::BOLD, '<b>$1</b>', htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8'));

        $params = [
            'chat_id'                  => $chat,
            'text'                     => $html,
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => 'true',
        ];

        $thread = (string) config('monitoring.alerts.telegram.thread_id');
        if ($thread !== '') {
            $params['message_thread_id'] = $thread;
        }

        try {
            Http::timeout(10)->asForm()->post("https://api.telegram.org/bot{$token}/sendMessage", $params)->throw();
        } catch (\Throwable $e) {
            // A URL leva o token; erros de conexão do Guzzle repetem a URL na
            // mensagem, que iria para o log. Relança sem o token.
            throw new \RuntimeException(str_replace($token, '***', $e->getMessage()), (int) $e->getCode());
        }
    }

    private function sendWebhook(): void
    {
        $config = (array) config('monitoring.alerts.webhook', []);
        $url = (string) ($config['url'] ?? '');

        if ($url === '') {
            return;
        }

        if (($config['format'] ?? 'json') === 'text') {
            // Texto puro: o *negrito* do markdown vira texto limpo. O ntfy usa
            // o header Title como título da notificação.
            $body = (string) preg_replace(self::BOLD, '$1', $this->message);
            $headers = ['Content-Type' => 'text/plain; charset=utf-8', 'Title' => self::headerValue($this->subject)];
        } else {
            $body = (string) json_encode([
                'subject'     => $this->subject,
                'text'        => $this->message,
                'server'      => AlertMessage::serverName() ?: null,
                'app'         => config('app.name'),
                'environment' => config('app.env'),
                'host'        => gethostname() ?: null,
                'sent_at'     => now()->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $headers = ['Content-Type' => 'application/json'];
        }

        $headers['User-Agent'] = 'monitoring-for-laravel';

        if (!empty($config['secret'])) {
            $headers['X-Monitoring-Signature'] = 'sha256=' . hash_hmac('sha256', $body, (string) $config['secret']);
        }

        $request = Http::timeout(10)->withHeaders($headers);

        if (!empty($config['token'])) {
            $request = $request->withToken((string) $config['token']);
        }

        try {
            $request->withBody($body, $headers['Content-Type'])->post($url)->throw();
        } catch (\Throwable $e) {
            // A URL pode levar um segredo (ex.: webhook do n8n/Google Chat com
            // ?key=); não vai para o log.
            throw new \RuntimeException(str_replace($url, '<webhook>', $e->getMessage()), (int) $e->getCode());
        }
    }

    /** Header só aceita ASCII: o resto (emoji, acento) vai em RFC 2047, que o ntfy decodifica. */
    private static function headerValue(string $value): string
    {
        return preg_match('/[^\x20-\x7E]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }

    private function sendEmail(): void
    {
        $config = config('monitoring.alerts.email', []);

        if (!($config['enabled'] ?? false) || empty($config['to'])) {
            return;
        }

        $server = AlertMessage::serverName();
        $subject = $server !== '' ? "[MONITORING] {$this->subject} · {$server}" : "[MONITORING] {$this->subject}";

        Mail::raw($this->message, function ($mail) use ($config, $subject) {
            $mail->to($config['to'])
                ->from($config['from'])
                ->subject($subject);
        });
    }

    /**
     * Registra a falha de entrega direto em arquivo — como o Monitoring faz com
     * os próprios erros. Log::* passaria pelo ExceptionWatcher e, com alertas
     * de exceção ligados, uma falha de entrega viraria um novo alerta.
     */
    private function report(string $channel, \Throwable $e): void
    {
        try {
            file_put_contents(
                storage_path('logs/monitoring-internal.log'),
                sprintf(
                    "[%s] monitoring.ALERT_DELIVERY_FAILED channel=%s subject=%s error=%s\n",
                    date('Y-m-d H:i:s'),
                    $channel,
                    $this->subject,
                    $e->getMessage()
                ),
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable) {
        }
    }
}
