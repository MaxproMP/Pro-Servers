<?php

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// Entrega manual: con un plan pago confirmado y sin servidor propio, /api/me devuelve preparando_servidor = true.
beforeEach(function () {
    config(['services.daemon.secret' => 'secreto-daemon']);
    // Demonio simulado: $this->propios es cuántos servidores tiene la cuenta como dueña ('caido' = no responde).
    $this->propios = 0;
    $propios = &$this->propios;
    Http::fake(function (HttpRequest $r) use (&$propios) {
        if (parse_url($r->url(), PHP_URL_PATH) === '/api/internal/servidores-propios') {
            if ($propios === 'caido') {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(['cantidad' => $propios]);
        }

        return Http::response(['success' => true]);
    });
    $this->h = tokenFirebase('uid-prep', 'prep@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
    $this->c = Cliente::where('firebase_uid', 'uid-prep')->firstOrFail();
});

function prepSuscripcion(Cliente $c, array $extra = []): Suscripcion
{
    return Suscripcion::create($extra + ['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', 'hierro')->value('id'), 'estado' => 'activa',
        'ciclo_meses' => 1, 'fecha_inicio' => now(), 'fecha_vencimiento' => now()->addMonth()]);
}

function prepPago(Suscripcion $s, string $estado = 'completado', string $concepto = 'plan'): Pago
{
    return Pago::create(['suscripcion_id' => $s->id, 'concepto' => $concepto, 'creditos' => $concepto === 'creditos' ? 100 : null,
        'monto' => 16.49, 'monto_ars' => 16490, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta',
        'transaccion_id' => 'PREP-'.uniqid(), 'estado' => $estado]);
}

function prepMe(array $h): bool
{
    return test()->getJson('/api/me', $h)->assertOk()->json('preparando_servidor');
}

function prepConsultasAlDemonio(): int
{
    return Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/api/internal/servidores-propios')->count();
}

it('con el pago del plan confirmado y sin servidor asignado muestra "Preparando tu servidor"', function () {
    prepPago(prepSuscripcion($this->c));

    expect(prepMe($this->h))->toBeTrue();
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/internal/servidores-propios')
        && $r['uid'] === 'uid-prep' && $r->hasHeader('x-daemon-secret', 'secreto-daemon'));
});

it('cuando el servidor queda asignado a la cuenta el aviso se apaga', function () {
    prepPago(prepSuscripcion($this->c));
    expect(prepMe($this->h))->toBeTrue();

    $this->propios = 1; // el staff asignó el servidor
    expect(prepMe($this->h))->toBeFalse();
});

it('sin pago confirmado, con solo un pago de créditos, en la prueba gratis o sin plan no se muestra ni se consulta al demonio', function () {
    expect(prepMe($this->h))->toBeFalse(); // sin plan

    $s = prepSuscripcion($this->c);
    prepPago($s, 'pendiente');
    prepPago($s, 'completado', 'creditos');
    expect(prepMe($this->h))->toBeFalse();

    $s->update(['trial_ends_at' => now()->addDays(15)]);
    prepPago($s);
    expect(prepMe($this->h))->toBeFalse()
        ->and(prepConsultasAlDemonio())->toBe(0);
});

it('si el demonio no responde no se muestra el aviso (no se sabe si ya tiene servidor)', function () {
    prepPago(prepSuscripcion($this->c));
    $this->propios = 'caido';

    expect(prepMe($this->h))->toBeFalse();
});
