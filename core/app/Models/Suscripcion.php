<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Suscripcion extends Model
{
    use SoftDeletes;

    protected $table = 'suscripciones';

    protected $fillable = [
        'cliente_id',
        'plan_id',
        'estado',
        'fecha_inicio',
        'fecha_vencimiento',
        'ciclo_meses',
        'trial_ends_at',
        'congelar_pendiente_desde',
        'descongelar_pendiente_desde',
    ];

    protected $casts = [
        'fecha_inicio' => 'datetime',
        'fecha_vencimiento' => 'datetime',
        'congelar_pendiente_desde' => 'datetime',
        'descongelar_pendiente_desde' => 'datetime',
        'trial_ends_at' => 'datetime',
    ];

    /**
     * Vigentes: activas y dentro de su plazo. Una fecha nula no vence (no se castiga lo que no tiene fecha); una pasada sí,
     * tanto en las pagas (fecha_vencimiento) como en las pruebas (trial_ends_at). El período de gracia NO entra acá: solo
     * retrasa el congelado de los servidores (suscripciones:vencer), no devuelve el derecho a desplegar ni a las funciones del plan.
     */
    public function scopeVigentes(Builder $q): Builder
    {
        return $q->where('estado', 'activa')
            ->where(fn (Builder $w) => $w->whereNull('fecha_vencimiento')->orWhere('fecha_vencimiento', '>', now()))
            ->where(fn (Builder $w) => $w->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', now()));
    }

    /** Vigentes que generan ingresos (excluye pruebas gratis). */
    public function scopePagas(Builder $q): Builder
    {
        return $q->vigentes()->whereNull('trial_ends_at');
    }

    public function enPrueba(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class);
    }

    public function server(): HasOne
    {
        return $this->hasOne(Server::class, 'suscripcion_id');
    }
}
