'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { urlServicio, serviciosDesdeEntorno, POR_DEFECTO } = require('../lib/servicios');

test('sin variables: Laravel y el bot por la red de contenedores, como antes', () => {
    assert.deepEqual(serviciosDesdeEntorno({}), { laravel: 'http://laravel-api', bot: 'http://discord-bot:3001' });
    assert.deepEqual(serviciosDesdeEntorno({ LARAVEL_URL: '  ', DISCORD_BOT_URL: '' }), POR_DEFECTO);
});

test('con variables: el puente por Tailscale, sin barra final', () => {
    assert.deepEqual(
        serviciosDesdeEntorno({ LARAVEL_URL: 'http://100.78.86.68:8090/', DISCORD_BOT_URL: 'http://100.78.86.68:8090' }),
        { laravel: 'http://100.78.86.68:8090', bot: 'http://100.78.86.68:8090' },
    );
    assert.equal(urlServicio('https://interno.ejemplo//', 'x'), 'https://interno.ejemplo');
});

test('URL inválida: error al arrancar, nunca se usa el valor por defecto', () => {
    assert.throws(() => serviciosDesdeEntorno({ LARAVEL_URL: 'laravel-api' }), /LARAVEL_URL no es una URL válida/);
    assert.throws(() => serviciosDesdeEntorno({ DISCORD_BOT_URL: 'ftp://100.78.86.68' }), /DISCORD_BOT_URL tiene que ser http o https/);
    assert.throws(() => urlServicio('http://usuario:clave@100.78.86.68:8090', 'x', 'LARAVEL_URL'), /no puede llevar usuario/);
    assert.throws(() => urlServicio('http://100.78.86.68:8090/?a=1', 'x', 'LARAVEL_URL'), /no puede llevar usuario, consulta/);
});

test('server.js no tiene direcciones de Laravel ni del bot fijas: todas pasan por SERVICIOS', () => {
    const src = fs.readFileSync(path.join(__dirname, '..', 'server.js'), 'utf8');
    assert.doesNotMatch(src, /['"`]https?:\/\/(laravel-api|discord-bot)\b/);
    const llamadas = src.match(/fetch\(`\$\{SERVICIOS\.(laravel|bot)\}\/api\/[a-z/-]+`/g) || [];
    assert.deepEqual(llamadas.map(l => l.replace(/^fetch\(`\$\{SERVICIOS\./, '').replace(/`$/, '')).sort(), [
        'bot}/api/bot/broadcast',
        'laravel}/api/internal/acceso/consultar',
        'laravel}/api/internal/audit',
        'laravel}/api/internal/bot/resolver-dueno',
    ]);
});
