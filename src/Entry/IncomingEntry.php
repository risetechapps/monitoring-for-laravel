<?php

namespace RiseTechApps\Monitoring\Entry;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use RiseTechApps\Monitoring\Services\BatchIdService;
use RiseTechApps\Monitoring\Support\Redactor;
use RiseTechApps\RiseTools\Features\Device\Device;

class IncomingEntry
{
    /** Headers de request mantidos quando `monitoring.kept_headers` não está no config. */
    public const array DEFAULT_KEPT_HEADERS = ['content-type', 'accept', 'user-agent', 'host', 'origin'];

    public string $uuid;
    public string $batchId;
    public string $type;
    public array $content = [];
    public mixed $tags = [];
    public Carbon|CarbonInterface $recordedAt;

    /** Dados do usuário — apenas primitivos, nunca o modelo Eloquent */
    private array $userData = [];

    /**
     * Cache de device do request em curso — evita múltiplas chamadas HTTP quando
     * várias entradas são gravadas no mesmo request.
     *
     * É estático, então precisa ser limpo entre requests via resetDeviceCache().
     * Sem isso, em Octane/FrankenPHP (onde o processo sobrevive ao request) o
     * device do primeiro usuário atendido pelo worker seria atribuído a todos
     * os seguintes.
     */
    private static ?array $deviceCache = null;

    /** Dados de device capturados no construtor */
    private array $deviceInfo = [];

    /**
     * Assinatura (user + device) já gravada por batch: batch_id => md5.
     *
     * user e device são os mesmos em todas as entradas de um request/job e
     * eram repetidos em cada linha — num request com centenas de entradas,
     * a maior parte do tamanho da tabela. Agora só a primeira entrada do
     * batch (ou a primeira depois de o contexto mudar, ex.: login) leva os
     * dois; as demais gravam null e a leitura recupera pelo batch_id.
     */
    private static array $batchContext = [];

    /** Teto de batches lembrados (processos longos com batch por tempo). */
    private const int BATCH_CONTEXT_MAX = 256;

    public function __construct(array $content, ?string $uuid = null)
    {
        $this->uuid = $uuid ?: self::generateUuid();
        $this->recordedAt = now();

        if (array_key_exists('tags', $content)) {
            $this->tags = $content['tags'];
            unset($content['tags']);
        }

        // hostname não vai mais no content de cada linha: segue com o device,
        // gravado uma vez por batch (ver firstWithContext). A API o devolve em
        // content.hostname.
        $this->content = $content;

        // O batch é resolvido AQUI, não em toArray().
        //
        // A entrada fica no buffer até o flush, e quem a produziu pode ter
        // encerrado seu batch nesse meio-tempo (JobWatcher chama forceDelete()
        // logo após registrar). Resolver na serialização faria a entrada receber
        // um batch novo e perder a correlação com o resto do job.
        //
        // getBatchId() cria um sob demanda e reaproveita o existente, então a
        // primeira entrada do request define o batch e as seguintes o herdam.
        $this->batchId = (string) app(BatchIdService::class)->getBatchId();

        // Captura device uma vez por request (ver resetDeviceCache).
        //
        // Geolocalização desligada por padrão: no risetools ela é uma chamada
        // HTTP externa (até 6s) e esta é a PRIMEIRA entrada do request —
        // normalmente a do RequestWatcher, antes da resposta ir ao cliente.
        // (Com risetools < 3.1 o argumento é ignorado e o geo continua.)
        if (self::$deviceCache === null) {
            try {
                self::$deviceCache = Device::info((bool) config('monitoring.device.geo_ip', false));
            } catch (\Throwable) {
                self::$deviceCache = [];
            }
        }

        $this->deviceInfo = self::$deviceCache + ['server_hostname' => (string) gethostname()];
    }

    public static function make(mixed ...$arguments): static
    {
        return new static(...$arguments);
    }

    /**
     * Limpa o cache de device. Chamado ao fim de cada request para que o
     * próximo não herde o device do anterior em processos persistentes.
     */
    public static function resetDeviceCache(): void
    {
        self::$deviceCache = null;
        self::$batchContext = [];
        \RiseTechApps\Monitoring\Support\ExceptionDeduplicator::reset();
    }

    public function batchId(string $batchId): static
    {
        $this->batchId = $batchId;
        return $this;
    }

    public function type(string $type): static
    {
        $this->type = $type;
        return $this;
    }

    /** Armazena apenas dados primitivos do usuário — nunca o modelo Eloquent completo */
    public function user(Authenticatable $user): static
    {
        // Contrato, não Foundation\Auth\User: guard com GenericUser ou model
        // próprio (só implementando Authenticatable) dava TypeError, engolido
        // pelo record(), e a entrada ficava sem usuário.
        $this->userData = [
            'id'    => $user->getAuthIdentifier(),
            'name'  => data_get($user, 'name'),
            'email' => data_get($user, 'email'),
        ];
        $this->tags(['user_id' => $user->getAuthIdentifier()]);
        return $this;
    }

    public function tags(array $tags): static
    {
        // array_unique() compara VALORES: com tags chave => valor, duas chaves
        // de mesmo valor perdiam uma delas. A
        // deduplicação só vale para as tags de lista ('metric:gauge', ...);
        // chave nomeada repetida é sobrescrita pelo array_merge.
        $merged = array_merge((array) $this->tags, $tags);

        $named = array_filter($merged, 'is_string', ARRAY_FILTER_USE_KEY);
        $list  = array_values(array_unique(array_filter($merged, 'is_int', ARRAY_FILTER_USE_KEY), SORT_REGULAR));

        $this->tags = array_merge($list, $named);
        return $this;
    }

    protected static function generateUuid(): string
    {
        // UUID v7: ordenado por tempo (índice B-tree sem fragmentar).
        // symfony/uid vem com o laravel/framework.
        return \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
    }

    public function setType(string $type): static
    {
        $this->type = $type;
        return $this;
    }

    public function toArray(): array
    {
        $user   = !empty($this->userData) ? $this->userData : null;
        $device = $this->deviceInfo;

        if (!$this->firstWithContext($user, $device)) {
            // Mesmo contexto de uma entrada anterior do batch: só ela o guarda.
            $user = $device = null;
        }

        return [
            'uuid'       => $this->uuid,
            'batch_id'   => $this->batchId,
            'type'       => $this->type,
            'content'    => $this->encodeContent($this->content),
            'tags'       => $this->tags,
            'user'       => $user,
            'created_at' => $this->recordedAt->toDateTimeString(),
            'device'     => $device,
        ];
    }

    /**
     * Esta é a primeira entrada do batch com este user + device?
     * Registra a assinatura — chamar uma vez por entrada (Monitoring::record).
     */
    private function firstWithContext(?array $user, array $device): bool
    {
        if (!config('monitoring.dedupe_batch_context', true)) {
            return true;
        }

        $hash = md5((string) json_encode([$user, $device], JSON_PARTIAL_OUTPUT_ON_ERROR));

        if ((self::$batchContext[$this->batchId] ?? null) === $hash) {
            return false;
        }

        unset(self::$batchContext[$this->batchId]);
        self::$batchContext[$this->batchId] = $hash;

        if (count(self::$batchContext) > self::BATCH_CONTEXT_MAX) {
            array_shift(self::$batchContext);
        }

        return true;
    }

    /** Campos com teto próprio (response: size_limit) ou que não podem ser cortados. */
    private const array UNCAPPED_FIELDS = ['response', 'trace', 'line_preview', 'exception'];

    /**
     * Teto por campo (`monitoring.max_field_kb`): payload do request, context,
     * properties e input do Loggly, payload de job/evento... Sem ele o único
     * limite era o de 100KB da entrada inteira — um formulário grande ou um
     * base64 gravava até 100KB por linha. Campo acima vira um marcador com o
     * tamanho; um array é cortado nos filhos (mantém method/uri e corta input).
     */
    private static function capFields(array $content): array
    {
        $limit = (int) config('monitoring.max_field_kb', 16) * 1024;

        if ($limit <= 0) {
            return $content;
        }

        foreach ($content as $key => $value) {
            if (!in_array($key, self::UNCAPPED_FIELDS, true)) {
                $content[$key] = self::cap($value, $limit, 1);
            }
        }

        return $content;
    }

    private static function cap(mixed $value, int $limit, int $depth): mixed
    {
        if (is_string($value)) {
            return strlen($value) > $limit
                ? substr($value, 0, $limit) . '…[truncated ' . round(strlen($value) / 1024, 1) . 'KB]'
                : $value;
        }

        if (!is_array($value)) {
            return $value;
        }

        $size = strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        if ($size <= $limit) {
            return $value;
        }

        // Um nível abaixo: cada filho com a sua parte do teto.
        if ($depth > 0 && count($value) > 1) {
            $share = intdiv($limit, count($value));
            $capped = array_map(fn ($child) => self::cap($child, $share, $depth - 1), $value);

            if (strlen((string) json_encode($capped, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)) <= $limit) {
                return $capped;
            }
        }

        return ['_purged' => 'Too large (' . round($size / 1024, 1) . 'KB)'];
    }

    private function encodeContent(array $content): string
    {
        // Ponto único de ocultação: toda entrada (watchers e Loggly) passa aqui.
        $content = Redactor::redact($content);

        // Trunca o response body se for maior que 32KB
        if (isset($content['response']) && is_array($content['response'])) {
            $encoded = json_encode($content['response'], JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($encoded && strlen($encoded) > 32768) {
                $content['response'] = ['_purged' => 'Response too large (' . round(strlen($encoded) / 1024, 1) . 'KB)'];
            }
        }

        // Mantém apenas headers essenciais (lista em `monitoring.kept_headers`)
        if (isset($content['headers']) && is_array($content['headers'])) {
            $kept = array_map('strtolower', (array) config('monitoring.kept_headers', self::DEFAULT_KEPT_HEADERS));
            $content['headers'] = array_intersect_key($content['headers'], array_flip($kept));
        }

        // Remove session — raramente útil e pode ser grande
        unset($content['session']);

        $content = self::capFields($content);

        $json = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if ($json === false || strlen($json) > 102400) { // 100KB máximo
            return '{"_purged":"Content too large to serialize"}';
        }

        return $json;
    }
}
