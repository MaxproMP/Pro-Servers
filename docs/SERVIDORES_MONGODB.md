# Servidores de Minecraft en MongoDB

Regla de diseño: Azure SQL (`proservers_db`) guarda lo comercial (planes, suscripciones, pagos, clientes, tickets y
créditos de Mine AI). MongoDB guarda lo de los servidores de Minecraft. Los archivos grandes quedan en disco.

## Dónde está cada cosa

| Dato | Dónde | Quién lo escribe |
|---|---|---|
| Registro de servidores (dueño, configuración, estado, límites, Zona de Hielo) | MongoDB, colección `servidores` | Daemon Node (`backend/lib/registro.js`) |
| Fotos del log de consola | MongoDB, colección `logs_servidor` (se borran a los 30 días) | Daemon Node (`backend/lib/logsServidor.js`) |
| Mundos, mods, plugins, configuración, `.jar`, `logs/` y `backups/` | Disco: `servers/<id>`, montado como `/data` en `mc-<id>` | El contenedor de Minecraft y el gestor de archivos |
| Invitados y permisos (`accesos_compartidos`) | Azure SQL, sin cambios | Laravel |
| Fragmento de log analizado en un ticket (`mensajes_ticket.log_analizado`) | Azure SQL, sin cambios | Laravel |
| Auditoría (`audit_events`) | MongoDB, sin cambios | Laravel |

Las dos colecciones nuevas van en la misma base de Mongo que la auditoría (`DB_DATABASE_MONGO`), con la misma conexión
(`DB_DSN`). No hace falta ninguna variable nueva. Para pruebas se pueden usar `MONGO_URI_SERVIDORES` y
`MONGO_DB_SERVIDORES`.

## Colección `servidores`

- Campos: `id`, `name`, `edition`, `software`, `version`, `port`, `containerName`, `status`, `limits`, `motd`,
  `createdAt`, `containerId`, `error`, `frozen` y `frozenMotivo`.
- Además: `dueno_uid` (uid de Firebase), `cliente_id` y `suscripcion_id` (Azure SQL). Estos dos los agrega Laravel al
  crear o clonar (`NodeProxyController`); el navegador no los puede mandar.
- Nunca guarda el correo del cliente: es un dato comercial.
- Índices: `id_unico` (id), `puerto_unico` (port, único) y `por_dueno` (dueno_uid).
- Node mantiene una copia en memoria. Las lecturas salen de ahí, y cada escritura va primero a Mongo y después a la
  memoria.
- Las creaciones pasan de a una por un candado (`backend/lib/reserva.js`): capacidad, cupo, puerto y alta se hacen sin
  que otra creación se meta en el medio. El índice único de `port` es la segunda barrera.

## Colección `logs_servidor`

- No se guarda el log en vivo: solo una foto de las últimas 300 líneas (hasta 64 KB) en cuatro momentos:
  - `apagado`: después de detener el servidor (panel, bot, admin o Zona de Hielo);
  - `caida`: el contenedor se detuvo solo, con código anormal o por falta de memoria (`oom`). Lo avisa Docker por eventos;
  - `reinicio`: antes de reiniciar;
  - `mine_ai`: el mismo log que se manda a Mine AI.
- Campos: `servidor_id`, `dueno_uid`, `motivo`, `codigo_salida`, `lineas`, `texto` y `creado_at`.
- Índice TTL `ttl_30_dias` sobre `creado_at`: MongoDB borra solo las fotos de más de 30 días.
- Una foto nunca interrumpe la acción: si Mongo falla, queda un aviso en el log del daemon.

## Modo lectura (MongoDB caído al arrancar)

Después de cada escritura, el daemon guarda una copia en `data/projects.json` (formato viejo, sin correos). Si Mongo no
responde al arrancar:

- Node levanta igual, en modo lectura, con esa copia. `/ping` devuelve `registro: "lectura"`.
- Se puede ver todo y encender, apagar o reiniciar lo que ya existe.
- No se puede crear, clonar, borrar, congelar, cambiar ajustes ni aplicar límites: responden 503 con
  `codigo: "registro_solo_lectura"` antes de tocar Docker.
- Reintenta solo cada 30 segundos; cuando Mongo vuelve, sale del modo lectura sin reiniciar.
- Seguro: si Mongo responde pero está vacío y `projects.json` tiene servidores, falta la migración. Node queda en modo
  lectura y no pisa nada.

## Tabla `servers` de Azure SQL

Queda sin uso: está vacía, nadie la llena y no se borra. Solo la limpia el borrado de un cliente. El vínculo entre un
servidor y su suscripción ahora está en el documento de Mongo (`suscripcion_id`).

## Migración (una sola vez)

`backend/scripts/migrar-projects-a-mongo.js` pasa los servidores de `data/projects.json` a la colección:

```
docker exec minecraft-panel-backend node scripts/migrar-projects-a-mongo.js            # simula, no escribe
docker exec minecraft-panel-backend node scripts/migrar-projects-a-mongo.js --aplicar  # escribe
```

- Quita el correo.
- Nunca pisa un id ni un puerto que ya estén en Mongo.
- No modifica `projects.json`.
- `cliente_id` y `suscripcion_id` quedan en null, porque el archivo no los tiene.

## Pruebas

- Unitarias (`node --test test/*.test.js`): registro, reserva concurrente, modo lectura, fotos del log, detección de
  caídas y migración, con un Mongo falso.
- Integración con un MongoDB real de prueba (`test/integracion-mongo.test.js`; se saltea si no está `MONGO_URI_PRUEBA`):
  - índices reales y TTL;
  - creaciones simultáneas;
  - migración;
  - `server.js` arrancado de verdad, con Mongo arriba y después con Mongo detenido (modo lectura).
