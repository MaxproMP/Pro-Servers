<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Enlace de un solo uso, enviado al correo registrado, para quitar el 2FA de una cuenta que perdió el teléfono
 * y los códigos de respaldo. Vence a los 30 minutos y solo sirve junto con un inicio de sesión reciente de Firebase
 * de esa misma cuenta. Soporte puede reenviarlo, pero no puede desactivar el 2FA por su cuenta.
 */
class Recuperacion2fa extends Model
{
    public const MINUTOS_VIGENCIA = 30;

    public const UPDATED_AT = null;

    protected $table = 'recuperaciones_2fa';

    protected $fillable = ['cliente_id', 'token_hash', 'origen', 'staff_id', 'expira_at', 'usado_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expira_at' => 'datetime',
        'usado_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Crea un enlace nuevo y devuelve el token en claro (única vez; en la base queda solo su hash).
     * Los enlaces anteriores todavía vigentes de ese cliente vencen en el acto.
     */
    public static function crear(int $clienteId, string $origen, ?int $staffId = null): string
    {
        self::where('cliente_id', $clienteId)->whereNull('usado_at')->where('expira_at', '>', now())->update(['expira_at' => now()]);

        $token = Str::random(48);
        self::create([
            'cliente_id' => $clienteId,
            'token_hash' => self::hash($token),
            'origen' => $origen,
            'staff_id' => $staffId,
            'expira_at' => now()->addMinutes(self::MINUTOS_VIGENCIA),
        ]);

        return $token;
    }

    /**
     * Consume el enlace: 'ok', 'invalido' (no existe), 'ajeno' (es de otra cuenta; no se consume),
     * 'usado' o 'expirado'. El UPDATE condicionado es atómico: ante dos canjes iguales solo uno gana.
     */
    public static function canjear(string $token, int $clienteId): string
    {
        $fila = self::where('token_hash', self::hash($token))->first();
        if (! $fila) {
            return 'invalido';
        }
        if ((int) $fila->cliente_id !== $clienteId) {
            return 'ajeno';
        }
        if ($fila->usado_at !== null) {
            return 'usado';
        }
        if ($fila->expira_at->lte(now())) {
            return 'expirado';
        }

        return self::where('id', $fila->id)->whereNull('usado_at')->where('expira_at', '>', now())->update(['usado_at' => now()]) === 1 ? 'ok' : 'usado';
    }
}
