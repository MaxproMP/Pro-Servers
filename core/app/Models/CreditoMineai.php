<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Uso del cupo mensual de Mine AI de un cliente (los créditos extra están en CreditoExtra, por lote). */
class CreditoMineai extends Model
{
    protected $table = 'creditos_mineai';

    protected $fillable = ['cliente_id', 'periodo_desde', 'cupo_usado'];

    protected $casts = [
        'periodo_desde' => 'datetime',
        'cupo_usado' => 'integer',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }
}
