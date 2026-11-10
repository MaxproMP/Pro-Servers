<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: una columna nullable. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// Idioma elegido por la cuenta (es|en|zh) para correos y comprobantes; NULL = español.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table): void {
            $table->string('idioma', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $table): void {
            $table->dropColumn('idioma');
        });
    }
};
