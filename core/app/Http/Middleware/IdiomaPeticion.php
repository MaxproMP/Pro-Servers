<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Idioma;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idioma de la petición (cabecera X-Lang o ?lang=): fija el idioma de la respuesta y, con sesión iniciada,
 * lo recuerda en la cuenta para que los correos y comprobantes lleguen en ese idioma aunque el pago llegue por webhook.
 */
final class IdiomaPeticion
{
    public function handle(Request $request, Closure $next): Response
    {
        $pedido = Idioma::valido((string) ($request->header('X-Lang') ?: $request->query('lang')));
        app()->setLocale($pedido ?? 'es');

        $respuesta = $next($request);

        $cliente = $pedido ? Auth::user() : null;
        if ($cliente && $cliente->getAttribute('idioma') !== $pedido) {
            try {
                $cliente->forceFill(['idioma' => $pedido])->saveQuietly();
            } catch (\Throwable) {
                // Aún sin la columna (migración pendiente) o sin base: el idioma de esta respuesta ya se aplicó.
            }
        }

        return $respuesta;
    }
}
