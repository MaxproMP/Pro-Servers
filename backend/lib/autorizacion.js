'use strict';
// Autorización de las rutas por servidor del demonio: dueño, invitado con el permiso exacto, o ceo/admin.
// Vive acá (y no en server.js) para poder probar exactamente el código que corre. Las dependencias se inyectan.

function crearAutorizacion({ ubicarServidor, puedeOperar, archivos, permisos, baseArchivos }) {
    const sinPermiso = (res, soloDueno = false) => res.status(403).json({
        success: false,
        error: soloDueno ? 'Solo el dueño del servidor puede hacer esto.' : 'No tenés permiso para hacer esto en este servidor.',
    });

    /**
     * El servidor tiene que ser del usuario, de alguien que lo invitó (según la cabecera x-accesos que firma Laravel; lo que
     * hubiera en projects.json ya no cuenta) o el actor es ceo/admin.
     */
    const exigirPropiedad = (req, res, next) => {
        const serverId = String(req.body?.serverId ?? req.query?.serverId ?? '');
        if (!serverId) return res.status(400).json({ success: false, error: 'Falta serverId' });
        const hit = ubicarServidor(serverId);
        if (!hit) return res.status(404).json({ success: false, error: 'Servidor no encontrado.' });
        const operaTodo = puedeOperar(hit.uid, req.uid, req.rol);
        const acceso = operaTodo ? null : req.accesos?.get(serverId);
        if (!operaTodo && !acceso) {
            return res.status(403).json({ success: false, error: 'No tenés permisos sobre este servidor.' });
        }
        req.serverId = serverId;
        // miembro: es un invitado (no el dueño ni ceo/admin)
        req.servidor = { ...hit, miembro: !operaTodo, permisos: acceso ? acceso.permisos : null, owner: acceso?.owner ?? null };
        next();
    };

    // Borrar, clonar y administrar invitados: solo el dueño (o ceo/admin), nunca un invitado.
    const soloDueno = (req, res, next) => (req.servidor?.miembro ? sinPermiso(res, true) : next());

    /**
     * Un invitado hace únicamente lo que su fila de permisos autoriza (matriz en lib/permisos.js); lo que no figura, 403.
     * Los archivos se autorizan en cada ruta con la ruta real (permitirArchivo).
     */
    const exigirPermiso = (req, res, next) => {
        if (!req.servidor?.miembro || permisos.normalizarRuta(req.originalUrl).startsWith('api/files/')) return next();
        const exigidos = permisos.requeridos(req.method, req.originalUrl);
        if (exigidos === null) return sinPermiso(res, true);
        return permisos.alcanza(exigidos, req.servidor.permisos) ? next() : sinPermiso(res);
    };

    /**
     * Permiso de un invitado sobre una ruta del gestor de archivos: se exige el de la ruta pedida Y el de la ruta real (un enlace
     * simbólico en "config" que apunte a "world" no salta el permiso de mundos). El dueño y ceo/admin no pasan por acá.
     */
    function permitirArchivo(req, rel, opciones) {
        if (!req.servidor.miembro) return;
        const denegar = () => { throw new archivos.ErrorRuta('No tenés permiso para hacer esto en este servidor.', 403); };
        const exigir = (ruta) => { if (!permisos.alcanza(permisos.permisosDeArchivo(ruta), req.servidor.permisos)) denegar(); };
        exigir(archivos.normalizar(rel));
        const real = archivos.rutaReal(baseArchivos(req), rel, opciones);
        if (real !== null) exigir(real);
    }

    /** Cambiar la versión es tocar el software: un invitado necesita además "software". true = hay que negarlo. */
    const negarCambioDeSoftware = (req, cambios, versionActual) =>
        Boolean(req.servidor.miembro) && permisos.cambiaSoftware(cambios, versionActual) && !req.servidor.permisos.includes('software');

    return { sinPermiso, exigirPropiedad, soloDueno, exigirPermiso, permitirArchivo, negarCambioDeSoftware };
}

module.exports = { crearAutorizacion };
