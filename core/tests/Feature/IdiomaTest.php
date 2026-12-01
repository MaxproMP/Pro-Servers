<?php

use App\Mail\PaymentReceiptMail;
use App\Mail\RecoveryMail;
use App\Mail\Recuperacion2faMail;
use App\Mail\SecurityAlertMail;
use App\Mail\VerifyEmailMail;
use App\Mail\VinculacionCodigoMail;
use App\Mail\WelcomeMail;
use App\Models\Cliente;
use App\Services\AuditLogService;
use App\Support\CorreoFormato;
use App\Support\Idioma;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldIgnoreMissing();
});

it('traduce por texto en español, con reemplazos y sin caer en inglés por accidente', function () {
    expect(Idioma::t('Tu plan', [], 'es'))->toBe('Tu plan')
        ->and(Idioma::t('Tu plan', [], 'en'))->toBe('Your plan')
        ->and(Idioma::t('Tu plan', [], 'zh'))->toBe('您的套餐')
        ->and(Idioma::t('¡Hola, :nombre! 👋', [':nombre' => 'Ana'], 'en'))->toBe('Hi, Ana! 👋')
        ->and(Idioma::t('Texto que no existe', [], 'en'))->toBe('Texto que no existe')
        ->and(Idioma::valido('zh-CN'))->toBe('zh')->and(Idioma::valido('fr'))->toBeNull();
    // El idioma por defecto del producto es español, aunque APP_LOCALE diga otra cosa.
    expect(Idioma::actual())->toBe('es')->and(app()->getLocale())->toBe('es');
});

it('escapa los valores en h() y deja pasar solo el HTML propio', function () {
    expect(Idioma::h('Tu plan :x', [':x' => '<b>x</b>'], [], 'es'))->toBe('Tu plan &lt;b&gt;x&lt;/b&gt;')
        ->and(Idioma::h('Tu plan :x', [], [':x' => '<b>x</b>'], 'es'))->toBe('Tu plan <b>x</b>');
});

it('todos los textos de lang/en.json y lang/zh.json conservan los mismos :marcadores que el español', function () {
    foreach (['en', 'zh'] as $l) {
        $t = json_decode(file_get_contents(lang_path("$l.json")), true);
        expect($t)->not->toBeEmpty();
        foreach ($t as $es => $tr) {
            preg_match_all('/:[a-z]+/', $es, $a);
            preg_match_all('/:[a-z]+/', $tr, $b);
            expect(array_unique($b[0]))->toEqualCanonicalizing(array_unique($a[0]), "$l · $es");
        }
    }
});

dataset('correos', [
    'bienvenida' => [fn () => new WelcomeMail('Ana', 'Oro'), ['¡Bienvenido a Professional Servers!', 'Welcome to Professional Servers!', '欢迎使用 Professional Servers！']],
    'verificar' => [fn () => new VerifyEmailMail('Ana', 'https://x.test/v', null, null, null), ['Verificá tu correo en Professional Servers', 'Verify your email on Professional Servers', '请验证您在 Professional Servers 的邮箱']],
    'aviso' => [fn () => new SecurityAlertMail('Ana', 'nuevo_dispositivo', '01/01/2027 10:00', '1.2.x.x', 'Chrome en Linux'), ['Aviso de seguridad de tu cuenta · Professional Servers', 'Security notice for your account · Professional Servers', '账户安全提醒 · Professional Servers']],
    'discord' => [fn () => new VinculacionCodigoMail('Ana', '123456'), ['Tu código para vincular Discord · Professional Servers', 'Your code to link Discord · Professional Servers', '关联 Discord 的验证码 · Professional Servers']],
    'recuperacion2fa' => [fn () => new Recuperacion2faMail('Ana', 'https://x.test/r', 30, true), ['ProServers: enlace para recuperar tu verificación en dos pasos', 'ProServers: link to recover your two-step verification', 'ProServers：恢复两步验证的链接']],
    'soporte' => [fn () => new RecoveryMail('Ana', 'reset', 'https://x.test/index.html', 'https://x.test/reset'), ['ProServers: soporte restableció el acceso a tu cuenta', 'ProServers: support has restored access to your account', 'ProServers：支持团队已恢复您的账户访问']],
    'comprobante' => [fn () => new PaymentReceiptMail('Ana', '#PS-000123', '1 de enero', 'Card', 'Plan Oro', '$15.00 USD', '4242', '1 month', ['8 GB of RAM']), ['Comprobante de pago #PS-000123 · Professional Servers', 'Payment receipt #PS-000123 · Professional Servers', '付款收据 #PS-000123 · Professional Servers']],
]);

it('cada correo sale en el idioma de la cuenta: asunto y cuerpo', function (Closure $armar, array $asuntos) {
    [$es, $en, $zh] = $asuntos;
    $m = $armar();
    expect($m->envelope()->subject)->toBe($es);
    $en_ = $armar()->locale('en');
    $zh_ = $armar()->locale('zh');
    expect($en_->envelope()->subject)->toBe($en)->and($zh_->envelope()->subject)->toBe($zh);

    $htmlEs = $armar()->locale('es')->render();
    $htmlEn = $en_->render();
    $htmlZh = $zh_->render();
    expect($htmlEs)->toContain('lang="es"')->toContain('Atentamente')->not->toContain('Kind regards');
    expect($htmlEn)->toContain('lang="en"')->toContain('Kind regards')->not->toContain('Atentamente')->not->toContain('Si no fuiste vos');
    expect($htmlZh)->toContain('lang="zh"')->toContain('此致')->not->toContain('Atentamente')->not->toContain('Si no fuiste vos');
    // Ninguna frase en español debe sobrevivir en la versión en inglés (salvo nombres propios de plan y datos).
    expect($htmlEn)->not->toMatch('/¡Hola|Verificá|Abrí un ticket|respondé|copiá|Restablecer|Recuperá|escribí/u');
})->with('correos');

it('el comprobante en inglés traduce las etiquetas y conserva datos y montos', function () {
    $html = (new PaymentReceiptMail('Ana', '#PS-000123', 'January 1, 2027', 'Card', 'Plan Oro', '$15.00 USD', '4242', '1 month', ['8 GB of RAM']))->locale('en')->render();
    expect($html)->toContain('PURCHASE INVOICE')->toContain('Invoice no.')->toContain('TOTAL PAID')->toContain('Billed to the card ending in **** 4242')
        ->toContain('$15.00 USD')->toContain('Plan Oro')->not->toContain('FACTURA')->not->toContain('TOTAL PAGADO');
});

it('la fecha y el dispositivo de los correos siguen el idioma', function () {
    $f = new DateTimeImmutable('2027-03-05 14:30:00', new DateTimeZone('UTC'));
    expect(Idioma::con('es', fn () => CorreoFormato::fecha($f)))->toContain('marzo de 2027')->toContain('hora de Argentina')
        ->and(Idioma::con('en', fn () => CorreoFormato::fecha($f)))->toContain('March 5, 2027')->toContain('Argentina time')
        ->and(Idioma::con('zh', fn () => CorreoFormato::fecha($f)))->toContain('2027年3月5日')->toContain('阿根廷时间')
        ->and(Idioma::con('en', fn () => CorreoFormato::dispositivo('Mozilla/5.0 (X11; Linux x86_64) Chrome/130')))->toBe('Chrome on Linux');
});

it('X-Lang fija el idioma de la respuesta y la cuenta lo recuerda; sin cabecera queda en español', function () {
    $h = tokenFirebase('uid-idioma', 'idioma@gmail.com');
    $this->postJson('/api/login', [], $h)->assertOk();
    expect(Cliente::where('firebase_uid', 'uid-idioma')->value('idioma'))->toBeNull();

    $this->postJson('/api/login', [], $h + ['X-Lang' => 'en'])->assertOk();
    expect(Cliente::where('firebase_uid', 'uid-idioma')->value('idioma'))->toBe('en');

    $this->postJson('/api/login', [], $h + ['X-Lang' => 'zh-CN'])->assertOk();
    expect(Cliente::where('firebase_uid', 'uid-idioma')->value('idioma'))->toBe('zh');

    // Un valor inválido no cambia nada.
    $this->postJson('/api/login', [], $h + ['X-Lang' => 'klingon'])->assertOk();
    expect(Cliente::where('firebase_uid', 'uid-idioma')->value('idioma'))->toBe('zh');
});

it('la factura PDF traduce etiquetas, medio y estado', function () {
    $pago = new \App\Models\Pago(['monto' => 15, 'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta', 'estado' => 'completado']);
    $render = fn (string $l) => Idioma::con($l, fn () => view('pdf.invoice', ['pago' => $pago])->render());

    expect($render('es'))->toContain('Importe total')->toContain('Comprobante de pago')->toContain('COMPLETADO')->toContain('Tarjeta');
    expect($render('en'))->toContain('Total amount')->toContain('Payment receipt')->toContain('COMPLETED')->toContain('Card')->not->toContain('Importe total');
});

it('el comprobante en inglés y chino traduce "Tu plan incluye" y el texto de créditos, tipo de cambio y total en ARS', function () {
    $plan = fn (string $l) => (new PaymentReceiptMail('Ana', '#PS-000123', '1', 'Card', 'Plan Oro', '$15.00 USD', null, '1 month', ['8 GB of RAM'],
        precioArs: 'ARS 15,000.00', tasaArs: '1,000.00', fechaTasa: 'Nov 29, 2026'))->locale($l)->render();
    $cred = fn (string $l) => (new PaymentReceiptMail('Ana', '#PS-000124', '1', 'Card', 'x', '$9.00 USD', incluye: ['x'], creditos: true, cantidad: '500',
        nota: 'n'))->locale($l)->render();

    expect($plan('en'))->toContain('📦 Your plan includes (active):')->toContain('TOTAL IN ARS')->toContain('Exchange rate applied: 1 USD = 1,000.00 ARS (Nov 29, 2026)')
        ->not->toContain('Tu plan incluye')->not->toContain('Tipo de cambio')
        ->and($plan('zh'))->toContain('📦 您的套餐包含（已生效）：')->toContain('阿根廷比索合计')->not->toContain('Tu plan incluye')
        ->and($cred('en'))->toContain('📦 Your purchase includes:')->not->toContain('Tu compra incluye')->not->toContain('Minecraft server hosting')
        ->and($cred('zh'))->toContain('📦 您的购买包含：');
    expect(Idioma::con('en', fn () => [Idioma::t('Créditos extra de Mine AI · :n consultas', [':n' => '500']), Idioma::t('Vencen el :fecha (fin del período de tu plan)', [':fecha' => 'x']),
        Idioma::t('Los créditos extra se usan cuando se agota el cupo mensual del plan. Vencen al terminar el período, aunque cancelés.')]))
        ->toBe(['Extra Mine AI credits · 500 queries', "Expire on x (end of your plan's period)", "Extra credits are used once your plan's monthly allowance runs out. They expire at the end of the period, even if you cancel."]);
});
