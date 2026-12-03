<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Models\Plan;
use App\Support\Catalogo;
use Illuminate\Http\JsonResponse;

/** Los planes se definen en config/planes.php: el Panel Admin los muestra, no los edita. */
final class PlanAdminController extends AdminController
{
    /** Filas de la tabla planes (con su id, para asignar planes a clientes) junto con el estado y precio del catálogo. */
    public function index(): JsonResponse
    {
        $planes = Plan::orderBy('memoria_mb')->get()->map(function (Plan $p): array {
            $c = Catalogo::plan($p->nombre);
            $venta = Catalogo::comprable($p->nombre);

            return $p->toArray() + [
                'estado' => $c['estado'] ?? 'oculto',
                'precio_catalogo' => $venta ? round((float) $c['precio_mensual'], 2) : null,
                'precio_anual' => Catalogo::precio($p->nombre, 12),
                'consultas_ia' => Catalogo::cupoIa($p->nombre),
            ];
        });

        return response()->json(['success' => true, 'planes' => $planes, 'fuente' => 'config/planes.php']);
    }

    public function update(): JsonResponse
    {
        return response()->json([
            'error' => 'Los planes se editan en config/planes.php y se aplican con php artisan planes:sincronizar.',
        ], 409);
    }

    /** Catálogo público: lo que no está oculto en config/planes.php, más los paquetes de créditos extra (config/creditos.php). */
    public function publico(): JsonResponse
    {
        return response()->json([
            'trial_dias' => (int) config('services.trial.dias'),
            'tasa_ars' => \App\Support\Cobro::tasa(), // pesos por dólar de Mercado Pago; null = no se muestran pesos
            'planes' => Catalogo::publico(),
            'paquetes_ia' => \App\Http\Controllers\Api\MineAiController::paquetes(),
            'creditos_personalizados' => \App\Http\Controllers\Api\MineAiController::personalizado(),
        ]);
    }
}
