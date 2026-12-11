'use strict';
const capacidad = require('./capacidad');
const { hostDe, ordenarPorLibre, HOST_POR_DEFECTO } = require('./hosts');
const { SoloLectura } = require('./registro');

/**
 * Sección crítica de una creación: con el candado del registro, controla capacidad y cupo, elige el host y el puerto y da
 * de alta el servidor en MongoDB. Dos creaciones simultáneas nunca se intercalan: la segunda ve la RAM, la CPU y el puerto
 * de la primera. El índice único (host, port) en Mongo es la segunda barrera.
 *
 * `hosts`: lista de lib/hosts.js; se prueba del más libre al menos libre y se usa el primero donde entra. Sin `hosts`, un
 * único host con la capacidad `nodo` (compatibilidad con el llamado anterior).
 * `armar(id, port, host)` arma el documento. Devuelve { rechazo } (status, codigo, message) o { record, host }.
 */
function reservarServidor({ registro, uid, cuenta, plan, limites, nodo, hosts, ramPorDefectoMb, generarId, armar }) {
    return registro.conCandado(async () => {
        if (registro.modo() !== 'mongo') throw new SoloLectura();
        const db = registro.comoDB();
        const lista = hosts?.length ? hosts : [{ id: HOST_POR_DEFECTO, capacidad: nodo }];
        const porDefecto = lista[0].id;
        const delHost = (h) => (s) => hostDe(s, porDefecto) === h.id;

        let rechazo = null;
        let elegido = null;
        for (const h of ordenarPorLibre({ db, hosts: lista, ramPorDefectoMb })) {
            rechazo = capacidad.evaluarDespliegue({ db, uid, plan, limites, nodo: h.capacidad, ramPorDefectoMb, enHost: delHost(h) });
            if (!rechazo) { elegido = h; break; }
            if (rechazo.codigo !== 'sin_capacidad') break; // plan o cupo: no depende del host
        }
        if (!elegido) return { rechazo };

        const port = capacidad.puertoLibre(db, delHost(elegido));
        if (!port) return { rechazo: { status: 503, codigo: 'sin_puertos', message: 'No hay puertos disponibles. Contactá a soporte.' } };
        const record = await registro.insertar(uid, { ...armar(generarId(), port, elegido), host: elegido.id }, cuenta);
        return { record, host: elegido };
    });
}

module.exports = { reservarServidor };
