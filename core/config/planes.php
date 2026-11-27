<?php

/*
 * Catálogo comercial de ProServers: única fuente de precios y estado de los planes.
 * La landing (/api/plans), el checkout, la cotización en pesos y el cobro leen de acá; el HTML no tiene precios.
 *
 * estado:
 *   publicado    se muestra y se puede comprar.
 *   solo_cotizar se muestra sin precio, con "Solicitar presupuesto" (mismo flujo que Enterprise); no se puede pagar.
 *   oculto       no se muestra ni se vende (las suscripciones existentes siguen funcionando).
 *
 * Precios en USD. precio_anual es el total de 12 meses, ya con descuento. Trimestral y semestral usan
 * CheckoutController::DESCUENTOS sobre precio_mensual.
 *
 * BORRADOR (2026-11-23): valores pendientes de confirmación del dueño; no publicar hasta confirmarlos.
 * Después de cambiar este archivo en el servidor: `php artisan config:cache` (si la config está cacheada)
 * y `php artisan planes:sincronizar` para copiar RAM, CPU, disco, jugadores y precio a la tabla planes
 * (de ahí salen los límites de los contenedores y el MRR del Panel Admin).
 */

return [
    'redstone' => [
        'titulo' => 'Redstone', 'memoria_mb' => 8192, 'cpu_cores' => 2, 'almacenamiento_gb' => 20, 'max_jugadores' => 4,
        'precio_mensual' => 10.00, 'precio_anual' => 96.00, 'estado' => 'publicado',
    ],
    'hierro' => [
        'titulo' => 'Hierro', 'memoria_mb' => 12288, 'cpu_cores' => 2, 'almacenamiento_gb' => 40, 'max_jugadores' => 10,
        'precio_mensual' => 15.00, 'precio_anual' => 144.00, 'estado' => 'publicado',
    ],
    'cobre' => [
        'titulo' => 'Cobre', 'memoria_mb' => 16384, 'cpu_cores' => 3, 'almacenamiento_gb' => 60, 'max_jugadores' => 20,
        'precio_mensual' => 20.00, 'precio_anual' => 192.00, 'estado' => 'publicado',
    ],
    'oro' => [
        'titulo' => 'Oro', 'memoria_mb' => 32768, 'cpu_cores' => 4, 'almacenamiento_gb' => 80, 'max_jugadores' => 50,
        'precio_mensual' => 40.00, 'precio_anual' => 384.00, 'estado' => 'publicado',
    ],
    'diamante' => [
        'titulo' => 'Diamante', 'memoria_mb' => 65536, 'cpu_cores' => 6, 'almacenamiento_gb' => 120, 'max_jugadores' => 100,
        'precio_mensual' => 80.00, 'precio_anual' => 768.00, 'estado' => 'publicado',
    ],
    'netherite' => [
        'titulo' => 'Netherite', 'memoria_mb' => 131072, 'cpu_cores' => 8, 'almacenamiento_gb' => 200, 'max_jugadores' => 200,
        'precio_mensual' => null, 'precio_anual' => null, 'estado' => 'solo_cotizar',
    ],
    'ghost-warrior' => [
        'titulo' => 'Ghost Warrior', 'memoria_mb' => 262144, 'cpu_cores' => 12, 'almacenamiento_gb' => 400, 'max_jugadores' => null,
        'precio_mensual' => null, 'precio_anual' => null, 'estado' => 'solo_cotizar',
    ],
];
