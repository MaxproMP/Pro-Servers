<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ajustes generales del sitio editables desde el Panel Admin (clave/valor, sin tocar código). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuraciones_sitio', function (Blueprint $table): void {
            $table->id();
            $table->string('clave')->unique();
            $table->text('valor')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuraciones_sitio');
    }
};
