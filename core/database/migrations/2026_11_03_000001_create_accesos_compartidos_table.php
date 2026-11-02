<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: solo crea una tabla. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// Acceso compartido a un servidor: quién (invitado) puede qué (permisos) sobre cuál servidor (ID del demonio Node) y quién lo
// concedió (el dueño). invitado_id usa CASCADE (si la cuenta se borra, se va su acceso); creado_por_id usa NO ACTION porque
// SQL Server rechaza un segundo camino en cascada hacia clientes. `permisos` es una lista JSON de claves de la matriz.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accesos_compartidos', function (Blueprint $table): void {
            $table->id();
            $table->string('servidor_id', 64);
            $table->foreignId('invitado_id')->constrained('clientes')->cascadeOnDelete();
            $table->foreignId('creado_por_id')->constrained('clientes')->noActionOnDelete();
            $table->text('permisos');
            $table->timestamps();

            $table->unique(['servidor_id', 'invitado_id']);
            $table->index('invitado_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accesos_compartidos');
    }
};
