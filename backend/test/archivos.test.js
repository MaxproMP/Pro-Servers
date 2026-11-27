'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const a = require('../lib/archivos');

function jaula() {
    const raiz = fs.mkdtempSync(path.join(os.tmpdir(), 'ps-files-'));
    const base = path.join(raiz, 'srv-1');
    fs.mkdirSync(path.join(base, 'plugins'), { recursive: true });
    fs.writeFileSync(path.join(base, 'server.properties'), 'motd=hola\n');
    fs.writeFileSync(path.join(raiz, 'secreto.txt'), 'no');
    return { raiz, base };
}

test('ninguna ruta sale de la carpeta del servidor', () => {
    const { base } = jaula();
    for (const r of ['../secreto.txt', 'plugins/../../secreto.txt', '..', 'a/\0b']) {
        assert.throws(() => a.leerTexto(base, r), a.ErrorRuta, r);
    }
    // Las rutas "absolutas" se tratan como relativas a la jaula.
    assert.throws(() => a.leerTexto(base, '/etc/passwd'), { status: 404 });
});

test('un symlink hacia afuera no permite leer ni escribir', () => {
    const { raiz, base } = jaula();
    fs.symlinkSync(raiz, path.join(base, 'escape'));
    assert.throws(() => a.leerTexto(base, 'escape/secreto.txt'), /fuera/);
    assert.throws(() => a.guardarTexto(base, 'escape/nuevo.txt', 'x'), /fuera/);
    assert.throws(() => a.listar(base, 'escape'), /fuera/);
});

test('lista, edita, sube, renombra y borra dentro de la jaula', () => {
    const { base } = jaula();
    assert.deepEqual(a.listar(base, '').items.map(i => i.name), ['plugins', 'server.properties']);
    a.guardarTexto(base, 'server.properties', 'motd=chau\n');
    assert.equal(a.leerTexto(base, 'server.properties'), 'motd=chau\n');
    a.subir(base, 'plugins', 'mod.jar', Buffer.from([1, 0, 2]));
    assert.throws(() => a.leerTexto(base, 'plugins/mod.jar'), { status: 415 });
    assert.throws(() => a.subir(base, 'plugins', '../x.jar', Buffer.from('x')), a.ErrorRuta);
    a.renombrar(base, 'plugins/mod.jar', 'plugins/mod2.jar');
    a.borrar(base, 'plugins/mod2.jar');
    assert.equal(a.listar(base, 'plugins').items.length, 0);
});

test('no se puede borrar ni mover la raíz', () => {
    const { base } = jaula();
    assert.throws(() => a.borrar(base, ''), /raíz/);
    assert.throws(() => a.borrar(base, '.'), /raíz/);
    assert.throws(() => a.renombrar(base, '', 'otra'), /raíz/);
});

test('un symlink roto hacia afuera no permite crear archivos fuera de la jaula (guardar ni subir)', () => {
    const { raiz, base } = jaula();
    fs.mkdirSync(path.join(raiz, 'srv-2', 'plugins'), { recursive: true });
    const fueraTmp = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'ps-out-')), 'pwn.txt');
    const vecino = path.join(raiz, 'srv-2', 'plugins', 'x.jar');
    fs.symlinkSync(fueraTmp, path.join(base, 'abs.txt'));                // destino absoluto en /tmp
    fs.symlinkSync('../srv-2/plugins/x.jar', path.join(base, 'x.jar'));  // destino relativo en otro servidor
    assert.throws(() => a.guardarTexto(base, 'abs.txt', 'x'), a.ErrorRuta);
    assert.throws(() => a.subir(base, '', 'x.jar', Buffer.from([1])), a.ErrorRuta);
    assert.throws(() => a.guardarTexto(base, 'x.jar', 'x'), a.ErrorRuta);
    assert.throws(() => a.crearCarpeta(base, 'x.jar'), a.ErrorRuta);
    assert.equal(fs.existsSync(fueraTmp), false);
    assert.equal(fs.existsSync(vecino), false);
});

test('un symlink roto que apunta dentro de la jaula tampoco se sigue al escribir', () => {
    const { base } = jaula();
    fs.symlinkSync('plugins/nuevo.txt', path.join(base, 'enlace.txt'));
    assert.throws(() => a.guardarTexto(base, 'enlace.txt', 'x'), /Enlace/);
    assert.equal(fs.existsSync(path.join(base, 'plugins', 'nuevo.txt')), false);
});

test('rutas normales, "..", absolutas y carpeta nueva siguen igual', () => {
    const { raiz, base } = jaula();
    a.guardarTexto(base, 'plugins/config.yml', 'a: 1\n');
    assert.equal(a.leerTexto(base, 'plugins/config.yml'), 'a: 1\n');
    a.subir(base, 'plugins', 'nuevo.jar', Buffer.from([1, 2]));
    assert.ok(fs.existsSync(path.join(base, 'plugins', 'nuevo.jar')));
    a.crearCarpeta(base, 'world2');
    assert.ok(fs.statSync(path.join(base, 'world2')).isDirectory());
    for (const r of ['../fuera.txt', 'plugins/../../fuera.txt', '..']) {
        assert.throws(() => a.guardarTexto(base, r, 'x'), a.ErrorRuta, r);
    }
    a.guardarTexto(base, '/abs.txt', 'x'); // absoluta = relativa a la jaula
    assert.ok(fs.existsSync(path.join(base, 'abs.txt')));
    assert.equal(fs.existsSync(path.join(raiz, 'fuera.txt')), false);
    assert.throws(() => a.guardarTexto(base, 'no-existe/x.txt', 'x'), { status: 404 });
});
