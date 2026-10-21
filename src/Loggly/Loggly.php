<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Loggly;

use DateTime;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RiseTechApps\Monitoring\Entry\EntryType;
use RiseTechApps\Monitoring\Entry\IncomingEntry;
use RiseTechApps\Monitoring\Monitoring;
use RiseTechApps\Monitoring\Support\ExceptionDeduplicator;
use Throwable;

/**
 * Fluent API para registrar logs customizados no Monitoring.
 *
 * CORREÇÕES APLICADAS (v2.1):
 *
 * BUG #1 — CAUSA RAIZ (logs nunca gravados em HTTP):
 *   A classe não era registrada como singleton no ServiceProvider.
 *   app(Loggly::class) criava uma nova instância a cada chamada helper,
 *   com $logBuffer sempre vazio. O flushLogs() nunca era acionado em
 *   contexto HTTP (não-console). A instância era descartada pelo GC
 *   levando todos os logs com ela.
 *   FIX: MonitoringServiceProvider registra Loggly::class como singleton.
 *
 * BUG #2 — bufferSize ignorava a config do package:
 *   $bufferSize = 5 estava hardcoded. A opção monitoring.buffer_size
 *   era lida pelo Monitoring mas ignorada pela Loggly.
 *   FIX: removido o buffer interno inteiramente (ver Bug #3).
 *
 * BUG #3 — Double-buffering redundante:
 *   Loggly bufferizava internamente e depois chamava Monitoring::recordLoggly(),
 *   que adiciona ao buffer estático do Monitoring. Dois buffers em série
 *   sem nenhum benefício — duplicava a complexidade e ocultava o Bug #1.
 *   FIX: Loggly::log() chama sendToOutput() DIRETAMENTE, sem buffer próprio.
 *   O Monitoring já gerencia o buffer com flushBuffer() + terminating() hook.
 *
 * BUG ANTERIOR (v2.0 — mantido corrigido):
 *   Double-send: sendToOutput() era chamado imediatamente EM log() E novamente
 *   dentro de flushLogs() quando o buffer enchia. Cada entrada era enviada 2×.
 *   Já estava corrigido; mantida a correção com a nova arquitetura.
 */
class Loggly
{
    /** Número máximo de frames de stack trace armazenados */
    private const int MAX_TRACE_FRAMES = 20;

    /** Tamanho máximo (bytes) de cada propriedade individual */
    private const int MAX_PROPERTY_SIZE = 8192; // 8 KB

    private array $logLevels = [
        'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'model', 'debug',
    ];

    const EMERGENCY = 0;
    const ALERT     = 1;
    const CRITICAL  = 2;
    const ERROR     = 3;
    const WARNING   = 4;
    const NOTICE    = 5;
    const INFO      = 6;
    const MODEL     = 7;
    const DEBUG     = 8;

    private string  $level       = 'info';
    private array   $properties  = [];
    private ?string $performed   = null;
    private ?string $performedID = null;
    private ?array  $exception   = null;
    private array   $context     = [];
    private array   $tags        = [];
    private ?DateTime $timestamp = null;
    private ?array  $request     = null;
    private ?array  $response    = null;
    private string  $output      = 'loggly';
    private bool    $encryptLogs = false;

    // ─── Fluent API ──────────────────────────────────────────────────────────

    public function level(int|string $level): static
    {
        if (is_int($level) && isset($this->logLevels[$level])) {
            $this->level = $this->logLevels[$level];
        } elseif (is_string($level) && in_array($level, $this->logLevels, true)) {
            $this->level = $level;
        }
        return $this;
    }

    public function withProperties(array $properties = []): static
    {
        $this->properties = array_merge($this->properties, $properties);
        return $this;
    }

    public function performedOn(mixed $performed): static
    {
        if ($performed instanceof Model) {
            $this->performed   = $performed::class;
            $this->performedID = (string) $performed->getKey();
        } else {
            $this->performed = is_object($performed) ? $performed::class : (string) $performed;
        }
        return $this;
    }

    /**
     * Captura informações de exceção de forma enxuta.
     * O trace é truncado e os ARGUMENTOS são suprimidos para economizar memória.
     */
    public function exception(Throwable|string $exception): static
    {
        if ($exception instanceof Throwable) {
            $rawTrace = $exception->getTrace();
            $trace    = array_slice(
                array_map(
                    fn ($frame) => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'function'])),
                    $rawTrace
                ),
                0,
                self::MAX_TRACE_FRAMES
            );

            $this->exception = [
                'class'   => $exception::class,
                'message' => substr($exception->getMessage(), 0, 1000),
                'line'    => $exception->getLine(),
                'file'    => $exception->getFile(),
                'code'    => $exception->getCode(),
                'trace'   => $trace,
            ];
        } else {
            $this->exception = ['message' => substr((string) $exception, 0, 1000)];
        }

        return $this;
    }

    public function withContext(array $context): static
    {
        $this->context = array_merge($this->context, $context);
        return $this;
    }

    public function withTags(array $tags): static
    {
        $this->tags = array_merge($this->tags, $tags);
        return $this;
    }

    public function at(DateTime $timestamp): static
    {
        $this->timestamp = $timestamp;
        return $this;
    }

    /**
     * Anexa o request ao log.
     *
     * Com um objeto Request grava só método, URI e input. Antes era
     * `(array) $request`, que despeja as propriedades internas do objeto —
     * inclusive o corpo cru (`content`): a senha digitada no login ia em texto
     * puro para o banco. Senhas/tokens do input são ocultados no
     * IncomingEntry::toArray() (Support\Redactor).
     */
    public function withRequest(mixed $request): static
    {
        // Log nunca derruba a requisição: falha ao descrever = log sem o request.
        try {
            $this->request = $this->describeRequest($request);
        } catch (\Throwable) {
            $this->request = null;
        }

        return $this;
    }

    /**
     * Tamanho do arquivo enviado, ou null se ele já não está no /tmp.
     *
     * O log costuma vir DEPOIS de o arquivo ser movido para o storage (ex.: o
     * upload de mídia registra o sucesso após mover). getSize() faz stat no
     * caminho temporário e lançava RuntimeException — o log derrubava a
     * requisição com 500, inclusive no catch que tentava registrar o erro.
     */
    private static function fileSizeKb(\Symfony\Component\HttpFoundation\File\UploadedFile $file): ?float
    {
        try {
            return $file->isFile() ? round(($file->getSize() ?: 0) / 1024, 1) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function describeRequest(mixed $request): ?array
    {
        if (is_array($request)) {
            return $request;
        }

        if ($request instanceof \Symfony\Component\HttpFoundation\Request) {
            $input = $request instanceof \Illuminate\Http\Request
                ? $request->all()
                : array_merge($request->query->all(), $request->request->all());

            array_walk_recursive($input, function (&$value) {
                if ($value instanceof \SplFileInfo) {
                    $value = $value instanceof \Symfony\Component\HttpFoundation\File\UploadedFile
                        ? ['name' => $value->getClientOriginalName(), 'size_kb' => self::fileSizeKb($value)]
                        : ['name' => $value->getFilename()];
                }
            });

            return [
                'method' => $request->getMethod(),
                'uri'    => $request->getRequestUri(),
                'input'  => $input,
            ];
        }

        if ($request === null) {
            return null;
        }

        // Outros objetos: só o que é serializável publicamente (nunca o cast
        // (array), que expõe propriedades protegidas/privadas).
        $decoded = json_decode((string) json_encode($request, JSON_PARTIAL_OUTPUT_ON_ERROR), true);

        return is_array($decoded) ? $decoded : ['value' => $decoded];
    }

    public function withResponse(mixed $response): static
    {
        $this->response = is_string($response)
            ? $response
            : json_decode((string) json_encode($response, JSON_PARTIAL_OUTPUT_ON_ERROR), true);
        return $this;
    }

    public function to(string $output): static
    {
        $this->output = $output;
        return $this;
    }

    public function encrypt(): static
    {
        $this->encryptLogs = true;
        return $this;
    }

    public function setLevelFromConfig(): static
    {
        return $this->level('info');
    }

    // ─── Logging ─────────────────────────────────────────────────────────────

    /**
     * Registra a mensagem de log.
     *
     * CORREÇÃO v2.1: O buffer interno foi removido. Loggly delega
     * imediatamente para sendToOutput(), que encaminha ao Monitoring.
     * O Monitoring já possui buffer estático próprio (flushBuffer) e
     * é descarregado no hook terminating() — nenhum log se perde.
     *
     * A classe deve ser singleton (registrada no ServiceProvider) para
     * que o resetState() ao final deste método preserve o isolamento
     * correto entre chamadas encadeadas.
     */
    public function log(string $message): void
    {
        $this->withProperties($this->resolveCaller());

        $entry = IncomingEntry::make([
            'level'        => $this->level,
            'message'      => $this->encryptLogs ? encrypt($message) : $message,
            'properties'   => $this->sanitizeProperties($this->properties),
            'context'      => $this->context,
            'tags'         => $this->tags,
            'performed'    => $this->performed,
            'performed_id' => $this->performedID,
            'exception'    => $this->exception,
            'timestamp'    => $this->timestamp
                ? $this->timestamp->format('Y-m-d H:i:s')
                : now()->toDateTimeString(),
            'request'      => $this->request,
            'response'     => $this->response,
        ]);

        // Mesma exceção já gravada (pelo ExceptionWatcher ou antes, na janela):
        // só a referência. Só no banco — a primeira ocorrência precisa estar lá.
        if ($this->output === 'loggly' && Monitoring::isEnabled() && is_array($this->exception)) {
            $entry->content['exception'] = ExceptionDeduplicator::apply($this->exception, $entry->uuid);
        }

        // Despacha diretamente — sem buffer duplo.
        // Monitoring::record() possui circuit breaker e buffer próprio.
        $this->sendToOutput($entry);

        // Reseta estado fluente para garantir isolamento entre chamadas no singleton.
        $this->resetState();
    }

    /**
     * Despacha a entrada ao canal configurado.
     */
    private function sendToOutput(IncomingEntry $entry): void
    {
        match ($this->output) {
            'loggly' => Monitoring::recordLoggly($entry),
            'file'   => $this->writeToFile($entry),
            default  => throw new InvalidArgumentException("Unsupported Loggly output: {$this->output}"),
        };
    }

    /**
     * Canal de fallback seguro — não passa pelo sistema de eventos do Laravel.
     * Usado pelos catch blocks dos Watchers para evitar recursão infinita.
     */
    private function writeToFile(IncomingEntry $entry): void
    {
        try {

            $entry->setType(EntryType::LOG);

            $line = json_encode(
                $entry->toArray(),
                JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
            );

            file_put_contents(
                storage_path('logs/error-monitoring.log'),
                $line . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable $exception) {
            // Último recurso (fallback do fallback): usa error_log() nativo do PHP,
            // que NÃO passa pelo sistema de eventos do Laravel — evita a reentrância
            // MessageLogged → ExceptionWatcher → record() que um Log::* aqui dispararia.
            error_log(sprintf(
                '[monitoring] Loggly::writeToFile falhou: %s em %s:%d',
                $exception->getMessage(),
                $exception->getFile(),
                $exception->getLine()
            ));
        }
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Sanitiza propriedades, truncando valores que excedem o limite.
     */
    private function sanitizeProperties(array $props): array
    {
        $result = [];
        foreach ($props as $key => $value) {
            if (is_string($value) && strlen($value) > self::MAX_PROPERTY_SIZE) {
                $result[$key] = substr($value, 0, self::MAX_PROPERTY_SIZE) . '…[truncated]';
            } elseif (is_array($value) || is_object($value)) {
                $json = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
                if ($json && strlen($json) > self::MAX_PROPERTY_SIZE) {
                    $result[$key] = ['_purged' => 'Value too large (' . round(strlen($json) / 1024, 1) . 'KB)'];
                } else {
                    $result[$key] = $value;
                }
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /**
     * Resolve a origem do log (arquivo, linha, classe, função) direto dos frames
     * da pilha, sem depender do caminho do arquivo.
     *
     * O primeiro frame FORA da Loggly é o código que chamou ->log(): dele vêm a
     * classe e a função reais — funciona para app, package OU vendor (a versão
     * anterior derivava a classe do path e só reconhecia arquivos em app/,
     * perdendo a origem de qualquer log fora dele). O file/line exatos da
     * chamada ->log() estão no frame imediatamente anterior (o último frame
     * interno da Loggly).
     *
     * Custo e memória constantes e baixos: profundidade fixa (8), IGNORE_ARGS,
     * leitura direta — sem string parsing de path nem varredura casando classe.
     */
    private function resolveCaller(): array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);

        foreach ($trace as $i => $frame) {
            // Pula os frames internos da própria Loggly (log, resolveCaller).
            if (($frame['class'] ?? null) === self::class) {
                continue;
            }

            $callSite = $trace[$i - 1] ?? $frame;
            $file = $callSite['file'] ?? 'unknown';

            return [
                'file'     => $file,
                'line'     => $callSite['line'] ?? 0,
                // Classe real do frame; para chamador procedural/closure (sem
                // classe), tenta derivar do arquivo — mantém o suporte anterior a app/.
                'class'    => $frame['class'] ?? $this->fileToClass($file),
                'function' => $frame['function'],
            ];
        }

        return [
            'file'     => 'unknown',
            'line'     => 0,
            'function' => '{closure}',
            'class'    => 'anonymous',
        ];
    }

    public function fileToClass(string $filePath): string
    {
        $filePath = str_replace('/', '\\', $filePath);
        $pos = stripos($filePath, '\\app\\');
        if ($pos === false) {
            return 'anonymous';
        }
        $relativePath = substr($filePath, $pos + 5);
        $relativePath = (string) preg_replace('/\.php$/i', '', $relativePath);
        return 'App\\' . str_replace('/', '\\', $relativePath);
    }

    /**
     * Reseta o estado fluente após cada log().
     *
     * Como a classe é singleton, este reset garante que chamadas consecutivas
     * não vazem estado de uma chamada para a próxima. Exemplo correto:
     *
     *   logglyError()->exception($e)->log('msg1');  // level=error, exception=$e
     *   logglyInfo()->log('msg2');                   // level=info, sem exception ✓
     */
    private function resetState(): void
    {
        $this->level       = 'info';
        $this->properties  = [];
        $this->performed   = null;
        $this->performedID = null;
        $this->exception   = null;
        $this->context     = [];
        $this->tags        = [];
        $this->timestamp   = null;
        $this->request     = null;
        $this->response    = null;
        $this->output      = 'loggly';
        $this->encryptLogs = false;
    }
}
