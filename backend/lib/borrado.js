'use strict';
const { SoloLectura } = require('./registro');

/**
 * Sección crítica del borrado de un servidor: con el candado del registro (el mismo de las creaciones), relee el servidor,
 * rechaza si su deploy sigue en curso, quita contenedores y archivos (quitarRecursos) y lo da de baja en Mongo. Así un
 * borrado no se intercala con una creación ni con el cierre de su propio deploy.
 * Devuelve null si se borró, o { status, codigo?, message }.
 */
function borrarServidor({ registro, serverId, enDeploy, quitarRecursos }) {
    return registro.conCandado(async () => {
        if (registro.modo() !== 'mongo') throw new SoloLectura();
        const srv = registro.ubicar(serverId)?.srv;
        if (!srv) return { status: 404, message: 'Servidor no encontrado.' };
        if (enDeploy(serverId)) return { status: 409, codigo: 'deploy_en_curso', message: 'El servidor se está creando. Esperá a que termine para eliminarlo.' };
        await quitarRecursos(srv);
        try { await registro.borrar(serverId); } catch (e) {
            if (e instanceof SoloLectura) throw e;
            return { status: 500, message: 'Los contenedores se borraron pero no el registro: ' + e.message };
        }
        return null;
    });
}

module.exports = { borrarServidor };
