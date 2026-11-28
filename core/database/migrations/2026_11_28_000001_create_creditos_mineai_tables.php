<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Créditos de Mine AI. Aditiva y reversible; no se ejecuta sola (php artisan migrate --force al desplegar).
// - creditos_mineai: una fila por cliente. cupo_usado cuenta las consultas del período mensual (periodo_desde) contra el
//   cupo del plan (config/planes.php, consultas_ia). También es la fila que se bloquea para descontar sin carreras.
// - creditos_extra: un lote por paquete comprado (pago_id), con su vencimiento: el fin del período de la suscripción vigente
//   al acreditarse. Sin suscripción vigente (cancelada o vencida) los lotes vencen ese día. mineai:vencer-extras pasa lo
//   que quede de un lote vencido a "vencidos".
// - consultas_mineai: una fila por consulta, con el origen del crédito y los tokens que informó el proveedor (costo real).
//   cliente_id es quien paga (el dueño del servidor, o el staff que diagnostica); solicitante_id, quien la pidió (un invitado
//   consume el cupo del dueño).
// - pagos.concepto / pagos.creditos: un pago puede ser de un plan (como hasta ahora) o de un paquete de créditos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creditos_mineai', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cliente_id')->unique()->constrained('clientes')->noActionOnDelete();
            $table->timestamp('periodo_desde')->nullable();
            $table->unsignedInteger('cupo_usado')->default(0);
            $table->timestamps();
        });

        Schema::create('creditos_extra', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->noActionOnDelete();
            $table->foreignId('pago_id')->unique()->constrained('pagos')->noActionOnDelete(); // un lote por pago: acreditar es idempotente
            $table->unsignedInteger('cantidad');
            $table->unsignedInteger('restante');
            $table->unsignedInteger('vencidos')->default(0);
            $table->timestamp('vence_at')->nullable(); // null: la suscripción no tenía fecha de fin (vence con ella)
            $table->timestamps();
            $table->index(['cliente_id', 'vence_at']);
        });

        Schema::create('consultas_mineai', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->noActionOnDelete();
            $table->foreignId('solicitante_id')->nullable()->constrained('clientes')->noActionOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets_soporte')->nullOnDelete();
            $table->string('servidor_id', 64);
            $table->string('origen', 10); // cupo | extra | staff
            $table->string('estado', 12); // completada | fallida
            $table->string('proveedor', 20)->nullable();
            $table->string('modelo', 120)->nullable();
            $table->unsignedInteger('tokens_entrada')->nullable();
            $table->unsignedInteger('tokens_salida')->nullable();
            $table->timestamps();
            $table->index(['cliente_id', 'created_at']);
        });

        Schema::table('pagos', function (Blueprint $table): void {
            $table->string('concepto', 12)->default('plan');
            $table->unsignedInteger('creditos')->nullable();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE creditos_mineai ADD CONSTRAINT creditos_mineai_saldo_check CHECK (cupo_usado >= 0)');
            DB::statement('ALTER TABLE creditos_extra ADD CONSTRAINT creditos_extra_lote_check CHECK (cantidad > 0 AND restante >= 0 AND vencidos >= 0 AND restante + vencidos <= cantidad)');
            DB::statement("ALTER TABLE consultas_mineai ADD CONSTRAINT consultas_mineai_origen_check CHECK (origen in ('cupo', 'extra', 'staff'))");
            DB::statement("ALTER TABLE consultas_mineai ADD CONSTRAINT consultas_mineai_estado_check CHECK (estado in ('completada', 'fallida'))");
            DB::statement("ALTER TABLE pagos ADD CONSTRAINT pagos_concepto_check CHECK (concepto in ('plan', 'creditos'))");
            DB::statement('ALTER TABLE pagos ADD CONSTRAINT pagos_creditos_check CHECK (creditos IS NULL OR creditos > 0)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE pagos DROP CONSTRAINT pagos_concepto_check');
            DB::statement('ALTER TABLE pagos DROP CONSTRAINT pagos_creditos_check');
            // SQL Server: el default de concepto es una restricción con nombre generado; Laravel la quita con dropColumn.
        }
        Schema::table('pagos', function (Blueprint $table): void {
            $table->dropColumn(['concepto', 'creditos']);
        });
        Schema::dropIfExists('consultas_mineai');
        Schema::dropIfExists('creditos_extra');
        Schema::dropIfExists('creditos_mineai');
    }
};
