<?php

use App\Http\Middleware\FirebaseTokenMiddleware;
use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->eventos = [];
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function (string $evento, string $tipo, $actor = null, $server = null, array $payload = []) {
        $this->eventos[] = ['evento' => $evento, 'payload' => $payload];

        return new \App\Models\AuditEvent();
    })->byDefault();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's']);
    $this->mp = fakeMp();
    Cache::flush();
    Http::fake(['*' => Http::response(['success' => true])]);
    $this->cliente = Cliente::create(['firebase_uid' => 'uid-anular', 'email' => 'anular@test.com', 'username' => 'anular', 'nombre' => 'Cliente', 'password' => 'x', 'role' => 'user', 'plan_activo' => 'ninguno']);
});

function adminAnular(string $rol = 'admin'): Cliente
{
    test()->withoutMiddleware(FirebaseTokenMiddleware::class);

    return Cliente::create(['firebase_uid' => "uid-$rol-anula", 'email' => "$rol-anula@test.com", 'username' => "$rol-anula", 'nombre' => 'Staff', 'password' => 'x', 'role' => $rol, 'plan_activo' => 'ninguno']);
}

function pedidoAnular(Cliente $c, string $estadoPago = 'pendiente', string $estadoSub = 'pendiente'): Pago
{
    $s = Suscripcion::create(['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'oro')->value('id'), 'estado' => $estadoSub, 'ciclo_meses' => 1]);

    return Pago::create(['suscripcion_id' => $s->id, 'monto' => 40, 'monto_ars' => 40000, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'no_definido', 'transaccion_id' => 'PS-'.uniqid(), 'estado' => $estadoPago, 'concepto' => 'plan']);
}

function eventosDe(array $eventos, string $nombre): array
{
    return array_values(array_filter($eventos, fn ($e) => $e['evento'] === $nombre));
}

it('anula un pago pendiente (200): pago anulado, suscripción cancelada, sin borrar filas y con auditoría', function () {
    $pago = pedidoAnular($this->cliente);
    $admin = adminAnular();

    $this->actingAs($admin)->postJson("/api/admin/pagos/{$pago->id}/anular", ['motivo' => 'Pedido de prueba'])
        ->assertOk()->assertJson(['success' => true, 'pago_id' => $pago->id, 'suscripcion_cancelada' => true]);

    expect($pago->fresh()->estado)->toBe('anulado')
        ->and($pago->suscripcion->fresh()->estado)->toBe('cancelada')
        ->and(Pago::count())->toBe(1)->and(Suscripcion::count())->toBe(1);
    $ev = eventosDe($this->eventos, 'admin.payment_voided');
    expect($ev)->toHaveCount(1)
        ->and($ev[0]['payload'])->toMatchArray(['pago_id' => $pago->id, 'motivo' => 'Pedido de prueba', 'actor_id' => $admin->id]);
});

it('no anula un pago completado, reembolsado, en contracargo, vencido ni ya anulado (409)', function (string $estado) {
    $pago = pedidoAnular($this->cliente, $estado, 'activa');

    $this->actingAs(adminAnular())->postJson("/api/admin/pagos/{$pago->id}/anular", ['motivo' => 'No corresponde'])->assertStatus(409);

    expect($pago->fresh()->estado)->toBe($estado)
        ->and($pago->suscripcion->fresh()->estado)->toBe('activa')
        ->and(eventosDe($this->eventos, 'admin.payment_voided'))->toBeEmpty();
})->with(['completado', 'reembolsado', 'contracargo', 'vencido', 'anulado']);

it('exige motivo (422) y no cambia nada', function (array $body) {
    $pago = pedidoAnular($this->cliente);

    $this->actingAs(adminAnular())->postJson("/api/admin/pagos/{$pago->id}/anular", $body)->assertStatus(422);

    expect($pago->fresh()->estado)->toBe('pendiente')->and($pago->suscripcion->fresh()->estado)->toBe('pendiente');
})->with([[[]], [['motivo' => '']], [['motivo' => '   ']]]);

it('si la suscripción no está pendiente, solo anula el pago', function () {
    $pago = pedidoAnular($this->cliente, 'pendiente', 'activa');

    $this->actingAs(adminAnular())->postJson("/api/admin/pagos/{$pago->id}/anular", ['motivo' => 'Renovación duplicada'])
        ->assertOk()->assertJson(['suscripcion_cancelada' => false]);

    expect($pago->fresh()->estado)->toBe('anulado')->and($pago->suscripcion->fresh()->estado)->toBe('activa');
});

it('pago inexistente: 404', function () {
    $this->actingAs(adminAnular())->postJson('/api/admin/pagos/999999/anular', ['motivo' => 'x x x'])->assertNotFound();
});

it('soporte no puede anular (mismo permiso que confirmar cobro: ceo y admin)', function () {
    $pago = pedidoAnular($this->cliente);

    $this->actingAs(adminAnular('soporte'))->postJson("/api/admin/pagos/{$pago->id}/anular", ['motivo' => 'Intento'])->assertForbidden();
    expect($pago->fresh()->estado)->toBe('pendiente');
});

it('un pago aprobado por Mercado Pago sobre un pago anulado no activa el plan y deja el evento para devolverlo', function () {
    $pago = pedidoAnular($this->cliente);
    $this->actingAs(adminAnular())->postJson("/api/admin/pagos/{$pago->id}/anular", ['motivo' => 'Cliente desistió'])->assertOk();

    mpPago($this->mp, '777', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 40000.0]);
    $ts = '1700000000';
    $firma = hash_hmac('sha256', "id:777;request-id:req-1;ts:{$ts};", 'mp-secret');
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '777']], ['x-signature' => "ts={$ts},v1={$firma}", 'x-request-id' => 'req-1'])
        ->assertOk();

    expect($pago->fresh()->estado)->toBe('anulado')
        ->and($pago->suscripcion->fresh()->estado)->toBe('cancelada')
        ->and($this->cliente->fresh()->plan_activo)->toBe('ninguno');
    $ev = eventosDe($this->eventos, 'billing.payment_approved_on_voided');
    expect($ev)->toHaveCount(1)
        ->and($ev[0]['payload'])->toMatchArray(['pago_id' => $pago->id, 'transaccion_id' => $pago->transaccion_id, 'accion' => 'devolver_a_mano']);
});

it('un pago anulado con el plazo vencido también deja el evento (el control de anulado va antes que el de vencido)', function () {
    $pago = pedidoAnular($this->cliente);
    $pago->update(['estado' => 'anulado', 'vence_at' => now()->subDay()]);

    expect(app(\App\Services\ActivadorPagos::class)->completar($pago->fresh(), 'tarjeta'))->toBeFalse()
        ->and($pago->fresh()->estado)->toBe('anulado')
        ->and(eventosDe($this->eventos, 'billing.payment_approved_on_voided'))->toHaveCount(1);
});

it('confirmar cobro sobre un pago anulado sigue rechazado (422)', function () {
    $pago = pedidoAnular($this->cliente, 'anulado', 'cancelada');

    $this->actingAs(adminAnular())->postJson('/api/admin/accounting/confirm', ['pago_id' => $pago->id, 'medio_pago' => 'transferencia'])->assertStatus(422);
    expect($pago->fresh()->estado)->toBe('anulado');
});
