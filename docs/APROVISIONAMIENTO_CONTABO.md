# Aprovisionamiento de nodos en Contabo (diseño, sin implementar)

Estado: investigación del 2026-11-23. No se compró ni contrató nada. No hay código que llame a Contabo.

## 1. ¿Existe una API pública? Sí

Fuente: documentación oficial, https://api.contabo.com/ . La especificación OpenAPI viene embebida en la página (Redoc,
versión `1.0.0`, servidor `https://api.contabo.com`); de ahí salen los métodos, rutas y campos de esta tabla.

| Operación | Método y ruta | Cuerpo obligatorio |
|---|---|---|
| Crear instancia | `POST /v1/compute/instances` (`createInstance`) | `period` (meses: 1, 12 o 24). Opcionales: `imageId` (por defecto Ubuntu 22.04), `productId` (por defecto `V153`), `region` (por defecto `EU`), `sshKeys`, `rootPassword`, `userData` (cloud-init), `displayName`, `defaultUser`, `addOns`, `license`, `applicationId` |
| Listar / ver | `GET /v1/compute/instances`, `GET /v1/compute/instances/{instanceId}` | — |
| Encender | `POST /v1/compute/instances/{instanceId}/actions/start` | — |
| Apagar (corte) | `POST /v1/compute/instances/{instanceId}/actions/stop` | — ("like powering off a real server… data may be lost") |
| Apagado ordenado | `POST /v1/compute/instances/{instanceId}/actions/shutdown` | — (evento ACPI al sistema) |
| Reiniciar | `POST /v1/compute/instances/{instanceId}/actions/restart` | — |
| Reinstalar | `PUT /v1/compute/instances/{instanceId}` (`reinstallInstance`) | `imageId`. Opcionales: `sshKeys`, `rootPassword`, `userData`, `defaultUser`, `applicationId` |
| Cancelar | `POST /v1/compute/instances/{instanceId}/cancel` | — |

**Autenticación** (misma página, "Getting Started"): OAuth2, `POST https://auth.contabo.com/auth/realms/contabo/protocol/openid-connect/token`
con `grant_type=password`, `client_id`, `client_secret`, `username` (correo del panel de cliente) y `password` (una
"API Password" que se define en el panel). Las cuatro se obtienen en https://my.contabo.com/api/details . Cada llamada
lleva `Authorization: Bearer <access_token>` y el header `x-request-id` (UUID v4), marcado como obligatorio.

Además, el centro de ayuda confirma que la API sirve para "ordering, managing and canceling" VPS:
https://help.contabo.com/support/solutions/articles/103000271037-can-i-re-sell-contabo-products-

**No confirmado:** si `createInstance` cobra en el momento (la doc no lo dice; hay que asumir que crea un contrato
con el `period` pedido), los límites de tasa (solo documenta la respuesta 429), y qué `productId` corresponde a cada
tamaño que queremos (la tabla de la doc lista "Cloud VPS 4 … 18", `V153`–`V158`).

## 2. Diseño del módulo (cuando se decida implementarlo)

Principio: Contabo solo maneja **máquinas** (nodos). Los clientes y sus servidores se siguen manejando con el demonio
Node que ya existe en cada nodo. Congelar a un cliente **nunca** apaga una VPS.

**Datos (SQL Server, 3FN):**

- `nodos`: `id`, `proveedor` (`contabo`), `instancia_id`, `product_id`, `region`, `ip`, `daemon_url`, `daemon_secreto`
  (cifrado con `encrypted` de Eloquent), `ram_mb`, `cpu`, `disco_gb`, `estado` (`provisionando`, `activo`, `drenando`,
  `apagado`, `error`), timestamps.
- `servers.nodo_id` → `nodos.id` (`ON DELETE RESTRICT`). El servidor sigue colgando de su suscripción (1:1); el nodo
  dice dónde corre.

**Servicio `ContaboService`** (mismo patrón que `UalaService`): token cacheado hasta un minuto antes de vencer,
`x-request-id` nuevo por llamada, `Http::timeout()`, credenciales `CONTABO_CLIENT_ID`, `CONTABO_CLIENT_SECRET`,
`CONTABO_API_USER`, `CONTABO_API_PASSWORD` en `core/.env`, y flag `CONTABO_HABILITADO=false`. Tests solo con `Http::fake()`.

**Crear nodo** (acción del CEO en el Panel Admin, con confirmación porque genera un contrato):
1. `createInstance` con `productId`, `region`, `period=1`, `sshKeys` y `userData` (cloud-init que instala Docker, baja
   la imagen del demonio y escribe su secreto). Se guarda la fila en `nodos` con estado `provisionando`.
2. Un job consulta `GET /v1/compute/instances/{id}` hasta que esté en marcha, después `GET {daemon_url}/ping` (que ya
   devuelve `ramTopeMb` y `cpuTope`). Si responde, pasa a `activo`; si no, `error` y aviso al staff.

**Agregar un cliente a un nodo:** al desplegar (`/api/project/create`), Laravel elige el nodo `activo` con capacidad
libre según `/ping` y llama al demonio **de ese nodo**. Hoy el demonio es uno solo: hace falta pasar de una URL fija a
`nodos.daemon_url`.

**Congelar / descongelar:** igual que hoy (`/api/admin/freeze` y `aplicarCongelado` del demonio), pero Laravel envía el
pedido al demonio de cada nodo donde el cliente tenga servidores. Los reintentos y el marcador `*_pendiente_desde` no
cambian.

**Mantenimiento de nodo:** `drenando` (no recibe servidores nuevos) → `shutdown` → `start`/`restart`; `reinstall` solo
con el nodo vacío. `cancel` solo manual.

## 3. Hasta tener el nodo: aprovisionamiento manual

1. Contratar la VPS desde el panel de Contabo (lo hace el dueño).
2. Instalar Docker y el demonio con el mismo `docker-compose` del repo; definir `NODE_SECRET_KEY`.
3. Verificar `GET /ping` (`ramTopeMb`, `cpuTope`) y cargar la URL del demonio en `core/.env`.

## 4. Términos de uso de los proveedores

### Contabo

- **Términos y condiciones:** https://contabo.com/en/legal/terms-and-conditions/ (y `/en-us/`, `/es/`) responden 403 a
  la lectura automática. **No pude leer las cláusulas**: no hay cita de juegos, uso justo ni recursos compartidos.
- **Reventa** (centro de ayuda, URL de la sección 1): "It is possible to resell Contabo products without any special
  agreement." y "You can start reselling VPS and Dedicated Servers immediately without any special confirmations." No
  hay programa de revendedores ni descuentos.
- **Contenido / uso** (https://help.contabo.com/en/support/solutions/articles/103000271238-are-there-any-restrictions-on-the-content-allowed-on-my-server-):
  "Contabo servers are unmanaged root servers." y "As long as there are no violations against German law or Contabo's
  Terms of Service (ToS), there are no controls on for what you use your server for." Las quejas de abuso no
  resueltas a tiempo terminan en suspensión.
- **Juegos:** no encontré mención. Falta leer los T&C a mano.

### OVHcloud

Documentos descargados desde https://www.ovhcloud.com/en/terms-and-conditions/contracts/ (PDF):

- **General Terms of Services**, versión del 17-01-2025 (el PDF que sirve ese enlace corresponde a OVH Hosting Inc.,
  Canadá; hay que confirmar la versión de la entidad con la que se contrate).
  - Art. 3.5 (uso correcto): "crypto-currency mining, denial-of-service attacks, video game bots, traffic exchanges
    (Hitleap, Jingling, etc.), and Black Hat SEO … are strictly prohibited." Prohíbe **bots** de videojuegos, no
    servidores de juego. También exige no "lead to a degradation in the performance of services provided to other
    OVHcloud clients".
  - Art. 10.6 (terceros): "If the Client uses the Services on behalf of third parties, or authorizes third parties to
    use the Services, the Client undertakes, prior to their use, to communicate to them and have them validate the
    contractual conditions of OVHcloud…". La reventa está permitida con ese requisito, y el cliente responde por sus
    usuarios.
  - Art. 14.4: "The Client is the only Party having a contractual relationship with Users and is responsible for the
    relationship it maintains with them."
- **Condiciones particulares VPS** (versión del 10-04-2025): los recursos del host "are shared by the various VPS
  belonging to different clients", y el cliente "agrees to not use the VPS Service in a way that is detrimental to
  other OVHcloud clients or that harms the reputation of the Host Server's IP address".
- **Condiciones particulares de servidores dedicados** (versión del 03-06-2024), art. 2.1: RAM, disco y CPU "are fully
  allocated to the Client. Network resources, especially bandwidth, are shared."
- **Juegos:** ningún contrato los prohíbe; OVHcloud vende una gama "Game" de servidores dedicados con protección DDoS
  para juegos (https://www.ovhcloud.com/en/bare-metal/game/).

Conclusión: con OVHcloud, los servidores de Minecraft y la reventa están permitidos con condiciones (trasladar sus
términos a los clientes, responder por ellos, no degradar a otros clientes en VPS). Con Contabo, la reventa está
permitida, pero falta leer los T&C para confirmar juegos y uso justo de CPU.
