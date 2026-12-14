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
 * Precios en USD. precio_mensual es el del ciclo de 1 mes. precios (opcional) fija el total de 3, 6 y 12 meses;
 * el ciclo que no esté ahí sale de CheckoutController::DESCUENTOS (anual = precio_mensual x 12 con 20 % de descuento).
 * Un precio fijo inválido (ciclo 1 o inexistente, monto <= 0) deja el plan sin vender.
 * Precios 2026-12: anteriores x 1,077 redondeados al ,99 más cercano (redstone 12,99 -> 13,99).
 *
 * consultas_ia: cupo mensual de consultas a Mine AI (se renueva cada mes desde el inicio de la suscripción).
 * heap_mb:      (opcional) heap de la JVM del servidor. Lo manda NodeProxyController al demonio; sin él, el 80 % de la RAM.
 *              No pasa a la tabla planes: se lee siempre de acá.
 * funciones:    archivos (gestor de archivos), compartir (invitar a otros al panel), prueba (prueba gratis de 15 días).
 * Los planes solo_cotizar pueden no tener specs (null = "a medida") y no necesitan fila en la tabla planes.
 *
 * Escalera 2026-11-28 (pendiente de publicar): Netherite tiene precio cargado pero queda solo_cotizar hasta confirmarlo.
 * Después de cambiar este archivo en el servidor: `php artisan config:cache` (si la config está cacheada)
 * y `php artisan planes:sincronizar` para copiar RAM, CPU, disco, jugadores y precio a la tabla planes
 * (de ahí salen los límites de los contenedores y el MRR del Panel Admin).
 */

return [
    'redstone' => [
        // 7 GB de contenedor con heap de 6 GB (heap_mb). Medido en la VPS con Paper sin jugadores: ~1,9 GB en uso, sin OOM.
        'titulo' => 'Redstone', 'memoria_mb' => 7168, 'heap_mb' => 6144, 'cpu_cores' => 2, 'almacenamiento_gb' => 20, 'max_jugadores' => 4,
        'precio_mensual' => 13.99, 'precios' => [3 => 37.99, 6 => 70.99, 12 => 133.99], 'estado' => 'publicado', 'consultas_ia' => 100,
        'funciones' => ['archivos' => true, 'compartir' => false, 'prueba' => true],
    ],
    // Hierro a Netherite: cada plan en su VPS de la misma RAM nominal (12/24/48/64/96 GB). Se publica 1 GB menos para el sistema
    // y el heap es la RAM publicada menos 1 GB (lo que la JVM usa fuera del heap). Decisión 2026-12-14.
    'hierro' => [
        'titulo' => 'Hierro', 'memoria_mb' => 11264, 'heap_mb' => 10240, 'cpu_cores' => 6, 'almacenamiento_gb' => 40, 'max_jugadores' => 10,
        'precio_mensual' => 17.99, 'precios' => [3 => 47.99, 6 => 90.99, 12 => 169.99], 'estado' => 'publicado', 'consultas_ia' => 300,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
    'cobre' => [
        'titulo' => 'Cobre', 'memoria_mb' => 23552, 'heap_mb' => 22528, 'cpu_cores' => 8, 'almacenamiento_gb' => 60, 'max_jugadores' => 20,
        'precio_mensual' => 28.99, 'precios' => [3 => 76.99, 6 => 145.99, 12 => 273.99], 'estado' => 'publicado', 'consultas_ia' => 600,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
    'oro' => [
        'titulo' => 'Oro', 'memoria_mb' => 48128, 'heap_mb' => 47104, 'cpu_cores' => 12, 'almacenamiento_gb' => 80, 'max_jugadores' => 50,
        'precio_mensual' => 46.99, 'precios' => [3 => 127.99, 6 => 241.99, 12 => 454.99], 'estado' => 'publicado', 'consultas_ia' => 1500,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
    'diamante' => [
        'titulo' => 'Diamante', 'memoria_mb' => 64512, 'heap_mb' => 63488, 'cpu_cores' => 16, 'almacenamiento_gb' => 120, 'max_jugadores' => 100,
        'precio_mensual' => 85.99, 'precios' => [3 => 232.99, 6 => 438.99, 12 => 826.99], 'estado' => 'publicado', 'consultas_ia' => 4000,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
    // Publicado y a la venta a 99,99. Jugadores: a definir.
    'netherite' => [
        'titulo' => 'Netherite', 'memoria_mb' => 97280, 'heap_mb' => 96256, 'cpu_cores' => 18, 'almacenamiento_gb' => 150, 'max_jugadores' => null,
        'precio_mensual' => 107.99, 'precios' => [3 => 290.99, 6 => 548.99, 12 => 1033.99], 'estado' => 'publicado', 'consultas_ia' => 15000,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
    'ghost-warrior' => [
        'titulo' => 'Ghost Warrior', 'memoria_mb' => 131072, 'cpu_cores' => 12, 'almacenamiento_gb' => 400, 'max_jugadores' => null,
        'precio_mensual' => null, 'estado' => 'solo_cotizar', 'consultas_ia' => null, 'presupuesto' => true,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
    'enterprise' => [
        'titulo' => 'Enterprise', 'memoria_mb' => null, 'cpu_cores' => null, 'almacenamiento_gb' => null, 'max_jugadores' => null,
        'precio_mensual' => null, 'estado' => 'solo_cotizar', 'consultas_ia' => null, 'presupuesto' => true,
        'funciones' => ['archivos' => true, 'compartir' => true, 'prueba' => false],
    ],
];
