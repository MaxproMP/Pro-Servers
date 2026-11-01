<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: solo crea una tabla. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// Enlaces de un solo uso para recuperar el acceso cuando se pierde el 2FA. Se guarda solo el hash del token.
// staff_id no tiene clave foránea: SQL Server rechaza un segundo camino en cascada hacia clientes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recuperaciones_2fa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('origen', 10); // usuario | staff (quién pidió el enlace)
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->timestamp('expira_at');
            $table->timestamp('usado_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recuperaciones_2fa');
    }
};
