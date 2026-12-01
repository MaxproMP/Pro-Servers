<?php

use App\Mail\PresupuestoMail;
use App\Models\Cliente;
use App\Models\MensajeTicket;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
    config(['services.presupuestos.correo' => 'ventas@proservers.test']);
    $this->h = tokenFirebase('uid-pres', 'pres@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
    $this->c = Cliente::where('firebase_uid', 'uid-pres')->firstOrFail();
});

it('un pedido de presupuesto queda en el ticket y llega por correo al equipo, con el plan y para responderle al cliente', function (string $plan, string $titulo) {
    Mail::fake();

    $this->postJson('/api/presupuesto', ['plan' => $plan, 'mensaje' => 'Necesito 300 jugadores y un modpack pesado.'], $this->h)
        ->assertOk()->assertJson(['success' => true]);

    expect(MensajeTicket::sole()->mensaje)->toStartWith("[Presupuesto · {$titulo}]")->toContain('300 jugadores');
    Mail::assertSent(PresupuestoMail::class, 1);
    Mail::assertSent(PresupuestoMail::class, function (PresupuestoMail $m) use ($titulo) {
        $html = $m->render();

        return $m->hasTo('ventas@proservers.test') && $m->hasReplyTo('pres@gmail.com') && $m->plan === $titulo
            && $m->clienteId === $this->c->id && str_contains($m->envelope()->subject, $titulo)
            && str_contains($html, '300 jugadores') && str_contains($html, 'pres@gmail.com') && ! str_contains($html, 'Si no fuiste vos');
    });
})->with([['ghost-warrior', 'Ghost Warrior'], ['enterprise', 'Enterprise'], ['netherite', 'Netherite']]);

it('sin correo de destino configurado el pedido igual queda en el ticket y se registra el aviso', function () {
    config(['services.presupuestos.correo' => null]);
    Mail::fake();
    Log::spy();

    $this->postJson('/api/presupuesto', ['plan' => 'enterprise', 'mensaje' => 'Quiero una red de servidores.'], $this->h)->assertOk();

    expect(MensajeTicket::count())->toBe(1);
    Mail::assertNothingSent();
    Log::shouldHaveReceived('warning')->with('Pedido de presupuesto sin correo de destino (PRESUPUESTOS_CORREO)', Mockery::any())->once();
});

it('si el correo falla el cliente igual recibe confirmación, el pedido queda en el ticket y el error se registra', function () {
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp caído'));
    Log::spy();

    $this->postJson('/api/presupuesto', ['plan' => 'ghost-warrior', 'mensaje' => 'Necesito 128 GB de RAM.'], $this->h)->assertOk();

    expect(MensajeTicket::count())->toBe(1);
    Log::shouldHaveReceived('warning')->with('No se pudo enviar el aviso de presupuesto', Mockery::on(fn ($c) => $c['error'] === 'smtp caído'))->once();
});

it('el pedido exige sesión, un plan del catálogo y un mensaje de al menos 10 caracteres', function () {
    Mail::fake();
    $this->postJson('/api/presupuesto', ['plan' => 'enterprise', 'mensaje' => 'Un mensaje válido.'])->assertStatus(401);
    $this->postJson('/api/presupuesto', ['plan' => 'plan-inventado', 'mensaje' => 'Un mensaje válido.'], $this->h)->assertStatus(422);
    $this->postJson('/api/presupuesto', ['plan' => 'enterprise', 'mensaje' => 'corto'], $this->h)->assertStatus(422);

    expect(MensajeTicket::count())->toBe(0);
    Mail::assertNothingSent();
});
