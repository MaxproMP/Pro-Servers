<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: solo agrega dos columnas nulas. No se ejecuta sola: corre con `php artisan migrate` al desplegar.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets_soporte', function (Blueprint $table): void {
            $table->unsignedTinyInteger('calificacion')->nullable();
            $table->timestamp('calificado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tickets_soporte', function (Blueprint $table): void {
            $table->dropColumn(['calificacion', 'calificado_at']);
        });
    }
};
