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

it('extrae el ID solo de los formatos permitidos y rechaza cualquier otro dominio o formato', function (?string $entrada, ?string $esperado) {
    expect(ConfiguracionSitio::idYoutube($entrada))->toBe($esperado);
})->with([
    // válidos
    ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=10', 'dQw4w9WgXcQ'],
    ['https://youtu.be/dQw4w9WgXcQ?si=abc', 'dQw4w9WgXcQ'],
    ['youtu.be/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://www.youtube.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', 'dQw4w9WgXcQ'],
    // inválidos: formato
    ['https://www.youtube.com/shorts/dQw4w9WgXcQ', null],
    ['https://www.youtube.com/live/dQw4w9WgXcQ', null],
    ['https://www.youtube.com/playlist?list=PL1234567890A', null],
    ['https://www.youtube.com/watch?v=corto', null],
    ['https://www.youtube.com/watch', null],
    ['https://www.youtube.com/embed/dQw4w9WgXcQ/extra', null],
    ['dQw4w9WgXcQ', null],
    // inválidos: dominio
    ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', null],
    ['https://evil.com/watch?v=dQw4w9WgXcQ', null],
    ['https://www.youtube.com.evil.com/watch?v=dQw4w9WgXcQ', null],
    ['https://youtu.be.evil.com/dQw4w9WgXcQ', null],
    ['ftp://www.youtube.com/watch?v=dQw4w9WgXcQ', null],
    ['javascript:alert(1)', null],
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

it('el endpoint público vacío devuelve null sin error y no expone datos de admin ni la clave guardada', function () {
    $r = $this->getJson('/api/settings/video')->assertOk();
    expect($r->json())->toBe(['success' => true, 'video_id' => null, 'embed' => null]);

    ConfiguracionSitio::create(['clave' => ConfiguracionSitio::VIDEO_PORTADA, 'valor' => 'dQw4w9WgXcQ']);
    \Illuminate\Support\Facades\Cache::forget('sitio:video:v1');
    $json = $this->getJson('/api/settings/video')->assertOk()->json();
    expect(array_keys($json))->toBe(['success', 'video_id', 'embed'])
        ->and(json_encode($json))->not->toContain('video_portada_url')->not->toContain('admin')->not->toContain('actor');
});

it('un enlace inválido en el panel devuelve 422 con un mensaje claro y no guarda nada', function () {
    $h = tokenFirebase('uid-admin2', 'admin2@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    Cliente::where('firebase_uid', 'uid-admin2')->update(['role' => 'admin']);

    foreach (['https://evil.com/watch?v=dQw4w9WgXcQ', 'https://www.youtube.com/shorts/dQw4w9WgXcQ', 'dQw4w9WgXcQ'] as $malo) {
        $this->putJson('/api/admin/settings/video', ['url' => $malo], $h)->assertStatus(422)
            ->assertJsonPath('success', false)->assertJsonPath('error', fn ($m) => str_contains($m, 'youtube.com/watch?v=') && str_contains($m, 'youtu.be/'));
    }
    expect(ConfiguracionSitio::valor(ConfiguracionSitio::VIDEO_PORTADA))->toBeNull();
});

it('guardar y leer la clave: se guarda solo el ID y queda disponible para el público', function () {
    $h = tokenFirebase('uid-admin3', 'admin3@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    Cliente::where('firebase_uid', 'uid-admin3')->update(['role' => 'admin']);

    $this->putJson('/api/admin/settings/video', ['url' => 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'], $h)->assertOk()->assertJsonPath('video_id', 'dQw4w9WgXcQ');
    expect(ConfiguracionSitio::valor(ConfiguracionSitio::VIDEO_PORTADA))->toBe('dQw4w9WgXcQ');
    $this->getJson('/api/settings/video')->assertJsonPath('video_id', 'dQw4w9WgXcQ');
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
    $this->putJson('/api/admin/settings/video', ['url' => 'https://youtu.be/dQw4w9WgXcQ'], tokenFirebase('uid-cli', 'cli@gmail.com'))->assertForbidden();

    $hs = tokenFirebase('uid-sop', 'sop@gmail.com');
    $this->postJson('/api/login', [], $hs)->assertOk();
    Cliente::where('firebase_uid', 'uid-sop')->update(['role' => 'soporte']);
    $this->putJson('/api/admin/settings/video', ['url' => 'https://youtu.be/dQw4w9WgXcQ'], $hs)->assertForbidden();
    expect(ConfiguracionSitio::valor(ConfiguracionSitio::VIDEO_PORTADA))->toBeNull();
});
