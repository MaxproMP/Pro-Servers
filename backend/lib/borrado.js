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

/**
 * Datos del evento de auditoría 'server.deleted'. actor_id = quién borró (req.uid); dueno_uid = el dueño del servidor.
 * Si no coinciden lo borró staff (ceo/admin): los miembros invitados no pueden borrar (soloDueno).
 */
function datosAuditoriaBorrado({ actorUid, duenoUid, srv }) {
    return {
        dueno_uid: duenoUid ?? null,
        por_staff: Boolean(actorUid && duenoUid && actorUid !== duenoUid),
        suscripcion_id: srv?.suscripcion_id ?? null,
        host: srv?.host ?? null,
        port: srv?.port ?? null,
    };
}

module.exports = { borrarServidor, datosAuditoriaBorrado };
