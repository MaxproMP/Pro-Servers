<?php

/*
 * Precios especiales por cuenta, en USD por el total del ciclo: [cliente_id => [plan => [ciclo_meses => usd]]].
 * Solo valen para esa cuenta, en el checkout normal y para un plan que se vende. No cambian el precio público
 * (/api/plans), ni la tabla planes, ni planes:sincronizar. Para quitarlos: return [];
 */
return [
    // PS-000006: prueba de pago real antes del lanzamiento. Vaciar después de la prueba.
    6 => ['redstone' => [1 => 11.00]],
];
