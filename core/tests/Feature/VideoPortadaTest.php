<?php

use App\Models\Cliente;
use App\Models\ConfiguracionSitio;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
    Cache::flush();
});

it('extrae el ID de cualquier formato de enlace de YouTube y rechaza hosts ajenos', function (?string $entrada, ?string $esperado) {
    expect(ConfiguracionSitio::idYoutube($entrada))->toBe($esperado);
})->with([
    ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=10', 'dQw4w9WgXcQ'],
    ['https://youtu.be/dQw4w9WgXcQ?si=abc', 'dQw4w9WgXcQ'],
    ['https://www.youtube.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://www.youtube.com/shorts/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['youtu.be/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://evil.com/watch?v=dQw4w9WgXcQ', null],
    ['https://www.youtube.com.evil.com/watch?v=dQw4w9WgXcQ', null],
    ['javascript:alert(1)', null],
    ['https://www.youtube.com/watch?v=corto', null],
    ['', null],
    [null, null],
]);

it('la portada lee el video guardado desde el endpoint público y sin fila usa el default local', function () {
    $this->getJson('/api/settings/video')->assertOk()->assertJsonPath('video_id', null)->assertJsonPath('embed', null);

    ConfiguracionSitio::create(['clave' => ConfiguracionSitio::VIDEO_PORTADA, 'valor' => 'dQw4w9WgXcQ']);
    Cache::forget('sitio:video:v1');
    $this->getJson('/api/settings/video')->assertOk()->assertJsonPath('video_id', 'dQw4w9WgXcQ')
        ->assertJsonPath('embed', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1&mute=1&loop=1&playlist=dQw4w9WgXcQ&controls=0&playsinline=1&modestbranding=1&rel=0&disablekb=1');
});

it('el staff guarda el video, la caché se invalida y un enlace inválido no se guarda', function () {
    $h = tokenFirebase('uid-admin', 'admin@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    Cliente::where('firebase_uid', 'uid-admin')->update(['role' => 'admin']);

    $this->getJson('/api/settings/video')->assertJsonPath('video_id', null); // queda cacheado en vacío
    $this->putJson('/api/admin/settings/video', ['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'], $h)->assertOk()->assertJsonPath('video_id', 'dQw4w9WgXcQ');
    $this->getJson('/api/settings/video')->assertJsonPath('video_id', 'dQw4w9WgXcQ');

    $this->putJson('/api/admin/settings/video', ['url' => 'https://evil.com/x'], $h)->assertStatus(422);
    expect(ConfiguracionSitio::valor(ConfiguracionSitio::VIDEO_PORTADA))->toBe('dQw4w9WgXcQ');

    $this->putJson('/api/admin/settings/video', ['url' => ''], $h)->assertOk()->assertJsonPath('video_id', null);
});

it('solo ceo y admin pueden cambiar el video: soporte y clientes reciben 403', function () {
    $this->postJson('/api/login', [], tokenFirebase('uid-cli', 'cli@gmail.com'))->assertOk();
    $this->putJson('/api/admin/settings/video', ['url' => 'dQw4w9WgXcQ'], tokenFirebase('uid-cli', 'cli@gmail.com'))->assertForbidden();

    $hs = tokenFirebase('uid-sop', 'sop@gmail.com');
    $this->postJson('/api/login', [], $hs)->assertOk();
    Cliente::where('firebase_uid', 'uid-sop')->update(['role' => 'soporte']);
    $this->putJson('/api/admin/settings/video', ['url' => 'dQw4w9WgXcQ'], $hs)->assertForbidden();
    expect(ConfiguracionSitio::valor(ConfiguracionSitio::VIDEO_PORTADA))->toBeNull();
});
