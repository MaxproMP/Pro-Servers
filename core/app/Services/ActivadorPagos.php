<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Idioma;
use App\Mail\PaymentReceiptMail;
use App\Models\Cliente;
use App\Models\CreditoExtra;
use App\Models\Pago;
use App\Models\Suscripcion;
use App\Support\CorreoFormato;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Único camino para pasar un pago a "completado" y activar su suscripción.
 * Lo usan los webhooks verificados de las pasarelas y la confirmación manual desde el Panel Admin.
 */
final class ActivadorPagos
{
    /**
     * Estados de pago que ningún aviso de la pasarela puede revertir.
     * 'anulado': el staff lo anuló sin cobrar; si después llega un pago aprobado, no activa nada y el dinero se devuelve a mano.
     */
    public const ESTADOS_TERMINALES = ['reembolsado', 'contracargo', 'anulado'];

    public function __construct(private NodeClient $node) {}

    /**
     * Marca un pago completado como reembolsado y da de baja su suscripción en la misma transacción.
     * Devuelve false si el pago ya no estaba completado (otro reembolso o aviso ganó la carrera).
     *
     * Reglas de negocio (sin prorrateo):
     * - Cualquier reembolso, total o parcial, da de baja la suscripción completa.
     * - Si la suscripción acumulaba renovaciones (varios pagos sumados al vencimiento), reembolsar uno solo de
     *   esos pagos también la da de baja entera: se pierde el tiempo de los otros ciclos. Los demás pagos quedan
     *   `completado` en contabilidad; si corresponde devolverlos se reembolsan uno por uno.
     */
    public function reembolsar(Pago $pago): bool
    {
        return $this->darDeBaja($pago, 'reembolsado');
    }

    /**
     * Contracargo abierto (aviso de Mercado Pago validado contra su API): mismo efecto que un reembolso, con el pago en
     * 'contracargo'. La suscripción queda 'reembolsada' con congelado pendiente y los servidores se congelan (motivo
     * 'reembolso': si el cliente vuelve a pagar, se liberan como tras un reembolso). False si el pago no estaba completado.
     */
    public function contracargo(Pago $pago): bool
    {
        return $this->darDeBaja($pago, 'contracargo');
    }

    /** Reembolso y contracargo: pago completado -> $estadoPago, y baja de la suscripción (o de los créditos) con congelado. */
    private function darDeBaja(Pago $pago, string $estadoPago): bool
    {
        return DB::transaction(function () use ($pago, $estadoPago): bool {
            $p = Pago::whereKey($pago->getKey())->lockForUpdate()->firstOrFail();
            if ($p->estado !== 'completado') {
                return false;
            }
            $p->update(['estado' => $estadoPago]);

            // Paquete de consultas: se quitan los créditos que queden de ese paquete; el plan no se toca.
            if ($p->concepto === 'creditos') {
                app(CreditosMineAi::class)->quitarExtra($p);
                $pago->refresh();

                return true;
            }

            $s = Suscripcion::whereKey($p->suscripcion_id)->lockForUpdate()->first();
            if ($s) {
                // Queda marcada "pendiente de congelar" hasta que el demonio confirme (abajo o en suscripciones:vencer).
                $s->update(['estado' => 'reembolsada', 'fecha_vencimiento' => now(), 'congelar_pendiente_desde' => now()]);
                $otra = Suscripcion::with('plan')->where('cliente_id', $s->cliente_id)->whereKeyNot($s->getKey())
                    ->vigentes()->latest('fecha_vencimiento')->first();
                $s->cliente?->update(['plan_activo' => $otra?->plan?->nombre ?? 'ninguno']);
                $clienteId = $s->cliente_id;
                // Recién cuando confirma la transacción más externa (los controladores envuelven esta llamada en la suya).
                // Si el congelado falla, el reembolso no se revierte: la marca queda y el scheduler reintenta.
                DB::afterCommit(fn () => $this->congelarPorReembolso(Cliente::withTrashed()->find($clienteId)));
            }
            $pago->refresh();

            return true;
        });
    }

    /**
     * Congela los servidores del cliente que tenga suscripciones reembolsadas pendientes de congelar.
     * Idempotente: sin pendientes no hace nada, y el demonio no toca servidores que ya estaban congelados.
     * Si el cliente conserva otra suscripción vigente no se congela (igual que suscripciones:vencer) y la marca se limpia.
     * Devuelve false si el demonio falló: la marca queda para el próximo intento.
     */
    public function congelarPorReembolso(?Cliente $cliente): bool
    {
        if (! $cliente) {
            return true;
        }
        $pendientes = Suscripcion::where('cliente_id', $cliente->id)->where('estado', 'reembolsada')->whereNotNull('congelar_pendiente_desde');
        if (! (clone $pendientes)->exists()) {
            return true;
        }
        $conserva = Suscripcion::where('cliente_id', $cliente->id)->vigentes()->exists();
        if (! $conserva && filled($cliente->firebase_uid)) {
            $r = $this->node->post('/api/admin/freeze', ['uid' => $cliente->firebase_uid, 'freeze' => true, 'motivo' => 'reembolso']);
            if (! $r['ok'] || ($r['data']['success'] ?? false) !== true) {
                report(new \RuntimeException('No se pudieron congelar los servidores tras un reembolso (queda pendiente): '.json_encode($r['data'])));

                return false;
            }
        }
        $pendientes->update(['congelar_pendiente_desde' => null]);

        return true;
    }

    /**
     * Regla única para el descongelado sin motivo (staff, vencimiento): mientras la cuenta tenga un reembolso
     * (suscripción `reembolsada` o con congelado pendiente) y ninguna suscripción vigente, los servidores congelados
     * por reembolso se quedan congelados. Con otra suscripción vigente se liberan, igual que en reanudarTrasReembolso.
     */
    public function conservarCongeladoPorReembolso(Cliente $cliente): bool
    {
        $conReembolso = Suscripcion::where('cliente_id', $cliente->id)
            ->where(fn ($q) => $q->where('estado', 'reembolsada')->orWhereNotNull('congelar_pendiente_desde'))->exists();

        return $conReembolso && ! Suscripcion::where('cliente_id', $cliente->id)->vigentes()->exists();
    }

    /**
     * Quien vuelve a pagar después de un reembolso recupera los servidores que congeló ESE reembolso. El demonio solo
     * libera los marcados con motivo 'reembolso': los que congeló el staff o el vencimiento siguen como estaban.
     * Si el demonio falla queda `descongelar_pendiente_desde` y suscripciones:vencer reintenta.
     */
    private function reanudarTrasReembolso(Cliente $cliente): void
    {
        $reembolsadas = Suscripcion::where('cliente_id', $cliente->id)->where('estado', 'reembolsada');
        if (! (clone $reembolsadas)->exists() || ! Suscripcion::where('cliente_id', $cliente->id)->vigentes()->exists()) {
            return;
        }
        // Lo pendiente de congelar ya no aplica: el cliente volvió a tener plan. Queda pendiente descongelar.
        (clone $reembolsadas)->update(['congelar_pendiente_desde' => null, 'descongelar_pendiente_desde' => now()]);
        $this->descongelarPorReembolso($cliente);
    }

    /**
     * Descongela (motivo 'reembolso') a un cliente con descongelado pendiente. Idempotente. Devuelve false si el demonio
     * falló (la marca queda para el próximo intento). La marca se borra sin llamar al demonio si ya no corresponde:
     * cuenta en Zona de Hielo (decide el staff), sin plan vigente, o sin cuenta de Firebase.
     */
    public function descongelarPorReembolso(?Cliente $cliente): bool
    {
        if (! $cliente) {
            return true;
        }
        $pendientes = Suscripcion::where('cliente_id', $cliente->id)->whereNotNull('descongelar_pendiente_desde');
        if (! (clone $pendientes)->exists()) {
            return true;
        }
        $motivo = match (true) {
            ! filled($cliente->firebase_uid) || $cliente->trashed() => 'cuenta sin acceso',
            $cliente->estado === 'congelado' => 'cuenta en Zona de Hielo',
            ! Suscripcion::where('cliente_id', $cliente->id)->vigentes()->exists() => 'sin plan vigente',
            default => null,
        };
        if ($motivo === null) {
            $r = $this->node->post('/api/admin/freeze', ['uid' => $cliente->firebase_uid, 'freeze' => false, 'motivo' => 'reembolso']);
            if (! $r['ok'] || ($r['data']['success'] ?? false) !== true) {
                report(new \RuntimeException('No se pudieron reanudar los servidores congelados por reembolso (queda pendiente): '.json_encode($r['data'])));

                return false;
            }
            if ((int) ($r['data']['afectados'] ?? 0) === 0) {
                Log::info('Descongelado por reembolso: el cliente ya no tiene servidores congelados por reembolso; se borra la marca', ['cliente' => $cliente->id]);
            }
        } else {
            Log::info('Descongelado por reembolso que ya no corresponde; se borra la marca', ['cliente' => $cliente->id, 'motivo' => $motivo]);
        }
        $pendientes->update(['descongelar_pendiente_desde' => null]);

        return true;
    }

    /**
     * Idempotente: si el pago ya estaba completado no hace nada y devuelve false. Único camino a "completado" para
     * todas las pasarelas (webhooks de Mercado Pago y Ualá, confirmación del staff). `$confirmadoPor`: id del staff.
     */
    public function completar(Pago $pago, ?string $medio = null, bool $permitirVencido = false, ?int $confirmadoPor = null): bool
    {
        $esCredito = false;
        $activado = DB::transaction(function () use ($pago, $medio, $permitirVencido, $confirmadoPor, &$esCredito): bool {
            $p = Pago::whereKey($pago->getKey())->lockForUpdate()->firstOrFail();
            if ($p->estado === 'completado') {
                return false;
            }
            // Pago anulado por el staff: va antes del control de vencido para que el caso quede siempre registrado.
            // Si la pasarela lo aprobó igual, el cliente pagó algo que no se activa: hay que devolverlo a mano.
            if ($p->estado === 'anulado') {
                $this->registrarAprobadoSobreAnulado($p, $medio);

                return false;
            }
            // Una transferencia vencida (marcada o con el plazo cumplido) solo se acredita por decisión explícita del staff.
            if (! $permitirVencido && ($p->estado === 'vencido' || ($p->vence_at !== null && $p->vence_at->isPast()))) {
                Log::warning('Pago vencido: no se acredita sin confirmación explícita del staff', ['pago' => $p->id]);

                return false;
            }
            // Un pago devuelto es terminal: decide el estado guardado, no el que traiga una notificación reenviada.
            if (in_array($p->estado, self::ESTADOS_TERMINALES, true)) {
                Log::warning('Aviso de pago aprobado sobre un pago ya devuelto: se ignora', ['pago' => $p->id, 'estado' => $p->estado]);

                return false;
            }
            $p->update([
                'estado' => 'completado',
                'fecha_transaccion' => now(),
                'medio_pago' => $medio ?: $p->medio_pago,
                ...($confirmadoPor !== null ? ['confirmado_por_id' => $confirmadoPor, 'confirmado_at' => now()] : []),
            ]);
            // Paquete de consultas de Mine AI: suma créditos extra en la misma transacción; no activa ni renueva el plan.
            if ($p->concepto === 'creditos') {
                app(CreditosMineAi::class)->acreditarExtra($p);
                $esCredito = true;

                return true;
            }
            $this->activarSuscripcion($p->suscripcion);

            return true;
        });

        // Fuera de la transacción: el comprobante sale solo si el pago se completó en esta llamada (una vez por pago).
        if ($activado && $esCredito) {
            $this->enviarComprobanteCreditos($pago->refresh());
            app(AvisoVentaDiscord::class)->avisar($pago);

            return true;
        }
        if ($activado) {
            $s = $pago->suscripcion()->with(['cliente', 'plan'])->first();
            $this->aplicarLimites($s);
            $this->reanudarTrasVencimiento($s?->cliente);
            $this->enviarComprobante($pago->refresh(), $s);
            app(AvisoVentaDiscord::class)->avisar($pago);
        }

        return $activado;
    }

    /**
     * Aviso de pago aprobado sobre un pago que el staff había anulado: no se activa nada.
     * Queda en el log y en audit_events con los datos necesarios para devolver el dinero a mano.
     * Un fallo de auditoría nunca corta el flujo (el log ya quedó escrito).
     */
    private function registrarAprobadoSobreAnulado(Pago $p, ?string $medio): void
    {
        $datos = [
            'pago_id' => $p->id,
            'transaccion_id' => $p->transaccion_id,
            'pasarela' => $p->pasarela_pago,
            'medio' => $medio,
            'monto' => (float) $p->monto,
            'monto_ars' => $p->monto_ars === null ? null : (float) $p->monto_ars,
            'concepto' => $p->concepto,
            'suscripcion_id' => $p->suscripcion_id,
            'accion' => 'devolver_a_mano',
        ];
        Log::warning('Pago aprobado sobre un pago anulado: no se activa nada, hay que devolverlo a mano', $datos);
        try {
            app(AuditLogService::class)->record('billing.payment_approved_on_voided', 'sistema', null, null, $datos);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Correo de factura al activar el plan. Un fallo de correo nunca revierte el pago ya acreditado. */
    private function enviarComprobante(Pago $pago, ?Suscripcion $s): void
    {
        $cliente = $s?->cliente;
        if (! $cliente?->email || ! $s->plan) {
            return;
        }
        $meses = (int) $s->ciclo_meses;
        $this->mandarComprobante($pago, $cliente, fn () => new PaymentReceiptMail(
            ...self::datosFactura($pago, $cliente),
            plan: Idioma::t('Plan :nombre', [':nombre' => ucfirst($s->plan->nombre)]),
            periodo: Idioma::t($meses === 1 ? ':n mes' : ':n meses', [':n' => $meses]),
            incluye: array_values(array_filter([
                $s->plan->memoria_mb ? Idioma::t(':n GB de RAM', [':n' => $s->plan->memoria_mb / 1024]) : null,
                $s->plan->cpu_cores ? Idioma::t(':n vCPU', [':n' => $s->plan->cpu_cores]) : null,
                $s->plan->almacenamiento_gb ? Idioma::t(':n GB de disco', [':n' => $s->plan->almacenamiento_gb]) : null,
            ])),
        ));
    }

    /** Correo de factura por créditos extra de Mine AI: misma plantilla que el plan, con el texto de la compra. */
    private function enviarComprobanteCreditos(Pago $pago): void
    {
        $cliente = Suscripcion::withTrashed()->with('cliente')->find($pago->suscripcion_id)?->cliente;
        if (! $cliente?->email) {
            return;
        }
        $vence = CreditoExtra::where('pago_id', $pago->id)->first()?->vence_at;
        $this->mandarComprobante($pago, $cliente, function () use ($pago, $cliente, $vence) {
            $n = CorreoFormato::numero((int) $pago->creditos);

            return new PaymentReceiptMail(
                ...self::datosFactura($pago, $cliente),
                plan: Idioma::t('Créditos extra de Mine AI · :n consultas', [':n' => $n]),
                incluye: array_values(array_filter([
                    Idioma::t(':n consultas extra de Mine AI', [':n' => $n]),
                    $vence ? Idioma::t('Vencen el :fecha (fin del período de tu plan)', [':fecha' => CorreoFormato::fecha($vence)]) : null,
                ])),
                creditos: true,
                cantidad: Idioma::t(':n consultas', [':n' => $n]),
                nota: Idioma::t('Los créditos extra se usan cuando se agota el cupo mensual del plan. Vencen al terminar el período, aunque cancelés.'),
            );
        });
    }

    /**
     * Datos comunes de la factura (número, fecha, medio y montos). Se arma dentro del idioma del cliente.
     * Total en ARS: el monto en pesos guardado en el pago; el tipo de cambio solo si el pago lo guardó (nunca se estima).
     */
    private static function datosFactura(Pago $pago, Cliente $cliente): array
    {
        $ars = $pago->monto_ars === null ? null : (float) $pago->monto_ars;
        $tasa = $pago->tasa_ars === null ? null : (float) $pago->tasa_ars;
        $conTasa = $ars !== null && $tasa !== null && $tasa > 0;

        return [
            'nombre' => (string) ($cliente->username ?: 'cliente'),
            'factura' => '#PS-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT),
            'fecha' => CorreoFormato::fecha($pago->fecha_transaccion),
            'metodo' => Idioma::t(ucfirst((string) ($pago->medio_pago ?: $pago->pasarela_pago))),
            'precio' => '$'.number_format((float) $pago->monto, 2, '.', '').' USD',
            'precioArs' => $ars === null ? null : 'ARS '.CorreoFormato::numero($ars, 2),
            'tasaArs' => $conTasa ? CorreoFormato::numero($tasa, round($tasa, 2) == $tasa ? 2 : 4) : null,
            'fechaTasa' => $conTasa ? CorreoFormato::fechaCorta($pago->created_at ?? now()) : null,
        ];
    }

    /** Envía en el idioma que eligió la cuenta (el webhook no lo trae). Si falla, se registra y no se reintenta. */
    private function mandarComprobante(Pago $pago, Cliente $cliente, \Closure $correo): void
    {
        $idioma = Idioma::de($cliente);
        try {
            Idioma::con($idioma, fn () => Mail::to($cliente->email)->locale($idioma)->send($correo()));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar el comprobante de pago', ['pago' => $pago->id, 'error' => $e->getMessage()]);
        }
    }

    /** Activa (o renueva) la suscripción por su ciclo y da de baja pruebas que quedaran abiertas. */
    public function activarSuscripcion(Suscripcion $s): void
    {
        $meses = max(1, (int) $s->ciclo_meses);
        // Renovación: si todavía estaba vigente, el ciclo nuevo se suma al vencimiento actual.
        $base = $s->estado === 'activa' && $s->fecha_vencimiento?->isFuture() ? $s->fecha_vencimiento->copy() : now();

        $s->update([
            'estado' => 'activa',
            'fecha_inicio' => $s->fecha_inicio ?? now(),
            'fecha_vencimiento' => $base->addMonths($meses),
            'trial_ends_at' => null,
        ]);

        // Una sola suscripción activa por cliente: la recién pagada reemplaza a las demás (prueba gratis o plan pago anterior),
        // así plan_activo y los límites siempre corresponden a la última activada, sin importar el orden de los avisos.
        Suscripcion::where('cliente_id', $s->cliente_id)->whereKeyNot($s->getKey())
            ->where('estado', 'activa')
            ->update(['estado' => 'reemplazada']);

        $s->cliente?->update(['plan_activo' => $s->plan?->nombre ?? 'ninguno']);
    }

    /**
     * Quien renueva después de que suscripciones:vencer congelara sus servidores los recupera al activarse el plan nuevo.
     * Solo si tiene suscripciones `vencida` (o `$forzar`, cuando la que acaba de revivirse era la vencida) y su cuenta no está
     * en Zona de Hielo (eso lo decide el staff). Si el demonio no responde se avisa por log y quedan marcadas para reintentar.
     */
    public function reanudarTrasVencimiento(?\App\Models\Cliente $cliente, bool $forzar = false): void
    {
        if (! $cliente?->firebase_uid || $cliente->estado === 'congelado') {
            return;
        }
        $this->reanudarTrasReembolso($cliente);
        $vencidas = Suscripcion::where('cliente_id', $cliente->id)->where('estado', 'vencida');
        if (! $forzar && ! (clone $vencidas)->exists()) {
            return;
        }
        $r = $this->node->post('/api/admin/freeze', ['uid' => $cliente->firebase_uid, 'freeze' => false,
            'conservarReembolso' => $this->conservarCongeladoPorReembolso($cliente)]);
        if (! $r['ok'] || ($r['data']['success'] ?? false) !== true) {
            report(new \RuntimeException('No se pudieron reanudar los servidores tras renovar: '.json_encode($r['data'])));

            return;
        }
        $vencidas->update(['estado' => 'reemplazada']);
    }

    /** Los contenedores existentes del cliente pasan a los límites del plan pagado. */
    public function aplicarLimites(?Suscripcion $s): void
    {
        if (! $s?->cliente?->firebase_uid || ! $s->plan) {
            return;
        }
        $r = $this->node->post('/api/admin/apply-limits', ['uid' => $s->cliente->firebase_uid, 'plan' => [
            'nombre' => $s->plan->nombre,
            'memoria_mb' => (int) $s->plan->memoria_mb,
            'cpu_cores' => (int) $s->plan->cpu_cores,
            'almacenamiento_gb' => (int) $s->plan->almacenamiento_gb,
            'max_jugadores' => $s->plan->max_jugadores === null ? null : (int) $s->plan->max_jugadores,
        ]]);
        if (! $r['ok']) {
            report(new \RuntimeException('No se pudieron aplicar límites tras el pago: '.json_encode($r['data'])));
        }
    }
}
