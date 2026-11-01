'use strict';
const fs = require('fs');
const path = require('path');

// Cualquier cosa con forma de token/clave se tapa antes de escribir (defensa extra: nunca se pasan secretos a esta función).
const SECRETOS = [/gsk_[A-Za-z0-9]{10,}/g, /[A-Za-z0-9_-]{23,28}\.[A-Za-z0-9_-]{6,7}\.[A-Za-z0-9_-]{27,}/g, /Bot\s+[A-Za-z0-9._-]{20,}/gi];
const limpiar = (v) => SECRETOS.reduce((s, re) => s.replace(re, '[oculto]'), v);

/** Auditoría local en JSON Lines: una línea por aplicación (o intento). */
function crearAuditoria(archivo = path.join(__dirname, '..', 'data', 'auditoria.jsonl')) {
    return {
        archivo,
        registrar(evento) {
            fs.mkdirSync(path.dirname(archivo), { recursive: true });
            const linea = limpiar(JSON.stringify({ fecha: new Date().toISOString(), ...evento }));
            fs.appendFileSync(archivo, linea + '\n', { mode: 0o600 });
        },
    };
}

module.exports = { crearAuditoria, limpiar };
