<?php

/*
 * Paquetes de consultas extra de Mine AI (USD). Se compran desde el checkout (Mercado Pago) y no vencen mientras la
 * cuenta esté activa. La clave es la cantidad de consultas. La compra queda bloqueada mientras PAGOS_ACTIVOS=false.
 * El cupo mensual de cada plan está en config/planes.php (consultas_ia).
 */

return [
    'paquetes' => [
        100 => 2.00,
        500 => 9.00,
        1000 => 16.00,
    ],
];
