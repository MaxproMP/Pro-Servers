<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Aditiva y reversible: columnas nullable en pagos. No se ejecuta sola: corre con `php artisan migrate --force` al desplegar.
// - monto_ars: monto en pesos fijado al crear el pago (transferencia, Ualá). El de Mercado Pago se recalcula con la tasa.
// - vence_at: vencimiento de un pago por transferencia sin confirmar (pagos:vencer-transferencias lo pasa a "vencido").
// - referencia_pasarela: id de la orden en la pasarela (uuid de Ualá) para validar sus avisos.
// - confirmado_por_id / confirmado_at: quién del staff confirmó el cobro manual y cuándo (además de la auditoría).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            $table->decimal('monto_ars', 14, 2)->nullable();
            $table->timestamp('vence_at')->nullable();
            $table->string('referencia_pasarela', 64)->nullable()->index();
            $table->foreignId('confirmado_por_id')->nullable()->constrained('clientes')->noActionOnDelete();
            $table->timestamp('confirmado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('confirmado_por_id');
            $table->dropIndex(['referencia_pasarela']);
            $table->dropColumn(['monto_ars', 'vence_at', 'referencia_pasarela', 'confirmado_at']);
        });
    }
};
