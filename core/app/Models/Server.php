<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SIN USO (diciembre de 2026). El registro de servidores de Minecraft vive en MongoDB (colección "servidores", la escribe el
 * demonio Node: backend/lib/registro.js), con dueño, cliente_id y suscripcion_id. Esta tabla de Azure SQL queda vacía y no se
 * borra; solo la limpia el borrado de un cliente. Ver docs/SERVIDORES_MONGODB.md.
 */
class Server extends Model
{

    protected $table = 'servers';

    protected $fillable = [
        'suscripcion_id',
        'transaction_id',
        'container_id',     // El ID real del contenedor Docker
        'port',             // El puerto asignado por Playit.gg o Docker
        'status',           // 'pending', 'active', 'failed_deployment', 'paused'
    ];

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class);
    }
}
