<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Llave de acceso (passkey) de un cliente. La clave pública y el contador están en `registro`; nunca se exponen por la API. */
class LlaveAcceso extends Model
{
    protected $table = 'llaves_acceso';

    protected $fillable = ['cliente_id', 'nombre', 'credential_id', 'registro', 'ultimo_uso_at'];

    protected $hidden = ['registro', 'credential_id'];

    protected $casts = [
        'ultimo_uso_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
