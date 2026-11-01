<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: solo crea una tabla. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// Llaves de acceso (passkeys / WebAuthn). La clave pública y el contador viajan en `registro` (JSON del CredentialRecord
// de web-auth/webauthn-lib); credential_id va aparte, único e indexado, para buscar la llave al iniciar sesión.
// Tabla técnica dependiente de clientes: ON DELETE CASCADE. No reemplaza ni toca `webauthn_credentials` (Laragear, sin uso).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('llaves_acceso', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->string('nombre', 60);
            $table->string('credential_id', 255)->unique(); // base64url del ID de la credencial
            $table->text('registro');
            $table->timestamp('ultimo_uso_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llaves_acceso');
    }
};
