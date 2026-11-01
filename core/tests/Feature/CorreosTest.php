<?php

use App\Mail\PaymentReceiptMail;
use App\Mail\VinculacionCodigoMail;
use App\Mail\RecoveryMail;
use App\Mail\SecurityAlertMail;
use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeMail;
use App\Support\CorreoFormato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Kreait\Laravel\Firebase\Facades\Firebase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(\App\Services\AuditLogService::class)->shouldIgnoreMissing();
});

function mockFirebaseLink(string $enlace): void
{
    $base = Firebase::getFacadeRoot();
    $auth = Mockery::mock($base->auth());
    $auth->shouldReceive('getEmailVerificationLink')->andReturn($enlace);
    Firebase::swap(new class($auth, $base->auth()) {
        public function __construct(private object $mock, private object $real) {}
        public function auth(): object { return $this; }
        public function verifyIdToken(string $jwt): object { return $this->real->verifyIdToken($jwt); }
        public function getEmailVerificationLink(string $e, $s = null, $l = null): string { return $this->mock->getEmailVerificationLink($e, $s, $l); }
    });
}

it('envía el correo de verificación propio a una cuenta sin verificar', function () {
    Mail::fake();
    $h = tokenFirebase('uid-v', 'nuevo@test.com', false);
    mockFirebaseLink('https://firebase.test/verificar');

    $this->postJson('/api/email/verification', [], $h)->assertOk()->assertJson(['success' => true]);

    Mail::assertSent(VerifyEmailMail::class, fn ($m) => $m->hasTo('nuevo@test.com') && $m->enlace === 'https://firebase.test/verificar');
});

it('no reenvía si el correo ya está verificado', function () {
    Mail::fake();
    $this->postJson('/api/email/verification', [], tokenFirebase('uid-ok', 'ok@test.com', true))
        ->assertOk()->assertJson(['ya_verificado' => true]);
    Mail::assertNothingSent();
});

it('exige un token de Firebase', function () {
    $this->postJson('/api/email/verification')->assertStatus(401);
});

it('enmascara la IP y resume el dispositivo', function () {
    expect(CorreoFormato::ip('190.12.45.67'))->toBe('190.12.x.x')
        ->and(CorreoFormato::ip('2800:af:1:2::3'))->toBe('2800:af:x:x')
        ->and(CorreoFormato::ip(null))->toBe('—')
        ->and(CorreoFormato::dispositivo('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0 Safari/537.36'))->toBe('Chrome en Windows');
});

it('todas las plantillas renderizan con el diseño y sin palabras de infraestructura', function () {
    $f = CorreoFormato::fecha();
    $mails = [
        new VerifyEmailMail('Ana', 'https://x.test/v', $f, '1.2.x.x', 'Chrome en Windows'),
        new WelcomeMail('Ana', 'Oro'),
        new RecoveryMail('ana', 'reset_password', 'https://x.test/login', 'https://x.test/reset'),
        new \App\Mail\Recuperacion2faMail('Ana', 'https://x.test/index.html#recuperar2fa=abc', 30),
        new \App\Mail\Recuperacion2faMail('Ana', 'https://x.test/index.html#recuperar2fa=abc', 30, true),
        new PaymentReceiptMail('Ana', '#PS-1', $f, 'Tarjeta', 'Plan Oro', '$15.00 USD', '4242', '1 mes', ['32 GB de RAM']),
        new SecurityAlertMail('Ana', 'nuevo_dispositivo', $f, '1.2.x.x', 'Chrome en Windows'),
        new SecurityAlertMail('Ana', '2fa_desactivado', $f),
        new VinculacionCodigoMail('Ana', '123456'),
    ];
    foreach ($mails as $m) {
        $html = $m->render();
        expect($html)->toContain('#0b1013')->toContain('rgba(6,8,7,0.82)')->toContain('fondo-deepslate-16x9.jpg')->toContain('v:background')->toContain('max-width:600px')
            ->toContain('Si no fuiste vos, respondé este correo de inmediato.')
            ->toContain('PROFESSIONAL SERVERS V1.0 | BY @MAXPRO')
            ->toContain('El equipo de Professional Servers')
            ->not->toMatch('/docker|azure|contenedor/i');
    }
});
