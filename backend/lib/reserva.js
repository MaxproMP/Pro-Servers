'use strict';
const capacidad = require('./capacidad');
const { SoloLectura } = require('./registro');

/**
 * Sección crítica de una creación: con el candado del registro, controla capacidad y cupo, elige el puerto y da de alta el
 * servidor en MongoDB. Dos creaciones simultáneas nunca se intercalan: la segunda ve la RAM, la CPU y el puerto de la
 * primera. El índice único de "port" en Mongo es la segunda barrera.
 * Devuelve { rechazo } (status, codigo, message) o { record } (el servidor ya guardado).
 */
function reservarServidor({ registro, uid, cuenta, plan, limites, nodo, ramPorDefectoMb, generarId, armar }) {
    return registro.conCandado(async () => {
        if (registro.modo() !== 'mongo') throw new SoloLectura();
        const db = registro.comoDB();
        const rechazo = capacidad.evaluarDespliegue({ db, uid, plan, limites, nodo, ramPorDefectoMb });
        if (rechazo) return { rechazo };
        const port = capacidad.puertoLibre(db);
        if (!port) return { rechazo: { status: 503, codigo: 'sin_puertos', message: 'No hay puertos disponibles. Contactá a soporte.' } };
        const record = await registro.insertar(uid, armar(generarId(), port), cuenta);
        return { record };
    });
}

module.exports = { reservarServidor };
