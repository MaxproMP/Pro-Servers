<?php

use App\Mail\VinculacionCodigoMail;
use App\Models\Cliente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.daemon.secret' => 'secreto-del-demonio']);
    Mail::fake();
});

it('rechaza al que no manda el secreto del demonio', function () {
    $this->postJson('/api/internal/bot/codigo-vinculacion', ['email' => 'a@b.com', 'codigo' => '123456'])->assertStatus(403);
    $this->postJson('/api/internal/bot/codigo-vinculacion', ['email' => 'a@b.com', 'codigo' => '123456'], ['x-daemon-secret' => 'otro'])->assertStatus(403);
    Mail::assertNothingSent();
});

it('envía el código al correo registrado y responde igual si el correo no existe', function () {
    $this->postJson('/api/login', [], tokenFirebase('uid-disc', 'disc@gmail.com'))->assertOk();
    $h = ['x-daemon-secret' => 'secreto-del-demonio'];

    $this->postJson('/api/internal/bot/codigo-vinculacion', ['email' => 'disc@gmail.com', 'codigo' => '654321'], $h)->assertOk()->assertJson(['status' => 'ok']);
    Mail::assertSent(VinculacionCodigoMail::class, fn ($m) => $m->hasTo('disc@gmail.com') && $m->codigo === '654321');

    Mail::fake();
    $this->postJson('/api/internal/bot/codigo-vinculacion', ['email' => 'nadie@gmail.com', 'codigo' => '111111'], $h)->assertOk()->assertJson(['status' => 'ok']);
    Mail::assertNothingSent();
    $this->postJson('/api/internal/bot/codigo-vinculacion', ['email' => 'disc@gmail.com', 'codigo' => 'abc'], $h)->assertStatus(422);
});

it('resuelve el uid del dueño por discord_id y rechaza lo no vinculado, congelado o sin secreto', function () {
    $this->postJson('/api/login', [], tokenFirebase('uid-dueno', 'dueno@gmail.com'))->assertOk();
    $c = Cliente::where('email', 'dueno@gmail.com')->firstOrFail();
    $c->forceFill(['discord_id' => '123456789012345678'])->save();
    $h = ['x-daemon-secret' => 'secreto-del-demonio'];
    $url = '/api/internal/bot/resolver-dueno';

    $this->postJson($url, ['discord_id' => '123456789012345678'], $h)->assertOk()->assertExactJson(['uid' => 'uid-dueno']);
    $this->postJson($url, ['discord_id' => '123456789012345678'])->assertStatus(403);
    $this->postJson($url, ['discord_id' => '123456789012345678'], ['x-daemon-secret' => 'otro'])->assertStatus(403);
    $this->postJson($url, ['discord_id' => '999999999999999999'], $h)->assertStatus(403);
    $this->postJson($url, ['discord_id' => 'abc'], $h)->assertStatus(422);

    $c->forceFill(['estado' => 'congelado'])->save();
    $this->postJson($url, ['discord_id' => '123456789012345678'], $h)->assertStatus(403);
});
