<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Código de respaldo del 2FA (formato XXXX-XXXX, un solo uso). Solo se guarda el hash: el código en claro
 * se muestra una vez, al generarlo, y no se puede volver a obtener.
 */
class CodigoRespaldo2fa extends Model
{
    public const CANTIDAD = 10;

    public const UPDATED_AT = null;

    protected $table = 'codigos_respaldo_2fa';

    protected $fillable = ['cliente_id', 'code_hash', 'used_at'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** Normaliza lo que escribe el usuario ("1234 5678", "12345678") a "1234-5678"; null si no son 8 dígitos. */
    public static function normalizar(string $texto): ?string
    {
        $digitos = preg_replace('/\D/', '', $texto);

        return strlen($digitos) === 8 ? substr($digitos, 0, 4).'-'.substr($digitos, 4) : null;
    }

    /** Cuántos códigos sin usar le quedan al cliente. */
    public static function restantes(int $clienteId): int
    {
        return self::where('cliente_id', $clienteId)->whereNull('used_at')->count();
    }

    /**
     * Reemplaza todos los códigos del cliente por CANTIDAD nuevos y los devuelve en claro (única vez).
     * Los anteriores dejan de servir en la misma transacción.
     *
     * @return list<string>
     */
    public static function generar(int $clienteId): array
    {
        $codigos = [];
        while (count($codigos) < self::CANTIDAD) {
            $codigos[sprintf('%04d-%04d', random_int(0, 9999), random_int(0, 9999))] = true;
        }
        $codigos = array_keys($codigos);

        DB::transaction(function () use ($clienteId, $codigos): void {
            self::where('cliente_id', $clienteId)->delete();
            foreach ($codigos as $codigo) {
                self::create(['cliente_id' => $clienteId, 'code_hash' => Hash::make($codigo)]);
            }
        });

        return $codigos;
    }

    /** Borra todos los códigos del cliente (al desactivar el 2FA). */
    public static function olvidar(int $clienteId): void
    {
        self::where('cliente_id', $clienteId)->delete();
    }

    /**
     * Consume un código: 'ok' si era válido y quedó usado, 'usado' si ya se había usado, 'invalido' si no existe.
     * El UPDATE condicionado a used_at IS NULL es atómico: ante dos peticiones iguales solo una gana.
     */
    public static function consumir(int $clienteId, string $codigo): string
    {
        foreach (self::where('cliente_id', $clienteId)->get() as $fila) {
            if (! Hash::check($codigo, $fila->code_hash)) {
                continue;
            }
            if ($fila->used_at !== null) {
                return 'usado';
            }

            return self::where('id', $fila->id)->whereNull('used_at')->update(['used_at' => now()]) === 1 ? 'ok' : 'usado';
        }

        return 'invalido';
    }
}
