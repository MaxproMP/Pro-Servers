<?php

return [
    /* Relying Party: el ID es el dominio registrable, así sirve para www. y para el dominio sin www. */
    'rp_id' => env('PASSKEYS_RP_ID', 'professional-servers.com.ar'),
    'rp_name' => env('PASSKEYS_RP_NAME', 'Professional Servers'),

    /* Orígenes desde los que se aceptan ceremonias de llaves de acceso (esquema + host). */
    'origenes' => array_filter(array_map('trim', explode(',', (string) env(
        'PASSKEYS_ORIGENES',
        'https://www.professional-servers.com.ar,https://professional-servers.com.ar'
    )))),

    'max_por_cuenta' => 10,
    'segundos_desafio' => 300,
];
