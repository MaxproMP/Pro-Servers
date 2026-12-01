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

it('el pedido de presupuesto también se avisa al canal de Discord, con plan, cuenta, ticket y mensaje', function (string $plan, string $titulo) {
    config(['services.discord.ventas_webhook' => 'https://discord.test/api/webhooks/7/secreto-del-webhook']);
    Mail::fake();
    \Illuminate\Support\Facades\Http::fake(['discord.test/*' => \Illuminate\Support\Facades\Http::response(null, 204)]);

    $this->postJson('/api/presupuesto', ['plan' => $plan, 'mensaje' => "Necesito 300 jugadores.\n@everyone y un modpack."], $this->h)->assertOk();

    $avisos = \Illuminate\Support\Facades\Http::recorded(fn ($r) => str_starts_with($r->url(), 'https://discord.test/'))->values();
    expect($avisos)->toHaveCount(1);
    $texto = $avisos[0][0]['content'];
    expect($texto)->toContain('Pedido de presupuesto** · '.$titulo)->toContain('PS-'.str_pad((string) $this->c->id, 6, '0', STR_PAD_LEFT))
        ->toContain('**Ticket:** #'.MensajeTicket::sole()->ticket_id)->toContain("> Necesito 300 jugadores.\n> @everyone y un modpack.")
        ->not->toContain('pres@gmail.com') // el correo del cliente no va al canal
        ->and($avisos[0][0]['allowed_mentions'])->toBe(['parse' => []]); // el @everyone del cliente no menciona a nadie
    Mail::assertSent(PresupuestoMail::class, 1); // el correo sigue saliendo
})->with([['ghost-warrior', 'Ghost Warrior'], ['enterprise', 'Enterprise']]);

it('si Discord falla el pedido de presupuesto igual queda en el ticket, sale el correo y el error se registra sin la URL', function () {
    config(['services.discord.ventas_webhook' => 'https://discord.test/api/webhooks/7/secreto-del-webhook']);
    Mail::fake();
    Log::spy();
    \Illuminate\Support\Facades\Http::fake(['discord.test/*' => \Illuminate\Support\Facades\Http::response(['message' => 'Unknown Webhook'], 404)]);

    $this->postJson('/api/presupuesto', ['plan' => 'enterprise', 'mensaje' => 'Quiero una red de servidores.'], $this->h)->assertOk();

    expect(MensajeTicket::count())->toBe(1);
    Mail::assertSent(PresupuestoMail::class, 1);
    Log::shouldHaveReceived('warning')->with('No se pudo enviar el aviso de presupuesto a Discord',
        Mockery::on(fn ($c) => $c['status'] === 404 && ! str_contains(json_encode($c), 'secreto-del-webhook')))->once();
});

it('el correo real de presupuesto responde solo al cliente, sin la dirección general de soporte', function () {
    config(['mail.default' => 'array', 'mail.reply_to' => ['address' => 'soporte-general@proservers.test', 'name' => 'Soporte']]);
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstances();

    $this->postJson('/api/presupuesto', ['plan' => 'ghost-warrior', 'mensaje' => 'Necesito 128 GB de RAM.'], $this->h)->assertOk();

    $enviados = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($enviados)->toHaveCount(1);
    $correo = $enviados[0]->getOriginalMessage();
    expect(array_map(fn ($a) => $a->getAddress(), $correo->getReplyTo()))->toBe(['pres@gmail.com'])
        ->and(array_map(fn ($a) => $a->getAddress(), $correo->getTo()))->toBe(['ventas@proservers.test'])
        ->and($correo->getSubject())->toBe('Pedido de presupuesto · Ghost Warrior · PS-'.str_pad((string) $this->c->id, 6, '0', STR_PAD_LEFT));
});
