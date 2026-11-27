<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: una columna nullable. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// Suscripción reembolsada cuyos servidores todavía no se pudieron congelar / descongelar (desde cuándo); NULL = nada
// pendiente. suscripciones:vencer reintenta las que tengan valor.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suscripciones', function (Blueprint $table): void {
            $table->timestamp('congelar_pendiente_desde')->nullable();
            $table->timestamp('descongelar_pendiente_desde')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suscripciones', function (Blueprint $table): void {
            $table->dropColumn(['congelar_pendiente_desde', 'descongelar_pendiente_desde']);
        });
    }
};
