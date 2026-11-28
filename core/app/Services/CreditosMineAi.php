<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Cliente;
use App\Models\CreditoExtra;
use App\Models\CreditoMineai;
use App\Models\Pago;
use App\Models\Suscripcion;
use App\Support\Catalogo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Saldo de Mine AI. Cada consulta descuenta 1 crédito en el servidor ANTES de llamar a la IA: primero del cupo mensual del
 * plan y, cuando se termina, del lote extra que vence antes. El descuento es un UPDATE condicional (… WHERE saldo > 0)
 * con la fila del cliente bloqueada, así dos consultas simultáneas nunca gastan más de lo que hay.
 *
 * - El cupo se renueva cada mes contando desde el inicio de la suscripción vigente (también en la prueba gratis). Al
 *   cambiar de plan, la suscripción nueva arranca su período con el cupo del plan nuevo.
 * - Los extra vencen al terminar el período de la suscripción vigente al comprarlos (creditos_extra.vence_at). Si la
 *   suscripción se cancela o vence antes, vencen ese día: sin suscripción vigente no se usan. Al cambiar de plan conservan
 *   su fecha original.
 */
final class CreditosMineAi
{
    private function vigente(Cliente|int $cliente): ?Suscripcion
    {
        $id = $cliente instanceof Cliente ? $cliente->id : $cliente;

        return Suscripcion::with('plan')->where('cliente_id', $id)->vigentes()->latest('id')->first();
    }

    /** Período mensual en curso de la suscripción: [desde, hasta]. */
    private function periodo(Suscripcion $s): array
    {
        $ancla = CarbonImmutable::parse($s->fecha_inicio ?? $s->created_at);
        $ahora = CarbonImmutable::now();
        $meses = max(0, (int) floor($ancla->floatDiffInMonths($ahora)));
        $desde = $ancla->addMonthsNoOverflow($meses);
        if ($desde->greaterThan($ahora)) {
            $desde = $ancla->addMonthsNoOverflow(max(0, $meses - 1));
        }

        return [$desde, $desde->addMonthNoOverflow()];
    }

    /** Lotes extra que se pueden usar: con saldo, sin pasar su fecha y con una suscripción vigente. */
    private function extrasUsables(int $clienteId, bool $hayVigente)
    {
        return CreditoExtra::where('cliente_id', $clienteId)->usables()->when(! $hayVigente, fn ($q) => $q->whereRaw('1 = 0'));
    }

    /**
     * Zona de Hielo (términos §2.3): cuenta congelada por el staff, o plan vencido por falta de pago (suscripción
     * "vencida" sin otra vigente). Ahí no se usan consultas.
     */
    public function enZonaDeHielo(Cliente $cliente): bool
    {
        return $cliente->estado === 'congelado'
            || (Suscripcion::where('cliente_id', $cliente->id)->where('estado', 'vencida')->exists()
                && ! Suscripcion::where('cliente_id', $cliente->id)->vigentes()->exists());
    }

    /** Lo que ve el cliente: cupo, usadas, extra vigentes con su próximo vencimiento, total y próxima renovación. */
    public function saldo(Cliente $cliente): array
    {
        $s = $this->vigente($cliente);
        [$desde, $renueva] = $s ? $this->periodo($s) : [null, null];
        $f = CreditoMineai::where('cliente_id', $cliente->id)->first();
        $cupo = Catalogo::cupoIa($s?->plan?->nombre);
        $usadas = $f && $desde && $f->periodo_desde?->equalTo($desde) ? min($cupo, $f->cupo_usado) : 0;
        $lotes = $this->extrasUsables($cliente->id, $s !== null);
        $extra = (int) (clone $lotes)->sum('restante');
        $venceExtra = $extra > 0 ? (clone $lotes)->whereNotNull('vence_at')->min('vence_at') : null;

        return [
            'plan' => $s?->plan?->nombre,
            'cupo_mensual' => $cupo,
            'usadas_mes' => $usadas,
            'cupo_restante' => max(0, $cupo - $usadas),
            'extra' => $extra,
            'extra_vence_at' => $venceExtra ? CarbonImmutable::parse($venceExtra)->toIso8601String() : null,
            'disponibles' => max(0, $cupo - $usadas) + $extra,
            'renueva_at' => $renueva?->toIso8601String(),
        ];
    }

    /**
     * Descuenta una consulta. Devuelve ['origen' => 'cupo'|'extra', 'lote' => id del lote extra o null], o null si no hay saldo.
     */
    public function reservar(Cliente $cliente): ?array
    {
        $s = $this->vigente($cliente);
        $desde = $s ? $this->periodo($s)[0] : null;
        $cupo = Catalogo::cupoIa($s?->plan?->nombre);
        $id = CreditoMineai::createOrFirst(['cliente_id' => $cliente->id])->id;

        return DB::transaction(function () use ($id, $cupo, $desde, $cliente, $s): ?array {
            // La fila del cliente se bloquea: cupo y lotes se descuentan de a una consulta por cliente.
            $f = CreditoMineai::whereKey($id)->lockForUpdate()->firstOrFail();
            // Período nuevo (renovación mensual o suscripción nueva): el cupo arranca de cero.
            if ($desde !== null && ! $f->periodo_desde?->equalTo($desde)) {
                CreditoMineai::whereKey($id)->update(['periodo_desde' => $desde, 'cupo_usado' => 0]);
            }
            if ($cupo > 0 && CreditoMineai::whereKey($id)->where('cupo_usado', '<', $cupo)->increment('cupo_usado') === 1) {
                return ['origen' => 'cupo', 'lote' => null];
            }
            // El lote que vence antes primero; los que no tienen fecha, al final.
            $lote = $this->extrasUsables($cliente->id, $s !== null)
                ->orderByRaw('CASE WHEN vence_at IS NULL THEN 1 ELSE 0 END')->orderBy('vence_at')->orderBy('id')->first();
            if ($lote && CreditoExtra::whereKey($lote->id)->where('restante', '>', 0)->decrement('restante') === 1) {
                return ['origen' => 'extra', 'lote' => $lote->id];
            }

            return null;
        });
    }

    /** Devuelve la consulta descontada cuando la IA no respondió (no es culpa del cliente). */
    public function devolver(Cliente $cliente, array $reserva): void
    {
        if ($reserva['origen'] === 'cupo') {
            CreditoMineai::where('cliente_id', $cliente->id)->where('cupo_usado', '>', 0)->decrement('cupo_usado');
        } elseif ($reserva['origen'] === 'extra' && $reserva['lote']) {
            // Si el lote venció mientras tanto, la consulta devuelta vence con él.
            CreditoExtra::whereKey($reserva['lote'])->whereRaw('restante + vencidos < cantidad')->increment('restante');
        }
    }

    /**
     * Acredita el lote de un pago de créditos. Vence al terminar el período de la suscripción vigente del cliente (la del
     * pago si ya no hay otra). Idempotente: un lote por pago (clave única). Lo llama ActivadorPagos en la transacción del pago.
     */
    public function acreditarExtra(Pago $pago): void
    {
        if (CreditoExtra::where('pago_id', $pago->id)->exists()) {
            return;
        }
        $clienteId = (int) Suscripcion::withTrashed()->whereKey($pago->suscripcion_id)->value('cliente_id');
        $s = $this->vigente($clienteId) ?? Suscripcion::withTrashed()->find($pago->suscripcion_id);
        CreditoExtra::create(['cliente_id' => $clienteId, 'pago_id' => $pago->id, 'cantidad' => (int) $pago->creditos,
            'restante' => (int) $pago->creditos, 'vence_at' => $s?->trial_ends_at ?? $s?->fecha_vencimiento]);
    }

    /** Reembolso de un paquete: se quita lo que quede de ese lote. Devuelve cuántas consultas quitó. */
    public function quitarExtra(Pago $pago): int
    {
        $lote = CreditoExtra::where('pago_id', $pago->id)->lockForUpdate()->first();
        if (! $lote || $lote->restante === 0) {
            return 0;
        }
        CreditoExtra::whereKey($lote->id)->update(['restante' => 0]);

        return $lote->restante;
    }

    /**
     * Pasa a "vencidos" lo que quede de los lotes que vencieron: por fecha, o porque el cliente se quedó sin suscripción
     * vigente (cancelada, vencida o reembolsada). Lo corre mineai:vencer-extras. Devuelve [lotes, consultas].
     */
    public function vencerExtras(bool $simular = false): array
    {
        $lotes = 0;
        $consultas = 0;
        CreditoExtra::where('restante', '>', 0)->orderBy('id')->each(function (CreditoExtra $l) use (&$lotes, &$consultas, $simular): void {
            $vencido = ($l->vence_at !== null && $l->vence_at->lessThanOrEqualTo(now()))
                || ! Suscripcion::where('cliente_id', $l->cliente_id)->vigentes()->exists();
            if (! $vencido) {
                return;
            }
            $lotes++;
            $consultas += $l->restante;
            if (! $simular) {
                // Condicional sobre el saldo leído: si justo se usó una consulta, queda para la próxima corrida.
                CreditoExtra::whereKey($l->id)->where('restante', $l->restante)
                    ->update(['vencidos' => DB::raw('vencidos + restante'), 'restante' => 0]);
            }
        });

        return [$lotes, $consultas];
    }
}
