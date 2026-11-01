<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: solo crea una tabla. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// Guarda únicamente el hash de cada código de respaldo del 2FA. cliente_id apunta a clientes (como el resto de las tablas del proyecto);
// al ser una tabla técnica dependiente usa ON DELETE CASCADE.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('codigos_respaldo_2fa', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->string('code_hash');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('codigos_respaldo_2fa');
    }
};
