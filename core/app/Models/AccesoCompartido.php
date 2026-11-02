<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un invitado con sus permisos sobre un servidor del demonio Node. El dueño del servidor lo conoce solo el demonio. */
class AccesoCompartido extends Model
{
    public const MAX_POR_SERVIDOR = 10;

    protected $table = 'accesos_compartidos';

    protected $fillable = ['servidor_id', 'invitado_id', 'creado_por_id', 'permisos'];

    protected $casts = [
        'permisos' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function invitado(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'invitado_id');
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'creado_por_id');
    }

    /** @return list<string> solo claves conocidas y delegables, sin repetir (lo que haya en la base fuera de la matriz se ignora) */
    public function permisosEfectivos(): array
    {
        return array_values(array_intersect(PermisosServidor::DELEGABLES, (array) $this->permisos));
    }
}
