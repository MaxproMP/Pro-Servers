<?php

/*
 * Paquetes de consultas extra de Mine AI (USD; 1 crédito = 1 consulta). Se compran desde el checkout (Mercado Pago) y
 * vencen al terminar el período del plan vigente (antes, si la suscripción se cancela o vence); el cupo del plan se renueva
 * cada mes. La clave es la cantidad de consultas. La compra queda bloqueada mientras PAGOS_ACTIVOS=false.
 * El cupo mensual de cada plan está en config/planes.php (consultas_ia).
 *
 * Cantidad personalizada: entre "minimo" y "maximo", en múltiplos de "multiplo". El precio sale de los paquetes: cada
 * crédito cuesta lo mismo que en el paquete más grande que entra en la cantidad (con los paquetes de abajo: desde 100,
 * US$ 0,02; desde 500, US$ 0,018; desde 1.000, US$ 0,016; 5.000 créditos = US$ 80). Un paquete cuesta lo mismo pedido
 * como paquete o como cantidad. Sin esta clave solo se venden los paquetes.
 */

return [
    'paquetes' => [
        100 => 2.00,
        500 => 9.00,
        1000 => 16.00,
    ],
    'personalizado' => [
        'minimo' => 100,
        'maximo' => 100000,
        'multiplo' => 100,
    ],
];
