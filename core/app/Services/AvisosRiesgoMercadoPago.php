<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Suscripcion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Contracargos, reclamos y alertas de fraude de Mercado Pago (avisos firmados; la firma la verifica el controlador).
 * Del aviso solo se usa el id: el recurso se consulta a la API de MP, y el pago tiene que existir en MP y ser nuestro
 * (external_reference = pagos.transaccion_id). Cada aviso queda en la auditoría; Discord avisa una vez por cambio de estado
 * (caché de 200 días: si se vacía, a lo sumo se repite un aviso). Ningún aviso de estos activa nada.
 *
 * Cada método devuelve [http, status, resultado, extra] para que el controlador responda y audite.
 */
final class AvisosRiesgoMercadoPago
{
    public const TIPOS = ['topic_chargebacks_wh', 'topic_claims_integration_wh', 'stop_delivery_op_wh'];

    private const DIAS_MEMORIA = 200;

    public function __construct(private ActivadorPagos $activador, private AvisoVentaDiscord $discord) {}

    /**
     * Contracargo. Abierto o perdido: el pago completado pasa a 'contracargo' y se da de baja la suscripción con congelado
     * (igual que un reembolso). Ganado (coverage_applied=true): solo aviso; el staff decide si devuelve el servicio.
     */
    public function contracargo(MercadoPagoService $mp, string $id): array
    {
        $cb = $mp->obtenerContracargo($id);
        if ($cb === null) {
            return [200, 'sin cambios', 'contracargo_inexistente', []];
        }
        $pago = $this->pagoNuestro($mp, $cb['pagos']);
        if ($pago === null) {
            return [200, 'sin cambios', 'ajeno', ['pagos_mp' => $cb['pagos']]];
        }
        $resolucion = match ($cb['coverage_applied']) { true => 'ganado', false => 'perdido', default => 'abierto' };
        $extra = ['pago' => $pago->id, 'contracargo' => $cb['id'], 'resolucion' => $resolucion, 'monto' => $cb['monto'], 'vence_documentacion' => $cb['vence_documentacion']];

        if ($resolucion === 'ganado') {
            $this->avisarUnaVez("cb.{$cb['id']}.ganado", implode("\n", [
                '✅ **Contracargo resuelto a favor** · '.$this->cuenta($pago),
                '**Pago:** #PS-'.self::pad($pago->id).' · contracargo '.$cb['id'],
                'El pago sigue en "'.$pago->estado.'". Si corresponde devolver el servicio, lo hace el staff.',
            ]), $pago);

            return [200, 'ok', 'contracargo_ganado', $extra];
        }

        $estadoAntes = $pago->estado;
        $dadoDeBaja = $this->activador->contracargo($pago);
        if ($dadoDeBaja) {
            $this->avisarUnaVez("cb.{$cb['id']}.abierto", implode("\n", [
                '🚨 **Contracargo** · '.$this->cuenta($pago),
                '**Pago:** #PS-'.self::pad($pago->id).' · US$ '.number_format((float) $pago->monto, 2, '.', '').' · contracargo '.$cb['id'],
                '**Monto en disputa:** '.($cb['monto'] !== null ? number_format($cb['monto'], 2, ',', '.').' '.($cb['moneda'] ?? '') : '—'),
                '**Documentación:** '.($cb['documentacion_requerida'] ? 'requerida hasta '.($cb['vence_documentacion'] ?? '—') : 'no requerida'),
                'Suscripción dada de baja y servidores congelados (como un reembolso). Responder desde el panel de Mercado Pago.',
            ]), $pago);
        } elseif ($estadoAntes !== 'contracargo') {
            // Pago que no estaba completado (reembolsado, anulado, pendiente): no se toca; lo revisa el staff.
            $this->avisarUnaVez("cb.{$cb['id']}.revisar", implode("\n", [
                '⚠️ **Contracargo sobre un pago en "'.$estadoAntes.'"** · '.$this->cuenta($pago),
                '**Pago:** #PS-'.self::pad($pago->id).' · contracargo '.$cb['id'],
                'No se cambió nada: revisarlo a mano (puede ser un pago ya devuelto).',
            ]), $pago);

            return [200, 'ok', 'contracargo_pago_'.$estadoAntes, $extra];
        }
        if ($resolucion === 'perdido') {
            $this->avisarUnaVez("cb.{$cb['id']}.perdido", implode("\n", [
                '❌ **Contracargo perdido** · '.$this->cuenta($pago),
                '**Pago:** #PS-'.self::pad($pago->id).' · contracargo '.$cb['id'].'. La suscripción queda dada de baja.',
            ]), $pago);
        }

        return [200, 'ok', $dadoDeBaja ? 'contracargo_aplicado' : 'repetido', $extra];
    }

    /** Reclamo: solo aviso y auditoría; si termina en devolución, llega como reembolso del pago. */
    public function reclamo(MercadoPagoService $mp, string $id): array
    {
        $r = $mp->obtenerReclamo($id);
        if ($r === null) {
            return [200, 'sin cambios', 'reclamo_inexistente', []];
        }
        $pago = $r['pago'] !== null ? $this->pagoNuestro($mp, [$r['pago']]) : null;
        if ($pago === null) {
            return [200, 'sin cambios', 'ajeno', ['recurso' => $r['recurso'], 'pago_mp' => $r['pago']]];
        }
        $extra = ['pago' => $pago->id, 'reclamo' => $r['id'], 'tipo' => $r['tipo'], 'etapa' => $r['etapa'], 'estado' => $r['estado'], 'motivo' => $r['motivo']];
        $nuevo = $this->avisarUnaVez("claim.{$r['id']}.{$r['etapa']}.{$r['estado']}", implode("\n", [
            '📣 **Reclamo** ('.($r['estado'] ?? '—').', etapa '.($r['etapa'] ?? '—').') · '.$this->cuenta($pago),
            '**Pago:** #PS-'.self::pad($pago->id).' · reclamo '.$r['id'].' · motivo '.($r['motivo'] ?? '—'),
            'No se cambió nada en la cuenta. Responder desde el panel de Mercado Pago.',
        ]), $pago);

        return [200, 'ok', $nuevo ? 'reclamo_avisado' : 'repetido', $extra];
    }

    /**
     * Alerta de fraude: Mercado Pago pide no entregar. Si el pago es nuestro y completado, se congelan los servidores
     * de la cuenta como un congelado del staff (cuenta en Zona de Hielo; solo el staff la libera). Siempre 200:
     * MP no reintenta estas alertas, así que si la consulta falla queda auditada y avisada para revisar a mano.
     */
    public function fraude(?MercadoPagoService $mp, array $cuerpo, string $dataId): array
    {
        $candidatos = array_values(array_unique(array_filter(
            [(string) data_get($cuerpo, 'data.payment_id', ''), (string) data_get($cuerpo, 'data.id', ''), $dataId],
            fn (string $x) => $x !== '' && ctype_digit($x),
        )));
        if ($mp === null) {
            $this->avisarUnaVez("fraude.{$dataId}.revisar", "🚨 **Alerta de fraude sin procesar** · aviso {$dataId}\nNo se pudo consultar a Mercado Pago (configuración). Revisarlo a mano ya: MP no la reenvía.", null);

            return [200, 'recibido', 'pendiente_revision', ['candidatos' => $candidatos]];
        }
        try {
            $pago = $this->pagoNuestro($mp, $candidatos);
        } catch (\Throwable $e) {
            Log::warning('MP: no se pudo consultar el pago de una alerta de fraude', ['aviso' => $dataId, 'error' => $e->getMessage()]);
            $this->avisarUnaVez("fraude.{$dataId}.revisar", "🚨 **Alerta de fraude sin procesar** · aviso {$dataId}\nNo se pudo consultar el pago a Mercado Pago. Revisarlo a mano ya: MP no la reenvía.", null);

            return [200, 'recibido', 'pendiente_revision', ['candidatos' => $candidatos]];
        }
        if ($pago === null) {
            return [200, 'sin cambios', 'ajeno', ['candidatos' => $candidatos]];
        }
        $extra = ['pago' => $pago->id, 'estado_pago' => $pago->estado];
        if ($pago->estado !== 'completado') {
            $this->avisarUnaVez("fraude.{$pago->id}.sin_servicio", '⚠️ **Alerta de fraude** · '.$this->cuenta($pago)."\n**Pago:** #PS-".self::pad($pago->id).' en "'.$pago->estado.'": no había servicio que congelar.', $pago);

            return [200, 'ok', 'fraude_sin_servicio', $extra];
        }
        $congelado = $this->congelarCuenta($pago);
        $extra['congelado'] = $congelado;
        $this->avisarUnaVez("fraude.{$pago->id}", implode("\n", [
            '🚨 **Alerta de fraude** · '.$this->cuenta($pago),
            '**Pago:** #PS-'.self::pad($pago->id).' · US$ '.number_format((float) $pago->monto, 2, '.', ''),
            $congelado === true ? 'Cuenta en Zona de Hielo y servidores congelados. Revisar y, si corresponde, devolver el pago desde Contabilidad.'
                : 'No se pudieron congelar los servidores ('.$congelado.'): congelar la cuenta a mano desde el Panel Admin.',
        ]), $pago);

        return [200, 'ok', $congelado === true ? 'fraude_congelado' : 'fraude_sin_congelar', $extra];
    }

    /** Aviso de riesgo con firma inválida: una vez por hora y tipo, para que una clave mal cargada no pase inadvertida. */
    public function firmaInvalida(string $tipo): void
    {
        if (Cache::add('mp.riesgo.firma_invalida.'.$tipo, 1, now()->addHour())) {
            $this->discord->riesgo("⚠️ **Aviso de Mercado Pago rechazado por firma inválida** · {$tipo}\nRevisar MP_WEBHOOK_SECRET: si la clave no coincide con la del panel, estos avisos se pierden.", ['tipo' => $tipo]);
        }
    }

    /** El primer id que MP reconoce como pago y que es nuestro (external_reference conocido). Errores de la API se propagan. */
    private function pagoNuestro(MercadoPagoService $mp, array $ids): ?Pago
    {
        foreach ($ids as $id) {
            $p = $mp->obtenerPago((string) $id);
            if ($p === null || ! filled($p['external_reference'])) {
                continue;
            }
            $pago = Pago::where('transaccion_id', (string) $p['external_reference'])->where('pasarela_pago', 'mercadopago')->first();
            if ($pago) {
                return $pago;
            }
        }

        return null;
    }

    /** Congela la cuenta como el staff (ClientController::freeze). true, o el motivo del fallo. El CEO nunca se congela. */
    private function congelarCuenta(Pago $pago): true|string
    {
        $c = Suscripcion::withTrashed()->find($pago->suscripcion_id)?->cliente;
        if (! $c instanceof Cliente) {
            return 'sin cuenta';
        }
        if ($c->role === 'ceo') {
            return 'cuenta CEO';
        }
        if (filled($c->firebase_uid)) {
            $r = app(NodeClient::class)->post('/api/admin/freeze', ['uid' => $c->firebase_uid, 'freeze' => true]);
            if (! $r['ok'] || ($r['data']['success'] ?? false) !== true) {
                report(new \RuntimeException('No se pudieron congelar los servidores por una alerta de fraude: '.json_encode($r['data'])));
                $c->update(['estado' => 'congelado']); // el arranque queda bloqueado aunque el demonio haya fallado

                return 'el nodo no respondió';
            }
        }
        $c->update(['estado' => 'congelado']);

        return true;
    }

    /** Envía a Discord solo la primera vez para esa clave. Devuelve si fue nuevo. */
    private function avisarUnaVez(string $clave, string $texto, ?Pago $pago): bool
    {
        if (! Cache::add('mp.riesgo.'.$clave, 1, now()->addDays(self::DIAS_MEMORIA))) {
            return false;
        }
        $this->discord->riesgo($texto, ['pago' => $pago?->id]);

        return true;
    }

    private function cuenta(Pago $pago): string
    {
        $c = Suscripcion::withTrashed()->with('cliente')->find($pago->suscripcion_id)?->cliente;

        return 'PS-'.self::pad($c?->id).' · @'.($c?->username ?: '—');
    }

    private static function pad(int|string|null $n): string
    {
        return str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }
}
