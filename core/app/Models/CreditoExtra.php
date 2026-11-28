<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lote de consultas extra de Mine AI comprado con un pago. Vence al terminar el período de la suscripción vigente al comprarlo. */
class CreditoExtra extends Model
{
    protected $table = 'creditos_extra';

    protected $fillable = ['cliente_id', 'pago_id', 'cantidad', 'restante', 'vencidos', 'vence_at'];

    protected $casts = [
        'cantidad' => 'integer',
        'restante' => 'integer',
        'vencidos' => 'integer',
        'vence_at' => 'datetime',
    ];

    /** Con saldo y sin pasar su fecha (la falta de suscripción vigente la controla CreditosMineAi). */
    public function scopeUsables(Builder $q): Builder
    {
        return $q->where('restante', '>', 0)->where(fn (Builder $w) => $w->whereNull('vence_at')->orWhere('vence_at', '>', now()));
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }
}
