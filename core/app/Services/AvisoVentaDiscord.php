<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Cliente;
use App\Models\CreditoExtra;
use App\Models\Pago;
use App\Models\Suscripcion;
use App\Support\CorreoFormato;
use App\Support\Idioma;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Avisos al canal de ventas de Discord por webhook (services.discord.ventas_webhook = DISCORD_VENTAS_WEBHOOK_URL):
 * cada venta confirmada, cada pedido de presupuesto, cada cliente pago que no pudo crear su servidor por falta de lugar
 * y cada contracargo, reclamo o alerta de fraude de Mercado Pago. Sin URL no hace nada. Un fallo nunca afecta al pago ni al pedido:
 * solo se registra, sin la URL (es secreta) y sin reintentos.
 */
final class AvisoVentaDiscord
{
    public function avisar(Pago $pago): void
    {
        $this->enviar(self::mensaje($pago), 'No se pudo enviar el aviso de venta a Discord', ['pago' => $pago->id]);
    }

    /** Pedido de presupuesto (Ghost Warrior, Enterprise, Netherite): mismo canal, con plan, cuenta, ticket y mensaje. */
    public function presupuesto(Cliente $cliente, string $plan, string $mensaje, ?int $ticketId = null): void
    {
        $texto = implode("\n", [
            '📝 **Pedido de presupuesto** · '.$plan,
            '**Cuenta:** PS-'.str_pad((string) $cliente->id, 6, '0', STR_PAD_LEFT).' · @'.($cliente->username ?: '—'),
            '**Ticket:** '.($ticketId ? '#'.$ticketId : '—').' · se responde desde el ticket o por correo',
            '**Mensaje:**',
            // Citado línea por línea y recortado (Discord acepta hasta 2000 caracteres por mensaje).
            '> '.str_replace("\n", "\n> ", mb_substr(trim($mensaje), 0, 1500)),
        ]);
        $this->enviar($texto, 'No se pudo enviar el aviso de presupuesto a Discord', ['cliente' => $cliente->id]);
    }

    /**
     * Un cliente con suscripción paga no pudo crear (o clonar) su servidor: Node respondió sin_capacidad. Va al mismo canal,
     * con plan, cuenta y suscripción (sin email). Devuelve false si no hay webhook configurado (nadie se entera).
     */
    public function sinCapacidad(Cliente $cliente, string $plan, int $suscripcionId, string $accion): bool
    {
        if (trim((string) config('services.discord.ventas_webhook')) === '') {
            return false;
        }
        $texto = implode("\n", [
            '⚠️ **Sin lugar para desplegar** · '.$plan,
            '**Cuenta:** PS-'.str_pad((string) $cliente->id, 6, '0', STR_PAD_LEFT).' · @'.($cliente->username ?: '—'),
            '**Suscripción:** #'.$suscripcionId.' (paga) · intentó '.$accion.' un servidor y el nodo respondió sin capacidad',
            'Hay que liberar lugar o sumar un nodo y avisarle al cliente.',
        ]);
        $this->enviar($texto, 'No se pudo enviar el aviso de falta de capacidad a Discord', ['cliente' => $cliente->id]);

        return true;
    }

    /** Contracargos, reclamos, alertas de fraude y avisos firmados rechazados de Mercado Pago (AvisosRiesgoMercadoPago). */
    public function riesgo(string $texto, array $contexto = []): void
    {
        $this->enviar(mb_substr($texto, 0, 1900), 'No se pudo enviar el aviso de riesgo de pago a Discord', $contexto);
    }

    private function enviar(string $contenido, string $errorLog, array $contexto): void
    {
        $url = trim((string) config('services.discord.ventas_webhook'));
        if ($url === '') {
            return;
        }
        try {
            $r = Http::timeout(8)->acceptJson()->post($url, [
                'username' => 'ProServers · Ventas',
                'content' => $contenido,
                'allowed_mentions' => ['parse' => []], // nunca menciona a nadie aunque el texto traiga @
            ]);
            if (! $r->successful()) {
                Log::warning($errorLog, $contexto + ['status' => $r->status()]);
            }
        } catch (\Throwable $e) {
            // El mensaje de la excepción puede traer la URL: se la tapa antes de registrarlo.
            $error = preg_replace('#https?://\S*/api/webhooks/\S+#i', '[webhook]', str_replace($url, '[webhook]', $e->getMessage()));
            Log::warning($errorLog, $contexto + ['error' => $error]);
        }
    }

    /** Texto del aviso, en español y hora de Argentina: compra, cuenta, montos y vencimiento. */
    public static function mensaje(Pago $pago): string
    {
        return Idioma::con('es', function () use ($pago): string {
            $s = Suscripcion::withTrashed()->with(['cliente', 'plan'])->find($pago->suscripcion_id);
            $c = $s?->cliente;
            $creditos = $pago->concepto === 'creditos';
            if ($creditos) {
                $compra = 'Créditos extra de Mine AI · '.CorreoFormato::numero((int) $pago->creditos).' consultas';
                $vence = CreditoExtra::where('pago_id', $pago->id)->first()?->vence_at;
            } else {
                $meses = (int) $s?->ciclo_meses;
                $compra = 'Plan '.ucfirst((string) $s?->plan?->nombre).' · '.$meses.($meses === 1 ? ' mes' : ' meses');
                $vence = $s?->trial_ends_at ?? $s?->fecha_vencimiento;
            }
            $ars = $pago->monto_ars === null ? '—' : 'ARS '.CorreoFormato::numero((float) $pago->monto_ars, 2);

            return implode("\n", [
                '🛒 **Nueva venta** · '.($creditos ? 'Créditos' : 'Plan'),
                '**Compra:** '.$compra,
                '**Cuenta:** PS-'.str_pad((string) $c?->id, 6, '0', STR_PAD_LEFT).' · @'.($c?->username ?: '—'),
                '**Monto:** US$ '.number_format((float) $pago->monto, 2, '.', '').' · '.$ars,
                '**Vence:** '.($vence ? CorreoFormato::fecha($vence) : '—'),
                '**Factura:** #PS-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT).' · '.ucfirst((string) ($pago->medio_pago ?: $pago->pasarela_pago)),
            ]);
        });
    }
}
