<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: tasa_ars = pesos por dólar (MP_TASA_ARS) fijada al crear el pago, para mostrarla en el comprobante.
// Los pagos anteriores quedan en null: su comprobante muestra el total en ARS sin tipo de cambio.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            $table->decimal('tasa_ars', 12, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            $table->dropColumn('tasa_ars');
        });
    }
};
