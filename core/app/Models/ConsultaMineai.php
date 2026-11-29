<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una consulta a Mine AI: de dónde salió el crédito y los tokens que informó el proveedor (para medir el costo real). */
class ConsultaMineai extends Model
{
    protected $table = 'consultas_mineai';

    protected $fillable = ['cliente_id', 'solicitante_id', 'ticket_id', 'servidor_id', 'origen', 'estado', 'proveedor', 'modelo', 'tokens_entrada', 'tokens_salida'];

    protected $casts = [
        'tokens_entrada' => 'integer',
        'tokens_salida' => 'integer',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }
}
