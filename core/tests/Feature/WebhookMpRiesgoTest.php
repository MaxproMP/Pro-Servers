<?php

use App\Models\Pago;
use App\Services\ActivadorPagos;
use App\Services\AuditLogService;
use App\Services\MercadoPagoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

const DISCORD = 'https://discord.test/api/webhooks/1/x';

beforeEach(function () {
    $this->resultados = [];
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturnUsing(function ($evento, $tipo, $id, $srv, $payload) {
        $this->resultados[] = [$evento, $id, $payload['tipo'] ?? null, $payload['resultado'] ?? null];

        return new \App\Models\AuditEvent();
    })->byDefault();
    Mail::fake();
    Cache::flush();
    config(['app.url' => 'https://proservers.test', 'services.daemon.secret' => 's', 'services.discord.ventas_webhook' => DISCORD]);
    $this->mp = fakeMp(); // modo prueba, tasa 1000: nada sale a la red
    $this->mp->shouldReceive('obtenerPago')->andReturn(null)->byDefault();
    $this->h = tokenFirebase('uid-riesgo', 'riesgo@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
    $this->postJson('/api/checkout/mercadopago', ['plan_nombre' => 'oro', 'ciclo_meses' => 1, 'monto_ars' => arsDe('oro', 1)], $this->h)->assertOk();
    $this->pago = Pago::latest('id')->firstOrFail();
    Http::fake(['*' => Http::response(['success' => true, 'afectados' => 1])]);
    app(ActivadorPagos::class)->completar($this->pago, 'tarjeta');
    expect($this->pago->fresh()->estado)->toBe('completado');
    mpPago($this->mp, '900', ['external_reference' => $this->pago->transaccion_id]);
    Http::fake(['*' => Http::response(['success' => true, 'afectados' => 1])]); // limpia lo enviado al activar
});

function avisoRiesgo(string $tipo, string $id, array $data = [], string $secret = 'mp-secret')
{
    $ts = '1700000000';
    $firma = hash_hmac('sha256', "id:{$id};request-id:req-9;ts:{$ts};", $secret);

    return test()->postJson('/api/webhooks/mercadopago', ['type' => $tipo, 'data' => ['id' => $id] + $data], ['x-signature' => "ts={$ts},v1={$firma}", 'x-request-id' => 'req-9']);
}

function contracargoMp(string $id, array $datos = []): void
{
    test()->mp->shouldReceive('obtenerContracargo')->with($id)->andReturn($datos + [
        'id' => $id, 'pagos' => ['900'], 'monto' => 46990.0, 'moneda' => 'ARS', 'coverage_applied' => null,
        'documentacion_requerida' => true, 'vence_documentacion' => '2026-12-20', 'live_mode' => false,
    ]);
}

function discordEnviados(): array
{
    return Http::recorded(fn (HttpRequest $r) => $r->url() === DISCORD)->map(fn ($par) => $par[0]['content'])->values()->all();
}

function congelados(): array
{
    return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/api/admin/freeze'))->map(fn ($par) => $par[0]->data())->values()->all();
}

// ---------- Firma ----------

it('un aviso de riesgo con firma inválida da 401, no cambia nada, queda auditado y avisa a Discord una vez por hora', function () {
    $this->mp->shouldNotReceive('obtenerContracargo');
    avisoRiesgo('topic_chargebacks_wh', '77', [], 'otra-clave')->assertStatus(401);
    avisoRiesgo('topic_chargebacks_wh', '77', [], 'otra-clave')->assertStatus(401);

    expect($this->pago->fresh()->estado)->toBe('completado')
        ->and($this->resultados)->toBe([
            ['mercadopago.notificacion', '77', 'topic_chargebacks_wh', 'firma_invalida'],
            ['mercadopago.notificacion', '77', 'topic_chargebacks_wh', 'firma_invalida'],
        ])
        ->and(discordEnviados())->toHaveCount(1)
        ->and(discordEnviados()[0])->toContain('firma inválida')->toContain('topic_chargebacks_wh');
});

it('un aviso de pago con firma inválida sigue sin auditarse ni avisar (no es de riesgo)', function () {
    $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '1']])->assertStatus(401);
    expect($this->resultados)->toBe([])->and(discordEnviados())->toBe([]);
});

// ---------- Contracargo ----------

it('contracargo abierto: pago en contracargo, suscripción reembolsada, servidores congelados por reembolso y aviso', function () {
    contracargoMp('77');
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk()->assertJson(['status' => 'ok']);

    $s = $this->pago->suscripcion->fresh();
    expect($this->pago->fresh()->estado)->toBe('contracargo')
        ->and($s->estado)->toBe('reembolsada')
        ->and($s->congelar_pendiente_desde)->toBeNull() // el demonio confirmó
        ->and($s->cliente->fresh()->plan_activo)->toBe('ninguno')
        ->and(congelados())->toBe([['uid' => 'uid-riesgo', 'freeze' => true, 'motivo' => 'reembolso']])
        ->and($this->resultados)->toBe([['mercadopago.notificacion', '77', 'topic_chargebacks_wh', 'contracargo_aplicado']])
        ->and(discordEnviados())->toHaveCount(1)
        ->and(discordEnviados()[0])->toContain('Contracargo')->toContain('#PS-'.str_pad((string) $this->pago->id, 6, '0', STR_PAD_LEFT))->toContain('2026-12-20');
});

it('contracargo repetido no vuelve a dar de baja ni a avisar', function () {
    contracargoMp('77');
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk();
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk();

    expect(congelados())->toHaveCount(1)->and(discordEnviados())->toHaveCount(1)
        ->and(array_column($this->resultados, 3))->toBe(['contracargo_aplicado', 'repetido']);
});

it('contracargo perdido después de abierto: avisa una vez más y la suscripción sigue de baja', function () {
    contracargoMp('77');
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk();
    $this->mp->shouldReceive('obtenerContracargo')->with('78')->andReturn(['id' => '77', 'pagos' => ['900'], 'monto' => 1.0, 'moneda' => 'ARS', 'coverage_applied' => false, 'documentacion_requerida' => false, 'vence_documentacion' => null, 'live_mode' => false]);
    avisoRiesgo('topic_chargebacks_wh', '78')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('contracargo')
        ->and(discordEnviados())->toHaveCount(2)->and(discordEnviados()[1])->toContain('perdido');
});

it('contracargo ganado: no toca el pago ni los servidores, solo avisa', function () {
    contracargoMp('77', ['coverage_applied' => true]);
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')->and(congelados())->toBe([])
        ->and(array_column($this->resultados, 3))->toBe(['contracargo_ganado'])
        ->and(discordEnviados()[0])->toContain('a favor');
});

it('contracargo sobre un pago ya reembolsado: no cambia nada y avisa para revisar', function () {
    app(ActivadorPagos::class)->reembolsar($this->pago);
    Http::fake(['*' => Http::response(['success' => true])]);
    contracargoMp('77');
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('reembolsado')->and(congelados())->toBe([])
        ->and(array_column($this->resultados, 3))->toBe(['contracargo_pago_reembolsado'])
        ->and(discordEnviados()[0])->toContain('revisarlo a mano');
});

it('contracargo de un pago ajeno o inexistente no cambia nada ni avisa', function () {
    mpPago($this->mp, '901', ['external_reference' => 'PRO-DE-OTRO-SISTEMA']);
    contracargoMp('77', ['pagos' => ['901', '902']]);
    $this->mp->shouldReceive('obtenerContracargo')->with('79')->andReturn(null);
    avisoRiesgo('topic_chargebacks_wh', '77')->assertOk();
    avisoRiesgo('topic_chargebacks_wh', '79')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')->and(congelados())->toBe([])->and(discordEnviados())->toBe([])
        ->and(array_column($this->resultados, 3))->toBe(['ajeno', 'contracargo_inexistente']);
});

it('si la consulta del contracargo falla responde 502 para que MP reintente y no cambia nada', function () {
    $this->mp->shouldReceive('obtenerContracargo')->andThrow(new RuntimeException('MP caído'));
    avisoRiesgo('topic_chargebacks_wh', '77')->assertStatus(502);

    expect($this->pago->fresh()->estado)->toBe('completado')->and($this->resultados)->toBe([]);
});

// ---------- Reclamo ----------

it('reclamo: solo audita y avisa una vez por etapa y estado; no toca la cuenta', function () {
    $r = ['id' => '55', 'pago' => '900', 'recurso' => 'payment', 'tipo' => 'mediations', 'etapa' => 'claim', 'estado' => 'opened', 'motivo' => 'PNR'];
    $this->mp->shouldReceive('obtenerReclamo')->with('55')->andReturn($r);
    $this->mp->shouldReceive('obtenerReclamo')->with('56')->andReturn(['etapa' => 'dispute'] + $r);
    avisoRiesgo('topic_claims_integration_wh', '55')->assertOk();
    avisoRiesgo('topic_claims_integration_wh', '55')->assertOk();
    avisoRiesgo('topic_claims_integration_wh', '56')->assertOk();

    expect($this->pago->fresh()->estado)->toBe('completado')->and(congelados())->toBe([])
        ->and(array_column($this->resultados, 3))->toBe(['reclamo_avisado', 'repetido', 'reclamo_avisado'])
        ->and(discordEnviados())->toHaveCount(2)
        ->and(discordEnviados()[0])->toContain('Reclamo')->toContain('PNR');
});

it('reclamo sobre otro recurso o un pago ajeno no avisa', function () {
    $this->mp->shouldReceive('obtenerReclamo')->with('55')->andReturn(['id' => '55', 'pago' => null, 'recurso' => 'order', 'tipo' => 'mediations', 'etapa' => 'claim', 'estado' => 'opened', 'motivo' => null]);
    avisoRiesgo('topic_claims_integration_wh', '55')->assertOk();

    expect(discordEnviados())->toBe([])->and(array_column($this->resultados, 3))->toBe(['ajeno']);
});

// ---------- Alerta de fraude ----------

it('alerta de fraude: congela la cuenta como el staff (sin motivo, Zona de Hielo) y avisa', function () {
    avisoRiesgo('stop_delivery_op_wh', '900')->assertOk();

    $cliente = $this->pago->suscripcion->cliente->fresh();
    expect($cliente->estado)->toBe('congelado')
        ->and(congelados())->toBe([['uid' => 'uid-riesgo', 'freeze' => true]])
        ->and($this->pago->fresh()->estado)->toBe('completado') // el pago lo revisa el staff
        ->and(array_column($this->resultados, 3))->toBe(['fraude_congelado'])
        ->and(discordEnviados()[0])->toContain('Alerta de fraude')->toContain('Zona de Hielo');
});

it('alerta de fraude con el id del pago en data.payment_id', function () {
    avisoRiesgo('stop_delivery_op_wh', 'abc123', ['payment_id' => '900'])->assertOk();
    expect($this->pago->suscripcion->cliente->fresh()->estado)->toBe('congelado');
});

it('alerta de fraude: si la consulta a MP falla igual responde 200, audita pendiente_revision y avisa', function () {
    $this->mp->shouldReceive('obtenerPago')->with('903')->andThrow(new RuntimeException('MP caído'));
    avisoRiesgo('stop_delivery_op_wh', '903')->assertOk();

    expect($this->pago->suscripcion->cliente->fresh()->estado)->toBe('activo')
        ->and(array_column($this->resultados, 3))->toBe(['pendiente_revision'])
        ->and(discordEnviados()[0])->toContain('sin procesar');
});

it('alerta de fraude: si el nodo falla la cuenta igual queda congelada y el aviso pide congelar a mano', function () {
    Http::swap(new \Illuminate\Http\Client\Factory()); // sin el '*' exitoso del beforeEach
    Http::fake([DISCORD => Http::response([], 204), '*' => Http::response(['success' => false], 500)]);
    avisoRiesgo('stop_delivery_op_wh', '900')->assertOk();

    expect($this->pago->suscripcion->cliente->fresh()->estado)->toBe('congelado')
        ->and(array_column($this->resultados, 3))->toBe(['fraude_sin_congelar'])
        ->and(discordEnviados()[0])->toContain('a mano');
});

it('alerta de fraude sobre la cuenta CEO no la congela', function () {
    $this->pago->suscripcion->cliente->update(['role' => 'ceo']);
    avisoRiesgo('stop_delivery_op_wh', '900')->assertOk();

    expect($this->pago->suscripcion->cliente->fresh()->estado)->toBe('activo')->and(congelados())->toBe([])
        ->and(array_column($this->resultados, 3))->toBe(['fraude_sin_congelar']);
});

it('alerta de fraude de un pago ajeno no congela nada', function () {
    avisoRiesgo('stop_delivery_op_wh', '904')->assertOk();
    expect(congelados())->toBe([])->and(discordEnviados())->toBe([])->and(array_column($this->resultados, 3))->toBe(['ajeno']);
});

// ---------- Otros tipos ----------

it('un tipo desconocido firmado sigue respondiendo ignorado', function () {
    avisoRiesgo('topic_otra_cosa', '5')->assertOk()->assertJson(['status' => 'ignorado']);
    expect(array_column($this->resultados, 3))->toBe(['ignorado']);
});

// ---------- Lectura de la API de MP ----------

it('obtenerContracargo y obtenerReclamo leen la API de MP; 404 da null y otro error lanza excepción', function () {
    $this->app->forgetInstance(MercadoPagoService::class);
    $this->app->offsetUnset(MercadoPagoService::class);
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        'api.mercadopago.com/users/me' => Http::response(['test_data' => ['test_user' => true]]),
        'api.mercadopago.com/v1/chargebacks/77' => Http::response(['id' => '77', 'payments' => [900, 'x'], 'amount' => 10, 'currency' => 'ARS', 'coverage_applied' => false, 'documentation_required' => true, 'date_documentation_deadline' => '2026-12-20T00:00:00Z', 'live_mode' => false]),
        'api.mercadopago.com/v1/chargebacks/78' => Http::response([], 404),
        'api.mercadopago.com/v1/chargebacks/79' => Http::response([], 500),
        'api.mercadopago.com/post-purchase/v1/claims/55' => Http::response(['id' => 55, 'resource' => 'payment', 'resource_id' => 900, 'type' => 'mediations', 'stage' => 'claim', 'status' => 'opened', 'reason_id' => 'PNR']),
    ]);
    $mp = new MercadoPagoService();

    expect($mp->obtenerContracargo('77'))->toMatchArray(['id' => '77', 'pagos' => ['900'], 'coverage_applied' => false, 'vence_documentacion' => '2026-12-20T00:00:00Z'])
        ->and($mp->obtenerContracargo('78'))->toBeNull()
        ->and($mp->obtenerReclamo('55'))->toMatchArray(['id' => '55', 'pago' => '900', 'etapa' => 'claim', 'estado' => 'opened', 'motivo' => 'PNR']);
    expect(fn () => $mp->obtenerContracargo('79'))->toThrow(RuntimeException::class);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'chargebacks/77') && $r->hasHeader('Authorization', 'Bearer TEST-token'));
});
