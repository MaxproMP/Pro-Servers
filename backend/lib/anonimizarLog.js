'use strict';
/**
 * Antes de mandar un log a Mine AI: reemplaza las IP y los nombres de los jugadores por marcadores ([IP], [JUGADOR-1]…),
 * además de los UUID y XUID de jugador. El mismo nombre siempre recibe el mismo marcador, para que el diagnóstico
 * siga pudiendo decir "el jugador 1 se desconectó".
 *
 * Los nombres se detectan en las líneas típicas de Java (Paper, Spigot, Fabric, Forge, vanilla) y de Bedrock
 * Dedicated Server; después se reemplaza cada aparición del nombre en todo el log.
 */

// Java: nombres de 3 a 16 caracteres (letras, números y guion bajo). Bedrock (gamertag): puede llevar espacios.
const NOMBRE_JAVA = '[A-Za-z0-9_]{3,16}';
const PATRONES_NOMBRE = [
    new RegExp(`UUID of player (${NOMBRE_JAVA}) is`, 'g'),
    new RegExp(`\\b(${NOMBRE_JAVA})\\[/[^\\]]*\\](?::\\d+)? logged in`, 'g'),
    new RegExp(`\\b(${NOMBRE_JAVA}) (?:joined|left) the game`, 'g'),
    new RegExp(`\\b(${NOMBRE_JAVA}) lost connection`, 'g'),
    new RegExp(`\\b(${NOMBRE_JAVA}) issued server command`, 'g'),
    new RegExp(`Disconnecting (${NOMBRE_JAVA})\\b`, 'g'),
    new RegExp(`name=(${NOMBRE_JAVA})\\b`, 'g'), // GameProfile{id=…, name=Steve, …}
    // Chat: solo al comienzo del mensaje ("]: <Steve> hola"), así no se toma el <init> de una traza de Java.
    new RegExp(`\\]: (?:\\[Not Secure\\] )?<(${NOMBRE_JAVA})> `, 'g'),
    /Player (?:connected|disconnected|Spawned): ([^,\n]{1,32}?),? xuid/g, // Bedrock
];

const IPV4 = /(?<![\d.])(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\.(?:25[0-5]|2[0-4]\d|1?\d?\d)){3}(?![\d.])/g;
// IPv6: solo se acepta si tiene "::", alguna letra hexadecimal o 8 grupos (así no se toman las horas 12:34:56).
const IPV6_CANDIDATA = /(?<![0-9A-Za-z:])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![0-9A-Za-z:])/g;
const esIpv6 = (t) => t.includes('::') || /[a-f]/i.test(t) || t.split(':').length === 8;
const UUID = /\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/gi;
const XUID = /\bxuid: ?\d+/gi;

const escapar = (t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** Nombres de jugadores que aparecen en el log, en orden de aparición. */
function detectarJugadores(texto) {
    const vistos = [];
    for (const re of PATRONES_NOMBRE) {
        for (const m of texto.matchAll(re)) {
            const n = m[1].trim();
            if (n.length >= 3 && !vistos.includes(n)) vistos.push(n);
        }
    }
    // Orden de aparición real en el log (el marcador 1 es el primero que aparece).
    return vistos.sort((a, b) => texto.indexOf(a) - texto.indexOf(b));
}

/** Devuelve { texto, jugadores, ips }: el log con los marcadores y cuántos reemplazos hubo de cada tipo. */
function anonimizarLog(log) {
    let texto = String(log ?? '');
    const jugadores = detectarJugadores(texto);
    let ips = 0;

    texto = texto.replace(IPV4, () => { ips++; return '[IP]'; });
    texto = texto.replace(IPV6_CANDIDATA, (t) => { if (!esIpv6(t)) return t; ips++; return '[IP]'; });
    texto = texto.replace(UUID, '[UUID]').replace(XUID, 'xuid: [XUID]');

    // Los nombres más largos primero: "Steve_2" no queda como "[JUGADOR-1]_2".
    const orden = [...jugadores].sort((a, b) => b.length - a.length);
    for (const n of orden) {
        const marcador = `[JUGADOR-${jugadores.indexOf(n) + 1}]`;
        const borde = /^[A-Za-z0-9_]/.test(n) ? '(?<![A-Za-z0-9_])' : '';
        const fin = /[A-Za-z0-9_]$/.test(n) ? '(?![A-Za-z0-9_])' : '';
        texto = texto.replace(new RegExp(borde + escapar(n) + fin, 'g'), marcador);
    }
    return { texto, jugadores: jugadores.length, ips };
}

module.exports = { anonimizarLog, detectarJugadores };
