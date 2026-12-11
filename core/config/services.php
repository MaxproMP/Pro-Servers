<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'public_url' => env('PUBLIC_URL', env('APP_URL', 'http://localhost')),

    'ceo_email' => env('CEO_EMAIL', 'rodasmaximo51@gmail.com'),

    // Pedidos de presupuesto (Ghost Warrior, Enterprise, Netherite): además del ticket, aviso por correo a esta dirección.
    // Vacía = solo el ticket (se registra un aviso en el log).
    'presupuestos' => ['correo' => env('PRESUPUESTOS_CORREO')],

    // Aviso de cada venta confirmada (plan o créditos) al canal de ventas de Discord. La URL del webhook es secreta:
    // solo en el .env, nunca en logs ni en el repo. Vacía = sin aviso.
    'discord' => ['ventas_webhook' => env('DISCORD_VENTAS_WEBHOOK_URL')],


    // Mercado Pago: MP_MODO decide el cobro (lo define el dueño). prueba exige un token de una cuenta de prueba y productivas
    // uno de una cuenta real: se verifica con GET /users/me (el prefijo TEST-/APP_USR- no lo distingue).
    'mercadopago' => [
        'modo' => env('MP_MODO', 'prueba'),
        'access_token' => env('MP_ACCESS_TOKEN'),
        'public_key' => env('MP_PUBLIC_KEY'),
        'webhook_secret' => env('MP_WEBHOOK_SECRET'),
        'tasa_ars' => env('MP_TASA_ARS'), // pesos por dólar que se cobran en Mercado Pago
        // Medio "Transferencia con Mercado Pago": la misma preferencia de Checkout Pro (saldo o transferencia a la
        // cuenta de MP del comprador). Apagado: "Próximamente". Encendido sin credenciales de MP: no se muestra.
        'transferencia_habilitada' => filter_var(env('MP_TRANSFERENCIA_HABILITADA', false), FILTER_VALIDATE_BOOL),
    ],

    // Transferencia bancaria: apagada por defecto ("Próximamente"). Encendida y sin alias, CBU o titular, no se muestra.
    // El staff confirma la acreditación desde el Panel Admin.
    'transferencia' => [
        'habilitada' => filter_var(env('TRANSFERENCIA_HABILITADA', false), FILTER_VALIDATE_BOOL),
        'alias' => env('TRANSFERENCIA_ALIAS'),
        'cbu' => env('TRANSFERENCIA_CBU'),
        'titular' => env('TRANSFERENCIA_TITULAR'),
        'vence_horas' => max(1, (int) env('TRANSFERENCIA_VENCE_HORAS', 72)),
    ],

    // Ualá Bis (API Cobros Online v2, https://developers.ualabis.com.ar/v2). Apagado por defecto; credenciales de
    // "Ualá Bis → Cobros online → API". UALA_MODO=prueba usa el ambiente stage, productivas el de producción.
    'uala' => [
        'habilitado' => filter_var(env('UALA_HABILITADO', false), FILTER_VALIDATE_BOOL),
        'modo' => env('UALA_MODO', 'prueba'),
        'username' => env('UALA_USERNAME'),
        'client_id' => env('UALA_CLIENT_ID'),
        'client_secret_id' => env('UALA_CLIENT_SECRET_ID'),
    ],

    // Interruptor general de cobros online: apagado por defecto, lo enciende el dueño.
    'pagos_activos' => (bool) env('PAGOS_ACTIVOS', false),

    // Vencimientos (suscripciones:vencer): días que los servidores siguen encendidos después de vencer el plan, para dar tiempo a renovar.
    'suscripciones' => [
        'gracia_dias' => (int) env('SUSCRIPCION_GRACIA_DIAS', 2),
    ],

    // Zona de Hielo (zonahielo:procesar): días que se guardan los archivos de un servidor suspendido antes de eliminarlos.
    'zona_hielo' => [
        'dias_retencion' => (int) env('ZONA_HIELO_DIAS_RETENCION', 10),
    ],

    // Prueba gratis: una sola por cuenta, sin cobro. Qué planes la ofrecen lo dice config/planes.php (funciones.prueba).
    'trial' => [
        'dias' => 15,
    ],

    // Mine AI: servicio interno en Python (carpeta mineai/, sin puertos públicos). Laravel descuenta el crédito antes de
    // llamarlo y lo devuelve si falla. MINEAI_INTERNAL_TOKEN es el mismo secreto que tiene el servicio (X-Internal-Token).
    'mineai' => [
        'url' => env('MINEAI_URL', 'http://mineai:8000'),
        'token' => env('MINEAI_INTERNAL_TOKEN'),
        'timeout' => max(5, (int) env('MINEAI_TIMEOUT', 60)),
        'max_tokens_entrada' => 100000,
    ],

    // Demonio Node (servidores de Minecraft). NODE_URL: dónde escucha (en la VPS, http://<IP de Tailscale>:3000). Sin
    // configurar, el nombre del servicio en la red interna, como antes.
    'daemon' => [
        'secret' => env('NODE_SECRET_KEY'),
        'url' => rtrim((string) env('NODE_URL', 'http://minecraft-panel-backend:3000'), '/'),
    ],


    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI'),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'),
    ],

];
