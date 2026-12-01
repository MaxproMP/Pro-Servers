<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pago extends Model
{
    protected $table = 'pagos';

    protected $attributes = ['concepto' => 'plan'];

    protected $fillable = [
        'suscripcion_id',
        'monto',
        'pasarela_pago',
        'medio_pago',
        'transaccion_id',
        'estado',
        'fecha_transaccion',
        'monto_ars',
        'tasa_ars', // pesos por dólar fijados al crear el pago (comprobante)
        'vence_at',
        'referencia_pasarela',
        'confirmado_por_id',
        'confirmado_at',
        'concepto', // plan | creditos
        'creditos', // consultas de Mine AI del paquete (solo concepto creditos)
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'fecha_transaccion' => 'datetime',
        'monto_ars' => 'decimal:2',
        'tasa_ars' => 'decimal:4',
        'vence_at' => 'datetime',
        'confirmado_at' => 'datetime',
        'creditos' => 'integer',
    ];

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class);
    }

    public function auditoriasReembolso(): HasMany
    {
        return $this->hasMany(AuditoriaReembolso::class);
    }
}
