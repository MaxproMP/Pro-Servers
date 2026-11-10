<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Support\Idioma;
use App\Http\Controllers\Controller;
use App\Mail\VerifyEmailMail;
use App\Support\CorreoFormato;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Kreait\Laravel\Firebase\Facades\Firebase;

/**
 * Envía el correo de verificación desde nuestro propio SMTP con la plantilla de Professional Servers.
 * El enlace lo genera Firebase (Admin SDK); así no dependemos del remitente genérico de firebaseapp.com.
 */
final class EmailVerificationController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        $cliente = Auth::user();
        if (! $cliente) {
            return response()->json(['message' => 'No autorizado'], 401);
        }

        if ($request->attributes->get('email_verified') === true) {
            return response()->json(['success' => true, 'ya_verificado' => true]);
        }

        try {
            $enlace = Firebase::auth()->getEmailVerificationLink($cliente->email, [
                'continueUrl' => rtrim((string) config('services.public_url'), '/').'/index.html',
            ], 'es');

            Mail::to($cliente->email)->locale(Idioma::de($cliente))->send(new VerifyEmailMail(
                $cliente->nombre ?: ($cliente->username ?: 'Usuario'),
                $enlace,
                CorreoFormato::fecha(),
                CorreoFormato::ip($request->ip()),
                CorreoFormato::dispositivo($request->userAgent()),
            ));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['success' => false, 'message' => 'No pudimos enviar el correo de verificación. Probá de nuevo en unos minutos.'], 502);
        }

        return response()->json(['success' => true]);
    }
}
