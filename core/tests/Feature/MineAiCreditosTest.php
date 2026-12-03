<?php

use App\Http\Controllers\Api\MineAiController;
use App\Models\AccesoCompartido;
use App\Models\Cliente;
use App\Models\ConsultaMineai;
use App\Models\CreditoExtra;
use App\Models\CreditoMineai;
use App\Models\Pago;
use App\Models\Plan;
use App\Models\Suscripcion;
use App\Models\TicketSoporte;
use App\Services\AuditLogService;
use App\Services\CreditosMineAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const MA_SRV = 'srv-ia';
const MA_VISTA = '00000000-0000-4000-8000-000000000001'; // la vista previa que confirmó el administrador

beforeEach(function () {
    $this->mock(AuditLogService::class)->shouldReceive('record')->andReturn(new \App\Models\AuditEvent());
    config(['services.daemon.secret' => 'secreto-daemon', 'services.mineai.token' => 'token-interno', 'services.mineai.url' => 'http://mineai:8000']);
    Cache::flush();
    // Servicio Python simulado: $this->ia decide la respuesta ('ok', 'caido', 'error'). El demonio devuelve el log.
    $this->ia = 'ok';
    $this->log = "[12:00:00] [Server thread/ERROR]: mod roto\n";
    $this->vistaVencida = false;
    $ia = &$this->ia;
    $log = &$this->log;
    $vencida = &$this->vistaVencida;
    Http::fake(function (HttpRequest $r) use (&$ia, &$log, &$vencida) {
        $ruta = parse_url($r->url(), PHP_URL_PATH);
        if ($ruta === '/api/admin/server-log') {
            if (isset($r['vista']) && $vencida) {
                return Http::response(['error' => 'vista_vencida', 'message' => 'La vista previa venció.'], 410);
            }

            return Http::response(['success' => true, 'log' => $log] + (isset($r['vista']) ? [] : ['vista' => MA_VISTA, 'reemplazos' => ['jugadores' => 2, 'ips' => 1]]));
        }
        if ($ruta === '/consultar') {
            return match ($ia) {
                'caido' => throw new ConnectionException('Connection refused'),
                'error' => Http::response(['detail' => 'Groq rechazó la consulta.'], 502),
                default => Http::response(['respuesta' => '{"mensaje":"Falta una dependencia","paso_a_paso":["Instalá X"]}',
                    'tokens_entrada' => 1834, 'tokens_salida' => 92, 'proveedor' => 'groq', 'modelo' => 'openai/gpt-oss-120b', 'log_recortado' => false]),
            };
        }

        return Http::response(['success' => true]);
    });
    $this->h = tokenFirebase('uid-ia', 'ia@gmail.com');
    $this->postJson('/api/login', [], $this->h)->assertOk();
    $this->c = Cliente::where('firebase_uid', 'uid-ia')->firstOrFail();
    Cache::put('srv:dueno:'.MA_SRV, 'uid-ia', 600); // el demonio dice que uid-ia es el dueño
});

function maPlan(Cliente $c, string $plan, array $extra = []): Suscripcion
{
    return Suscripcion::create($extra + ['cliente_id' => $c->id, 'plan_id' => Plan::where('nombre', $plan)->value('id'), 'estado' => 'activa',
        'ciclo_meses' => 1, 'fecha_inicio' => now(), 'fecha_vencimiento' => now()->addYear()]);
}

/** Lote extra como lo deja una compra acreditada: vence al terminar el período de la suscripción vigente. */
function maExtra(Cliente $c, int $n): CreditoExtra
{
    $sub = Suscripcion::where('cliente_id', $c->id)->latest('id')->firstOrFail();
    $pago = Pago::create(['suscripcion_id' => $sub->id, 'concepto' => 'creditos', 'creditos' => $n, 'monto' => 2, 'monto_ars' => 2000,
        'pasarela_pago' => 'mercadopago', 'medio_pago' => 'no_definido', 'transaccion_id' => 'CRE-'.uniqid(), 'estado' => 'completado']);
    app(CreditosMineAi::class)->acreditarExtra($pago);

    return CreditoExtra::where('pago_id', $pago->id)->sole();
}

function maConsultar(array $h)
{
    return test()->postJson('/api/server/mine-ai', ['serverId' => MA_SRV, 'lang' => 'es', 'vista' => MA_VISTA], $h);
}

function maSaldo(Cliente $c): array
{
    return app(CreditosMineAi::class)->saldo($c);
}

function maIaLlamadas(): int
{
    return Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/consultar')->count();
}

// ---------- Descuento ----------

it('cada consulta descuenta 1 crédito del cupo antes de llamar a la IA y registra tokens y proveedor', function () {
    maPlan($this->c, 'redstone');

    maConsultar($this->h)->assertOk()
        ->assertJsonPath('analysis.mensaje', 'Falta una dependencia')
        ->assertJsonPath('saldo.cupo_mensual', 100)->assertJsonPath('saldo.usadas_mes', 1)->assertJsonPath('saldo.disponibles', 99);

    Http::assertSent(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/consultar'
        && $r->hasHeader('X-Internal-Token', 'token-interno') && $r['max_tokens_entrada'] === 100000 && str_contains($r['log'], 'mod roto'));
    $q = ConsultaMineai::sole();
    expect([$q->cliente_id, $q->servidor_id, $q->origen, $q->estado, $q->proveedor, $q->modelo, $q->tokens_entrada, $q->tokens_salida])
        ->toBe([$this->c->id, MA_SRV, 'cupo', 'completada', 'groq', 'openai/gpt-oss-120b', 1834, 92]);
});

it('cuando se termina el cupo se usan los créditos extra', function () {
    maPlan($this->c, 'redstone');
    $lote = maExtra($this->c, 2);
    $s = app(CreditosMineAi::class);
    for ($i = 0; $i < 100; $i++) {
        expect($s->reservar($this->c)['origen'])->toBe('cupo');
    }
    expect($s->reservar($this->c))->toBe(['origen' => 'extra', 'lote' => $lote->id])
        ->and($s->reservar($this->c)['origen'])->toBe('extra')->and($s->reservar($this->c))->toBeNull();
    expect(maSaldo($this->c))->toMatchArray(['cupo_restante' => 0, 'extra' => 0, 'disponibles' => 0]);
});

// ---------- Vista previa: qué se manda a Mine AI ----------

it('la vista previa devuelve el log que se va a enviar (ya anonimizado por el demonio) sin gastar créditos ni llamar a la IA', function () {
    maPlan($this->c, 'redstone');

    $this->postJson('/api/server/mine-ai/vista-previa', ['serverId' => MA_SRV], $this->h)->assertOk()
        ->assertJson(['success' => true, 'vista' => MA_VISTA, 'reemplazos' => ['jugadores' => 2, 'ips' => 1]])
        ->assertJsonPath('log', $this->log);
    expect(maIaLlamadas())->toBe(0)->and(maSaldo($this->c)['usadas_mes'])->toBe(0);
});

it('la consulta exige la vista previa confirmada y le pide al demonio exactamente esa vista', function () {
    maPlan($this->c, 'redstone');

    $this->postJson('/api/server/mine-ai', ['serverId' => MA_SRV], $this->h)->assertStatus(422)->assertJsonValidationErrors('vista');
    expect(maIaLlamadas())->toBe(0)->and(maSaldo($this->c)['usadas_mes'])->toBe(0);

    maConsultar($this->h)->assertOk();
    Http::assertSent(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/api/admin/server-log' && $r['vista'] === MA_VISTA);
});

it('si la vista previa venció no se llama a la IA y el crédito se devuelve', function () {
    maPlan($this->c, 'redstone');
    $this->vistaVencida = true;

    maConsultar($this->h)->assertStatus(410)->assertJsonPath('codigo', 'vista_vencida');
    expect(maIaLlamadas())->toBe(0)->and(maSaldo($this->c)['usadas_mes'])->toBe(0);
});

// ---------- Sin saldo ----------

it('sin saldo responde "sin créditos", ofrece paquetes y no llama ni al demonio ni a la IA', function () {
    maPlan($this->c, 'redstone');
    CreditoMineai::create(['cliente_id' => $this->c->id, 'periodo_desde' => now(), 'cupo_usado' => 100]);
    // periodo_desde = el inicio del período en curso (misma suscripción, mismo segundo): el cupo está agotado.
    CreditoMineai::where('cliente_id', $this->c->id)->update(['periodo_desde' => Suscripcion::sole()->fecha_inicio]);

    maConsultar($this->h)->assertStatus(402)
        ->assertJson(['success' => false, 'codigo' => 'sin_creditos'])
        ->assertJsonPath('paquetes', [['consultas' => 100, 'precio_usd' => 2, 'precio_ars' => null], ['consultas' => 500, 'precio_usd' => 9, 'precio_ars' => null], ['consultas' => 1000, 'precio_usd' => 16, 'precio_ars' => null]]);
    Http::assertNotSent(fn (HttpRequest $r) => in_array(parse_url($r->url(), PHP_URL_PATH), ['/consultar', '/api/admin/server-log'], true));
    expect(ConsultaMineai::count())->toBe(0);
});

// ---------- Vencimiento de los extra ----------

it('los extra vencen al terminar el período del plan vigente (fecha guardada en la base) y el comando los pasa a vencidos', function () {
    $sub = maPlan($this->c, 'oro', ['fecha_vencimiento' => now()->addDays(10)]);
    $lote = maExtra($this->c, 3);
    expect($lote->vence_at->toIso8601String())->toBe($sub->fecha_vencimiento->toIso8601String());
    expect(maSaldo($this->c))->toMatchArray(['cupo_mensual' => 1500, 'extra' => 3, 'disponibles' => 1503,
        'extra_vence_at' => $sub->fecha_vencimiento->toIso8601String()]);

    // Renueva el plan (otro ciclo): el período del lote ya estaba fijado, no se estira.
    $sub->update(['fecha_vencimiento' => now()->addDays(40)]);
    $this->travel(11)->days();
    expect(maSaldo($this->c))->toMatchArray(['extra' => 0, 'extra_vence_at' => null]);
    CreditoMineai::create(['cliente_id' => $this->c->id, 'cupo_usado' => 1500, 'periodo_desde' => Suscripcion::sole()->fecha_inicio]);
    expect(app(CreditosMineAi::class)->reservar($this->c))->toBeNull(); // sin cupo y con el extra vencido

    $this->artisan('mineai:vencer-extras --dry-run')->expectsOutputToContain('SIMULACRO · Lotes vencidos: 1 · consultas vencidas: 3')->assertSuccessful();
    expect($lote->fresh()->restante)->toBe(3);
    $this->artisan('mineai:vencer-extras')->expectsOutputToContain('Lotes vencidos: 1 · consultas vencidas: 3')->assertSuccessful();
    expect([$lote->fresh()->restante, $lote->fresh()->vencidos])->toBe([0, 3]);
});

it('si la suscripción se cancela o vence, los extra vencen ese mismo día aunque su fecha sea posterior', function (string $estado) {
    $sub = maPlan($this->c, 'oro', ['fecha_vencimiento' => now()->addDays(20)]);
    $lote = maExtra($this->c, 5);
    maConsultar($this->h)->assertOk(); // usa el cupo, no el extra

    $sub->update(['estado' => $estado]);
    expect(maSaldo($this->c))->toMatchArray(['plan' => null, 'cupo_mensual' => 0, 'extra' => 0, 'disponibles' => 0]);
    expect(app(CreditosMineAi::class)->reservar($this->c))->toBeNull();

    $this->artisan('mineai:vencer-extras')->assertSuccessful();
    expect([$lote->fresh()->restante, $lote->fresh()->vencidos])->toBe([0, 5]);
    // Volver a contratar no revive los extra vencidos.
    maPlan($this->c, 'redstone');
    expect(maSaldo($this->c)['extra'])->toBe(0);
})->with(['cancelada', 'reembolsada']);

it('al cambiar de plan los extra conservan su fecha original y después vencen; el cupo pasa al plan nuevo', function () {
    $vieja = maPlan($this->c, 'redstone', ['fecha_vencimiento' => now()->addDays(10)]);
    $loteViejo = maExtra($this->c, 4);
    $s = app(CreditosMineAi::class);
    $s->reservar($this->c);

    // Cambio de plan una hora después: la suscripción nueva reemplaza a la anterior (como ActivadorPagos::activarSuscripcion).
    $this->travel(1)->hours();
    $nueva = maPlan($this->c, 'oro', ['fecha_vencimiento' => now()->addMonth()->addDays(10)]);
    $vieja->update(['estado' => 'reemplazada']);
    expect(maSaldo($this->c))->toMatchArray(['plan' => 'oro', 'cupo_mensual' => 1500, 'usadas_mes' => 0, 'extra' => 4,
        'extra_vence_at' => $vieja->fecha_vencimiento->toIso8601String()]);

    // Un paquete comprado con el plan nuevo vence con el período nuevo; se usa primero el que vence antes.
    $loteNuevo = maExtra($this->c, 2);
    expect($loteNuevo->vence_at->toIso8601String())->toBe($nueva->fecha_vencimiento->toIso8601String());
    CreditoMineai::where('cliente_id', $this->c->id)->update(['cupo_usado' => 1500, 'periodo_desde' => $nueva->fecha_inicio]);
    expect($s->reservar($this->c))->toBe(['origen' => 'extra', 'lote' => $loteViejo->id]);

    // Pasado el fin del período anterior, los extra viejos vencen y quedan los nuevos.
    $this->travel(11)->days();
    expect(maSaldo($this->c))->toMatchArray(['extra' => 2]);
    $this->artisan('mineai:vencer-extras')->assertSuccessful();
    expect([$loteViejo->fresh()->restante, $loteViejo->fresh()->vencidos, $loteNuevo->fresh()->restante])->toBe([0, 3, 2]);
});

// ---------- Concurrencia ----------

it('dos consultas al mismo tiempo nunca gastan más de lo que hay (descuento atómico)', function () {
    maPlan($this->c, 'redstone');
    maExtra($this->c, 5);
    $s = app(CreditosMineAi::class);
    $ok = 0;
    for ($i = 0; $i < 110; $i++) {
        $ok += $s->reservar($this->c) !== null ? 1 : 0;
    }
    expect($ok)->toBe(105); // 100 de cupo + 5 extra, ni una más
});

it('procesos en paralelo contra la misma base no gastan de más', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Sin pcntl no hay procesos en paralelo.');
    }
    // Base SQLite en archivo, compartida por varios procesos, con BEGIN IMMEDIATE (como el bloqueo de fila de SQL Server).
    $archivo = sys_get_temp_dir().'/creditos-'.getmypid().'.sqlite';
    @unlink($archivo);
    touch($archivo);
    config(['database.connections.paralelo' => ['driver' => 'sqlite', 'database' => $archivo, 'prefix' => '', 'foreign_key_constraints' => true,
        'busy_timeout' => 20000, 'journal_mode' => 'wal', 'synchronous' => null, 'transaction_mode' => 'IMMEDIATE']]);
    Artisan::call('migrate', ['--database' => 'paralelo', '--force' => true]);
    $p = DB::connection('paralelo');
    $planId = $p->table('planes')->where('nombre', 'redstone')->value('id');
    $clienteId = $p->table('clientes')->insertGetId(['firebase_uid' => 'uid-par', 'email' => 'par@test.com', 'username' => 'par', 'nombre' => 'par',
        'password' => 'x', 'role' => 'usuario', 'plan_activo' => 'redstone', 'created_at' => now(), 'updated_at' => now()]);
    $subId = $p->table('suscripciones')->insertGetId(['cliente_id' => $clienteId, 'plan_id' => $planId, 'estado' => 'activa', 'ciclo_meses' => 1,
        'fecha_inicio' => now(), 'fecha_vencimiento' => now()->addYear(), 'created_at' => now(), 'updated_at' => now()]);
    $pagoId = $p->table('pagos')->insertGetId(['suscripcion_id' => $subId, 'concepto' => 'creditos', 'creditos' => 7, 'monto' => 2, 'pasarela_pago' => 'mercadopago',
        'medio_pago' => 'no_definido', 'estado' => 'completado', 'created_at' => now(), 'updated_at' => now()]);
    $p->table('creditos_mineai')->insert(['cliente_id' => $clienteId, 'cupo_usado' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $p->table('creditos_extra')->insert(['cliente_id' => $clienteId, 'pago_id' => $pagoId, 'cantidad' => 7, 'restante' => 7, 'vence_at' => now()->addYear(),
        'created_at' => now(), 'updated_at' => now()]);
    $default = config('database.default');
    DB::disconnect('paralelo');

    $procesos = 6;
    $intentos = 30; // 180 intentos para 107 créditos (100 de cupo + 7 extra)
    $hijos = [];
    for ($i = 0; $i < $procesos; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $ok = 0;
            try {
                config(['database.default' => 'paralelo']);
                DB::purge('paralelo');
                $cliente = Cliente::findOrFail($clienteId);
                $svc = new CreditosMineAi();
                for ($k = 0; $k < $intentos; $k++) {
                    $ok += $svc->reservar($cliente) !== null ? 1 : 0;
                }
            } catch (\Throwable $e) {
                file_put_contents("$archivo.err.$i", $e->getMessage());
            }
            file_put_contents("$archivo.$i", (string) $ok);
            posix_kill(getmypid(), SIGKILL); // sin pasar por el apagado de PHPUnit
        }
        $hijos[] = $pid;
    }
    foreach ($hijos as $pid) {
        pcntl_waitpid($pid, $estado);
    }
    config(['database.default' => $default]);

    $errores = array_map('file_get_contents', glob("$archivo.err.*") ?: []);
    $total = array_sum(array_map(fn ($i) => (int) @file_get_contents("$archivo.$i"), range(0, $procesos - 1)));
    $fila = DB::connection('paralelo')->table('creditos_mineai')->where('cliente_id', $clienteId)->first();
    $lote = DB::connection('paralelo')->table('creditos_extra')->where('cliente_id', $clienteId)->first();
    DB::disconnect('paralelo');
    array_map('unlink', array_merge(glob("$archivo*") ?: []));

    expect($errores)->toBe([])
        ->and($total)->toBe(107)
        ->and((int) $fila->cupo_usado)->toBe(100)->and((int) $lote->restante)->toBe(0);
});

// ---------- Devolución por falla ----------

it('si el servicio Python está caído responde 503 y devuelve el crédito', function () {
    maPlan($this->c, 'redstone');
    $this->ia = 'caido';

    maConsultar($this->h)->assertStatus(503)
        ->assertJson(['success' => false, 'codigo' => 'mineai_no_disponible'])
        ->assertJsonPath('saldo.usadas_mes', 0)->assertJsonPath('saldo.disponibles', 100);
    expect(ConsultaMineai::sole()->estado)->toBe('fallida')->and(ConsultaMineai::sole()->tokens_entrada)->toBeNull();
});

it('si el proveedor falla (error del servicio) o no hay secreto configurado también devuelve el crédito, incluso un extra', function () {
    maPlan($this->c, 'redstone');
    CreditoMineai::create(['cliente_id' => $this->c->id, 'periodo_desde' => Suscripcion::sole()->fecha_inicio, 'cupo_usado' => 100]);
    maExtra($this->c, 1);

    $this->ia = 'error';
    maConsultar($this->h)->assertStatus(503);
    expect(maSaldo($this->c)['extra'])->toBe(1);

    config(['services.mineai.token' => '']);
    $this->ia = 'ok';
    maConsultar($this->h)->assertStatus(503);
    expect(maSaldo($this->c)['extra'])->toBe(1)->and(maIaLlamadas())->toBe(1); // sin secreto ni siquiera se llama
});

it('si el demonio no devuelve el log o el servidor no tiene registros, el crédito vuelve y no se llama a la IA', function () {
    maPlan($this->c, 'redstone');
    $this->log = '';
    maConsultar($this->h)->assertOk()->assertJsonPath('saldo.disponibles', 100);
    expect(maIaLlamadas())->toBe(0);
});

// ---------- Staff y prueba gratis ----------

it('el staff que diagnostica un ticket no gasta créditos, pero la consulta queda registrada con sus tokens', function () {
    $t = TicketSoporte::create(['cliente_id' => $this->c->id, 'estado' => 'abierto']);
    $hAdm = tokenFirebase('uid-adm', 'adm@gmail.com');
    $this->postJson('/api/login', [], $hAdm)->assertOk();
    $admin = Cliente::where('firebase_uid', 'uid-adm')->firstOrFail();
    $admin->forceFill(['role' => 'admin'])->save();

    $this->postJson("/api/admin/tickets/{$t->id}/diagnose", ['serverId' => MA_SRV], $hAdm)->assertOk();

    $q = ConsultaMineai::sole();
    expect([$q->cliente_id, $q->ticket_id, $q->origen, $q->estado, $q->tokens_entrada, $q->tokens_salida])->toBe([$admin->id, $t->id, 'staff', 'completada', 1834, 92])
        ->and(CreditoMineai::count())->toBe(0)
        ->and($t->mensajes()->where('remitente', 'ai')->sole()->log_analizado)->toContain('mod roto');
});

it('la prueba gratis de Redstone trae un cupo de 100 consultas', function () {
    $this->postJson('/api/trial/start', ['plan_nombre' => 'redstone', 'confirma_condiciones' => true], $this->h)->assertCreated();

    $this->getJson('/api/mineai/saldo', $this->h)->assertOk()
        ->assertJsonPath('saldo.plan', 'redstone')->assertJsonPath('saldo.cupo_mensual', 100)->assertJsonPath('saldo.disponibles', 100)
        ->assertJsonPath('compra_habilitada', false); // PAGOS_ACTIVOS=false
    maConsultar($this->h)->assertOk()->assertJsonPath('saldo.disponibles', 99);
});

it('el cupo se renueva cada mes desde el inicio de la suscripción y los extras siguen hasta el fin del período', function () {
    maPlan($this->c, 'hierro');
    maExtra($this->c, 4);
    $s = app(CreditosMineAi::class);
    $s->reservar($this->c);
    $s->reservar($this->c);
    $antes = maSaldo($this->c);
    expect($antes)->toMatchArray(['cupo_mensual' => 300, 'usadas_mes' => 2, 'extra' => 4])
        ->and($antes['renueva_at'])->toBe(Suscripcion::sole()->fecha_inicio->copy()->addMonthNoOverflow()->toIso8601String());

    $this->travel(1)->months();
    $this->travel(1)->minutes();
    expect(maSaldo($this->c))->toMatchArray(['usadas_mes' => 0, 'cupo_restante' => 300, 'extra' => 4]);
    expect($s->reservar($this->c)['origen'])->toBe('cupo');
    expect(maSaldo($this->c)['usadas_mes'])->toBe(1);
});

// ---------- Permisos ----------

it('un invitado con el permiso "registro" consume el cupo del DUEÑO; sin el permiso o en un servidor ajeno, 403', function () {
    maPlan($this->c, 'hierro');
    $hInv = tokenFirebase('uid-inv-ia', 'inv@gmail.com');
    $this->postJson('/api/login', [], $hInv)->assertOk();
    $inv = Cliente::where('firebase_uid', 'uid-inv-ia')->firstOrFail();
    maPlan($inv, 'redstone');
    $fila = AccesoCompartido::create(['servidor_id' => MA_SRV, 'invitado_id' => $inv->id, 'creado_por_id' => $this->c->id, 'permisos' => ['consola']]);

    maConsultar($hInv)->assertForbidden();
    $fila->update(['permisos' => ['registro']]);
    maConsultar($hInv)->assertOk()->assertJsonPath('pagador', 'dueno')->assertJsonPath('saldo.cupo_mensual', 300)->assertJsonPath('saldo.usadas_mes', 1);
    expect(maSaldo($this->c)['usadas_mes'])->toBe(1)->and(maSaldo($inv)['usadas_mes'])->toBe(0);
    $q = ConsultaMineai::sole();
    expect([$q->cliente_id, $q->solicitante_id])->toBe([$this->c->id, $inv->id]);

    // El panel del invitado muestra el saldo del dueño y no le ofrece comprar.
    $this->getJson('/api/mineai/saldo?serverId='.MA_SRV, $hInv)->assertOk()
        ->assertJson(['pagador' => 'dueno', 'compra_habilitada' => false])->assertJsonPath('saldo.usadas_mes', 1);
    $this->getJson('/api/mineai/saldo', $hInv)->assertOk()->assertJson(['pagador' => 'propio'])->assertJsonPath('saldo.cupo_mensual', 100);

    Cache::put('srv:dueno:srv-ajeno', 'uid-otro', 600);
    $this->postJson('/api/server/mine-ai', ['serverId' => 'srv-ajeno', 'vista' => MA_VISTA], $this->h)->assertForbidden();
    $this->postJson('/api/server/mine-ai/vista-previa', ['serverId' => 'srv-ajeno'], $this->h)->assertForbidden();
    // Pedir el saldo de un servidor ajeno devuelve el propio, no el de otro.
    $this->getJson('/api/mineai/saldo?serverId=srv-ajeno', $this->h)->assertJson(['pagador' => 'propio']);
});

it('si el dueño se quedó sin consultas, el invitado recibe "sin créditos" sin oferta de paquetes', function () {
    maPlan($this->c, 'hierro');
    CreditoMineai::create(['cliente_id' => $this->c->id, 'periodo_desde' => Suscripcion::sole()->fecha_inicio, 'cupo_usado' => 300]);
    $hInv = tokenFirebase('uid-inv-ia', 'inv@gmail.com');
    $this->postJson('/api/login', [], $hInv)->assertOk();
    $inv = Cliente::where('firebase_uid', 'uid-inv-ia')->firstOrFail();
    maPlan($inv, 'oro'); // el invitado tiene su propio cupo, pero no se usa en el servidor de otro
    AccesoCompartido::create(['servidor_id' => MA_SRV, 'invitado_id' => $inv->id, 'creado_por_id' => $this->c->id, 'permisos' => ['registro']]);

    maConsultar($hInv)->assertStatus(402)->assertJson(['codigo' => 'sin_creditos', 'pagador' => 'dueno', 'paquetes' => []]);
    expect(maSaldo($inv)['usadas_mes'])->toBe(0)->and(maIaLlamadas())->toBe(0);
});

it('con la cuenta del dueño en Zona de Hielo no se puede usar Mine AI en su servidor', function () {
    maPlan($this->c, 'hierro');
    $hInv = tokenFirebase('uid-inv-ia', 'inv@gmail.com');
    $this->postJson('/api/login', [], $hInv)->assertOk();
    $inv = Cliente::where('firebase_uid', 'uid-inv-ia')->firstOrFail();
    AccesoCompartido::create(['servidor_id' => MA_SRV, 'invitado_id' => $inv->id, 'creado_por_id' => $this->c->id, 'permisos' => ['registro']]);
    $this->c->update(['estado' => 'congelado']);

    maConsultar($hInv)->assertForbidden()->assertJsonPath('codigo', 'cuenta_congelada');
    expect(CreditoMineai::count())->toBe(0)->and(maIaLlamadas())->toBe(0);
    // El propio dueño congelado ni siquiera pasa el control de acceso (Zona de Hielo: solo soporte).
    maConsultar($this->h)->assertForbidden();
});

it('con el plan vencido por falta de pago (Zona de Hielo) no se puede consultar', function () {
    $s = maPlan($this->c, 'hierro');
    maExtra($this->c, 5);
    $s->update(['estado' => 'vencida', 'fecha_vencimiento' => now()->subDay()]);

    maConsultar($this->h)->assertForbidden()->assertJsonPath('codigo', 'cuenta_congelada');
    expect(maIaLlamadas())->toBe(0);
});

// ---------- Compra de paquetes ----------

function maNotificarMp(string $paymentId)
{
    $ts = '1700000000';
    $firma = hash_hmac('sha256', "id:{$paymentId};request-id:req-1;ts:{$ts};", 'mp-secret');

    return test()->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => $paymentId]], ['x-signature' => "ts={$ts},v1={$firma}", 'x-request-id' => 'req-1']);
}

it('con PAGOS_ACTIVOS=false la compra de paquetes está bloqueada', function () {
    maPlan($this->c, 'redstone');
    config(['services.pagos_activos' => false]);

    $this->postJson('/api/checkout/creditos', ['paquete' => 100, 'monto_ars' => 2000], $this->h)->assertStatus(503);
    expect(Pago::count())->toBe(0);
});

it('la compra de un paquete se acredita una sola vez aunque el aviso llegue repetido, y no toca el plan', function () {
    $sub = maPlan($this->c, 'redstone');
    $venceAntes = $sub->fecha_vencimiento->toIso8601String();
    $mp = fakeMp();
    $mp->shouldReceive('crearPreferenciaCreditos')->once()->withArgs(fn ($n, $usd, $ref) => $n === 500 && $usd === 9.0 && str_starts_with($ref, 'CRE-'))
        ->andReturn('https://sandbox.mp.test/creditos');

    $this->postJson('/api/checkout/creditos', ['paquete' => 500, 'monto_ars' => 9000], $this->h)->assertOk()
        ->assertJson(['redirect_url' => 'https://sandbox.mp.test/creditos', 'monto_usd' => 9, 'monto_ars' => 9000]);
    $pago = Pago::sole();
    expect([$pago->concepto, $pago->creditos, $pago->suscripcion_id, $pago->estado])->toBe(['creditos', 500, $sub->id, 'pendiente']);

    mpPago($mp, '4242', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 9000.0]);
    maNotificarMp('4242')->assertOk();
    maNotificarMp('4242')->assertOk();

    expect($pago->fresh()->estado)->toBe('completado')->and(maSaldo($this->c)['extra'])->toBe(500)
        ->and(CreditoExtra::sole()->vence_at->toIso8601String())->toBe($venceAntes)
        ->and(Suscripcion::count())->toBe(1)->and($sub->fresh()->fecha_vencimiento->toIso8601String())->toBe($venceAntes);
});

it('el precio de una cantidad personalizada sale de los paquetes: cada crédito cuesta lo del paquete más grande que entra', function () {
    $precio = fn (int $n) => MineAiController::precioCreditos($n);
    expect([$precio(100), $precio(500), $precio(1000)])->toBe([2.0, 9.0, 16.0])          // los paquetes cuestan lo mismo
        ->and([$precio(300), $precio(700), $precio(1500), $precio(5000), $precio(100000)])->toBe([6.0, 12.6, 24.0, 80.0, 1600.0])
        ->and([$precio(0), $precio(50), $precio(150), $precio(100100), $precio(-100)])->toBe([null, null, null, null, null]); // fuera de rango o no múltiplo

    config(['creditos.personalizado' => null]); // sin la clave solo se venden los paquetes
    expect([$precio(500), $precio(5000)])->toBe([9.0, null]);
});

it('se puede comprar una cantidad personalizada (5.000 créditos, US$ 80) y se acredita al llegar el pago', function () {
    $sub = maPlan($this->c, 'redstone');
    $mp = fakeMp();
    $mp->shouldReceive('crearPreferenciaCreditos')->once()->withArgs(fn ($n, $usd) => $n === 5000 && $usd === 80.0)->andReturn('https://sandbox.mp.test/creditos');

    $this->getJson('/api/mineai/saldo', $this->h)->assertOk()->assertJsonPath('personalizado.minimo', 100)->assertJsonPath('personalizado.multiplo', 100);
    $this->postJson('/api/checkout/creditos', ['paquete' => 5000, 'monto_ars' => 80000], $this->h)->assertOk()->assertJson(['monto_usd' => 80, 'monto_ars' => 80000]);
    $pago = Pago::sole();
    expect([$pago->creditos, (float) $pago->monto, $pago->suscripcion_id])->toBe([5000, 80.0, $sub->id]);

    mpPago($mp, '5151', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 80000.0]);
    maNotificarMp('5151')->assertOk();
    expect(maSaldo($this->c)['extra'])->toBe(5000);

    $this->postJson('/api/checkout/creditos', ['paquete' => 5050, 'monto_ars' => 80800], $this->h)->assertStatus(422);   // no es múltiplo de 100
    $this->postJson('/api/checkout/creditos', ['paquete' => 200000, 'monto_ars' => 3200000], $this->h)->assertStatus(422); // pasa el máximo
    expect(Pago::count())->toBe(1);
});

it('el monto en pesos tiene que coincidir, el paquete tiene que existir y hace falta un plan activo', function () {
    fakeMp();
    $this->postJson('/api/checkout/creditos', ['paquete' => 100, 'monto_ars' => 2000], $this->h)->assertStatus(402)->assertJsonPath('codigo', 'plan_requerido');
    maPlan($this->c, 'redstone');
    $this->postJson('/api/checkout/creditos', ['paquete' => 250, 'monto_ars' => 5000], $this->h)->assertStatus(422);
    $this->postJson('/api/checkout/creditos', ['paquete' => 100, 'monto_ars' => 1999], $this->h)->assertStatus(409)->assertJson(['monto_ars' => 2000]);
    expect(Pago::count())->toBe(0);
});

it('reembolsar un paquete quita los créditos que queden de él y deja el plan como estaba', function () {
    $sub = maPlan($this->c, 'redstone');
    $pago = Pago::create(['suscripcion_id' => $sub->id, 'concepto' => 'creditos', 'creditos' => 100, 'monto' => 2, 'monto_ars' => 2000,
        'pasarela_pago' => 'mercadopago', 'medio_pago' => 'no_definido', 'transaccion_id' => 'CRE-X', 'estado' => 'pendiente']);
    $act = app(\App\Services\ActivadorPagos::class);
    expect($act->completar($pago))->toBeTrue()->and($act->completar($pago))->toBeFalse();
    maExtra($this->c, 30); // compró otro paquete

    expect($act->reembolsar($pago->fresh()))->toBeTrue();
    expect($pago->fresh()->estado)->toBe('reembolsado')->and(maSaldo($this->c)['extra'])->toBe(30)
        ->and($sub->fresh()->estado)->toBe('activa');
});

// ---------- Comprobante de la compra de créditos ----------

it('la compra de créditos envía su comprobante una sola vez, con el texto de créditos, la factura y los montos del pago', function () {
    \Illuminate\Support\Facades\Mail::fake();
    $sub = maPlan($this->c, 'redstone');
    $mp = fakeMp();
    $mp->shouldReceive('crearPreferenciaCreditos')->once()->andReturn('https://sandbox.mp.test/creditos');
    $this->postJson('/api/checkout/creditos', ['paquete' => 500, 'monto_ars' => 9000], $this->h)->assertOk();
    $pago = Pago::sole();
    expect((float) $pago->tasa_ars)->toBe(1000.0);

    mpPago($mp, '6060', ['external_reference' => $pago->transaccion_id, 'transaction_amount' => 9000.0]);
    maNotificarMp('6060')->assertOk();
    maNotificarMp('6060')->assertOk(); // aviso repetido: no se manda otro

    $pago->refresh();
    $vence = \App\Support\Idioma::con('es', fn () => \App\Support\CorreoFormato::fecha($sub->fecha_vencimiento));
    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PaymentReceiptMail::class, 1);
    \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\PaymentReceiptMail::class, function (\App\Mail\PaymentReceiptMail $m) use ($pago, $vence) {
        $html = $m->render();

        return $m->hasTo('ia@gmail.com') && $m->creditos
            && $m->factura === '#PS-'.str_pad((string) $pago->id, 6, '0', STR_PAD_LEFT)
            && $m->plan === 'Créditos extra de Mine AI · 500 consultas' && $m->cantidad === '500 consultas'
            && $m->precio === '$9.00 USD' && $m->precioArs === 'ARS 9.000,00' && $m->tasaArs === '1.000,00'
            && $m->incluye === ['500 consultas extra de Mine AI', 'Vencen el '.$vence.' (fin del período de tu plan)']
            && str_contains($html, '📦 Tu compra incluye:') && str_contains($html, 'Vencen al terminar el período, aunque cancelés.')
            && str_contains($html, 'Ir al panel de control') && str_contains($html, 'TOTAL EN ARS')
            && str_contains($html, 'Tipo de cambio aplicado: 1 USD = 1.000,00 ARS')
            && ! str_contains($html, 'Alojamiento para servidores') && ! str_contains($html, 'Tu plan incluye');
    });
});

it('si el correo del comprobante de créditos falla, los créditos quedan acreditados una sola vez, el error se registra y no se reintenta', function () {
    $sub = maPlan($this->c, 'redstone');
    $pago = Pago::create(['suscripcion_id' => $sub->id, 'concepto' => 'creditos', 'creditos' => 500, 'monto' => 9, 'monto_ars' => 9000, 'tasa_ars' => 1000,
        'pasarela_pago' => 'mercadopago', 'medio_pago' => 'no_definido', 'transaccion_id' => 'CRE-MAIL', 'estado' => 'pendiente']);
    \Illuminate\Support\Facades\Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp caído'));
    \Illuminate\Support\Facades\Log::spy();
    $act = app(\App\Services\ActivadorPagos::class);

    expect($act->completar($pago))->toBeTrue()->and($act->completar($pago))->toBeFalse();

    expect($pago->fresh()->estado)->toBe('completado')->and(maSaldo($this->c)['extra'])->toBe(500)->and(CreditoExtra::count())->toBe(1);
    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->with('No se pudo enviar el comprobante de pago', Mockery::on(fn ($c) => $c['pago'] === $pago->id && $c['error'] === 'smtp caído'))->once();
});

it('al acreditarse créditos extra se avisa la venta a Discord una sola vez, con el vencimiento del período del plan', function () {
    config(['services.discord.ventas_webhook' => 'https://discord.test/api/webhooks/9/x']);
    \Illuminate\Support\Facades\Mail::fake();
    $sub = maPlan($this->c, 'redstone');
    $pago = Pago::create(['suscripcion_id' => $sub->id, 'concepto' => 'creditos', 'creditos' => 500, 'monto' => 9, 'monto_ars' => 9000, 'tasa_ars' => 1000,
        'pasarela_pago' => 'mercadopago', 'medio_pago' => 'tarjeta', 'transaccion_id' => 'CRE-DISC', 'estado' => 'pendiente']);
    $act = app(\App\Services\ActivadorPagos::class);

    expect($act->completar($pago))->toBeTrue()->and($act->completar($pago))->toBeFalse();

    $avisos = Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://discord.test/'))->values();
    expect($avisos)->toHaveCount(1);
    $vence = \App\Support\Idioma::con('es', fn () => \App\Support\CorreoFormato::fecha($sub->fecha_vencimiento));
    expect($avisos[0][0]['content'])->toContain('Nueva venta** · Créditos')->toContain('Créditos extra de Mine AI · 500 consultas')
        ->toContain('US$ 9.00 · ARS 9.000,00')->toContain('**Vence:** '.$vence)->toContain('PS-'.str_pad((string) $this->c->id, 6, '0', STR_PAD_LEFT));
});
