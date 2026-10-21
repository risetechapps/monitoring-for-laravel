<?php

declare(strict_types=1);

namespace RiseTechApps\Monitoring\Http\Request;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Base dos Form Requests das rotas do monitoring.
 *
 * - authorize(): true — a autorização é o `can:` de Routes (por ação).
 * - Erro de validação é SEMPRE JSON 422: as rotas são API, e o padrão do
 *   FormRequest redireciona quando o cliente não manda Accept: application/json.
 */
abstract class MonitoringRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Parâmetros inválidos.',
            'errors' => $validator->errors(),
        ], 422));
    }

    /** Booleano de query string: aceita 1/0, true/false (o ->boolean() lê os dois). */
    protected static function flag(): array
    {
        return ['nullable', 'in:0,1,true,false'];
    }

    /** Data do dia, como o painel envia. */
    protected static function day(): array
    {
        return ['nullable', 'date_format:Y-m-d'];
    }

    /**
     * `to` não anterior a `from`. Só quando `from` veio: sem ele, o
     * after_or_equal tentaria ler o literal "from" como data e reprovaria.
     */
    protected static function dayAfterFrom(FormRequest $request): array
    {
        return $request->filled('from') ? [...self::day(), 'after_or_equal:from'] : self::day();
    }

    /** Valor escalar (tags vêm do JSON do body: texto ou número). */
    protected static function scalar(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value !== null && !is_scalar($value)) {
                $fail("{$attribute} deve ser texto ou número.");
            }
        };
    }
}
