<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CreditoExtra;
use App\Models\Pago;
use App\Models\Suscripcion;
use App\Support\CorreoFormato;
use App\Support\Idioma;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Aviso de venta al canal de ventas de Discord por webhook (services.discord.ventas_webhook = DISCORD_VENTAS_WEBHOOK_URL).
 * Sin URL no hace nada. Un fallo nunca afecta al pago: solo se registra, sin la URL (es secreta) y sin reintentos.
 */
final class AvisoVentaDiscord
{
    public function avisar(Pago $pago): void
    {
        $url = trim((string) config('services.discord.ventas_webhook'));
        if ($url === '') {
            return;
        }
        try {
            $r = Http::timeout(8)->acceptJson()->post($url, [
                'username' => 'ProServers · Ventas',
                'content' => self::mensaje($pago),
                'allowed_mentions' => ['parse' => []], // nunca menciona a nadie aunque el texto traiga @
            ]);
            if (! $r->successful()) {
                Log::warning('No se pudo enviar el aviso de venta a Discord', ['pago' => $pago->id, 'status' => $r->status()]);
            }
        } catch (\Throwable $e) {
            // El mensaje de la excepción puede traer la URL: se la tapa antes de registrarlo.
            $error = preg_replace('#https?://\S*/api/webhooks/\S+#i', '[webhook]', str_replace($url, '[webhook]', $e->getMessage()));
            Log::warning('No se pudo enviar el aviso de venta a Discord', ['pago' => $pago->id, 'error' => $error]);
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
