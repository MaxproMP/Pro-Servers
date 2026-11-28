<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente del servicio interno de Mine AI (mineai/, Python). Nunca lanza: devuelve ok=false con el motivo, para que quien
 * llama devuelva el crédito. El servicio elige el proveedor (MINE_AI_PROVIDER: groq o bedrock) y recorta el log.
 */
final class MineAiCliente
{
    /**
     * @return array{ok: true, respuesta: string, tokens_entrada: int, tokens_salida: int, proveedor: string, modelo: string}
     *       | array{ok: false, motivo: string}
     */
    public function consultar(string $log, string $idioma = 'es', ?string $pregunta = null): array
    {
        $c = config('services.mineai');
        if (blank($c['token'] ?? null) || blank($c['url'] ?? null)) {
            return ['ok' => false, 'motivo' => 'no_configurado'];
        }
        try {
            $r = Http::acceptJson()->withHeaders(['X-Internal-Token' => (string) $c['token']])
                ->timeout((int) $c['timeout'])->connectTimeout(5)
                ->post(rtrim((string) $c['url'], '/').'/consultar', array_filter([
                    'pregunta' => $pregunta,
                    'log' => $log,
                    'idioma' => $idioma,
                    'max_tokens_entrada' => (int) $c['max_tokens_entrada'],
                ], fn ($v) => $v !== null));
        } catch (ConnectionException $e) {
            Log::warning('Mine AI: el servicio no responde', ['error' => $e->getMessage()]);

            return ['ok' => false, 'motivo' => 'sin_respuesta'];
        }
        $d = (array) $r->json();
        if (! $r->successful() || ! is_string($d['respuesta'] ?? null)) {
            Log::warning('Mine AI: el servicio respondió con error', ['status' => $r->status(), 'detalle' => $d['detail'] ?? null]);

            return ['ok' => false, 'motivo' => 'error_'.$r->status()];
        }

        return [
            'ok' => true,
            'respuesta' => $d['respuesta'],
            'tokens_entrada' => max(0, (int) ($d['tokens_entrada'] ?? 0)),
            'tokens_salida' => max(0, (int) ($d['tokens_salida'] ?? 0)),
            'proveedor' => substr((string) ($d['proveedor'] ?? ''), 0, 20),
            'modelo' => substr((string) ($d['modelo'] ?? ''), 0, 120),
        ];
    }

    /** El modelo devuelve JSON con mensaje, paso_a_paso, etc. Si no lo es, el texto entero va como mensaje. */
    public static function analisis(string $respuesta): array
    {
        $t = trim($respuesta);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $t, $m)) {
            $t = $m[1];
        }
        $a = json_decode($t, true);

        return is_array($a) && isset($a['mensaje']) ? $a : ['mensaje' => $respuesta, 'paso_a_paso' => []];
    }
}
