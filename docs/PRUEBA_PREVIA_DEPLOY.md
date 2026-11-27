# Prueba previa al deploy — `fix/bloqueantes-cobro`

Objetivo: probar de punta a punta, con Docker real y SQL Server real, el cobro, el reembolso (total y parcial), el
congelado y descongelado de servidores y los reintentos de `suscripciones:vencer`, antes de tocar producción.

**Dónde:** en la VPS nueva, antes de mover producción ahí. No en el host actual. Ahí corre producción y SQL Server
necesita unos 2 GB de RAM.

**Nunca:** credenciales reales de Mercado Pago, tarjetas reales, la base de producción ni el `core/.env` de producción.

---

## 1. Qué levantar

| Servicio | Origen | Notas |
|---|---|---|
| SQL Server de prueba | `mcr.microsoft.com/mssql/server:2022-latest` | Base vacía `proservers_prueba`. Contraseña SA generada para la prueba |
| `laravel-api` | `core/` de la rama | Con `core/.env.prueba` (ver abajo) |
| `scheduler` | misma imagen que `laravel-api` | Para la prueba, `suscripciones:vencer` se corre a mano |
| `backend` (demonio) | `backend/` de la rama | Monta `docker.sock`: en la VPS de prueba crea contenedores de verdad |
| `proxy` + `frontend` | como en producción | Para entrar al panel y al admin |
| MongoDB | Atlas de prueba o `mongo:7` local | Auditoría (`billing.*`) |

Detalles:

- **Red:** `server.js` crea los contenedores de juego en `minecraft-panel_minecraft-net`. Si en la VPS no hay otra pila, usá
  el mismo `docker-compose.yml`. Si la hay, usá otra VPS.
- **SQL Server:** agregá un `docker-compose.prueba.yml` que solo sume el servicio `mssql` en `minecraft-net`. No publiques
  el puerto 1433 a internet.

```bash
cd ~/Proservers-prueba          # clon de la rama en la VPS, NO el checkout de producción
git checkout fix/bloqueantes-cobro
cp core/.env.example core/.env.prueba
# completar core/.env.prueba (ver sección 2) y apuntar los env_file de compose a .env.prueba
docker compose -f docker-compose.yml -f docker-compose.prueba.yml up -d --build mssql backend laravel-api frontend proxy
docker exec minecraft-panel-laravel php artisan migrate --force
docker exec minecraft-panel-laravel php artisan migrate:status | grep congelar_pendiente   # Ran
```

## 2. Configuración de prueba (`core/.env.prueba`, sin valores reales)

```
APP_ENV=staging
APP_DEBUG=false
DB_CONNECTION=sqlsrv
DB_HOST=mssql
DB_DATABASE=proservers_prueba
DB_USERNAME=sa
DB_PASSWORD=<generada para la prueba>
NODE_SECRET_KEY=<generada para la prueba, distinta de producción>
PAGOS_ACTIVOS=true
MP_MODO=prueba
MP_ACCESS_TOKEN=<TEST-… de un usuario vendedor de prueba de MP>
MP_PUBLIC_KEY=<TEST-…>
MP_WEBHOOK_SECRET=<secreto de la app de prueba>
MP_TASA_ARS=1000
SUSCRIPCION_GRACIA_DIAS=3
SERVER_PACK_HABILITADO=false
NODE_RAM_MB=4096
NODE_RAM_RESERVA_MB=512
```

- **Firebase:** usá un proyecto de Firebase de prueba (o usuarios de prueba en uno aparte), con su propio
  `firebase-adminsdk.json`.
- **Mercado Pago:** usuarios de prueba (vendedor y comprador) y tarjetas de prueba de MP. El webhook de la app de prueba
  apunta a `https://<dominio-de-prueba>/api/webhooks/mercadopago`.

## 3. Datos de prueba

| Dato | Valor |
|---|---|
| Cliente A | `prueba-a@ejemplo.test` (Firebase de prueba), rol `usuario` |
| Cliente B | `prueba-b@ejemplo.test`, rol `usuario` (Zona de Hielo + reembolso) |
| Staff | `ceo-prueba@ejemplo.test` con rol `ceo` y `admin-prueba@ejemplo.test` con rol `admin` (asignar el rol por SQL, sección 5) |
| Plan | `hierro` del seeder, o uno creado desde el admin con precio bajo |
| Servidor | Java `paper`, versión `LATEST`, nombre `Prueba A1` |

## 4. Secuencia de pruebas

Cada paso indica qué hacer, qué esperar y dónde verlo. Las consultas SQL y los comandos están en la sección 5.

| # | Paso | Qué debe pasar | Verificar |
|---|---|---|---|
| 1 | **Alta de plan:** el CEO crea o edita el plan desde el admin | Aparece en `/planes.html` con su precio | `SELECT * FROM planes` |
| 2 | **Compra de prueba:** el cliente A compra el plan con Mercado Pago (tarjeta de prueba aprobada) | El webhook pasa el pago a `completado` y la suscripción a `activa` con vencimiento a +ciclo. Llega el comprobante | Q1, Q2. Log de Laravel sin errores. Auditoría `mercadopago.notificacion` con `resultado=activado` |
| 3 | **Reenvío del webhook:** desde el panel de MP, reenviar la misma notificación | `repetido`: el vencimiento no cambia | Q2 igual que antes |
| 4 | **Crear servidor:** el cliente A crea `Prueba A1` | El contenedor `mc-<id>` corre. En el entorno no aparece `CF_API_KEY` | `docker inspect mc-<id> --format '{{json .Config.Env}}' \| grep -c CF_API_KEY` → `0` |
| 5 | **Server Pack:** elegir un modpack de CurseForge al crear | 422 "Server Pack … no está disponible por ahora". No se crea ningún contenedor | `docker ps` sin un contenedor nuevo |
| 6 | **Reembolso total desde el admin:** el CEO reembolsa el pago del paso 2 sin monto | 201. Pago `reembolsado`, suscripción `reembolsada`, `congelar_pendiente_desde` NULL. Los contenedores quedan detenidos con `frozen:true, frozenMotivo:'reembolso'` | Q1, Q2, D1, `docker ps -a` (Exited) |
| 7 | **Webhook reenviado tras el reembolso:** reenviar la notificación del paso 2 | Nada cambia. Log: "Aviso de pago aprobado sobre un pago ya devuelto: se ignora" | Q1, Q2, log de Laravel |
| 8 | **Volver a pagar:** el cliente A compra de nuevo | Suscripción nueva `activa`. El demonio recibe un descongelado con `motivo:'reembolso'`. Los contenedores arrancan y `frozen` vuelve a false | Q2, D1, `docker ps` |
| 9 | **Reembolso parcial desde el admin:** el CEO reembolsa 1 USD del pago del paso 8 | Igual que el paso 6: la suscripción queda `reembolsada` y los servidores congelados | Q1, Q2, D1 |
| 10 | **Reembolso del cliente:** cliente nuevo C (compra igual que el paso 2). Llamar `POST /api/payments/<id>/refund` con su token (no hay botón en el panel: el cliente usa el ticket de Arrepentimiento) | 202 `congelado_pendiente:false`. Los servidores **no** se borran: quedan congelados | Q2, D1, carpeta `servers/<id>` intacta |
| 11 | **Congelado fallido y reintento:** con un cliente D pagado, `docker stop minecraft-panel-backend`, reembolsar desde el admin y después `docker start minecraft-panel-backend` | El reembolso responde igual. `congelar_pendiente_desde` queda con fecha. Al correr el scheduler queda NULL y los servidores congelados | Q2 antes y después. S1: "Reembolsos pendientes de congelar: 1 · fallos: 0". Auditoría `billing.servers.frozen_by_refund` |
| 12 | **Idempotencia:** correr S1 de nuevo | "Reembolsos pendientes de congelar: 0". El demonio no recibe llamadas | Log del backend sin un `/api/admin/freeze` nuevo |
| 13 | **Descongelado fallido y reintento:** con D reembolsado, `docker stop minecraft-panel-backend`, D vuelve a pagar y después `docker start …` | Suscripción nueva `activa`. `descongelar_pendiente_desde` queda con fecha en la reembolsada. S1 la resuelve: NULL y servidores arrancados | Q2, D1, S1: "pendientes de descongelar: 1 · fallos: 0" |
| 14 | **Zona de Hielo + reembolso:** el admin congela al cliente B (pagado). El CEO reembolsa su pago desde el admin. El admin lo saca de Zona de Hielo | Los servidores de B **siguen congelados** (`frozenMotivo:'reembolso'`) porque B no tiene plan vigente | D1, `docker ps -a` |
| 15 | **Zona de Hielo con otro plan vigente:** B compra un plan nuevo mientras está en Zona de Hielo (pagar en MP antes de congelarlo, o el CEO le asigna el plan). El admin lo saca de Zona de Hielo | Se liberan todos sus servidores | D1 |
| 16 | **Simulacro:** S2 | Lista lo que haría sin llamar al demonio | Salida del comando, log del backend sin llamadas |

## 5. Comandos y consultas

```sql
-- Q1 pagos del cliente
SELECT p.id, p.estado, p.monto, p.fecha_transaccion, p.suscripcion_id
FROM pagos p JOIN suscripciones s ON s.id = p.suscripcion_id
WHERE s.cliente_id = (SELECT id FROM clientes WHERE email = 'prueba-a@ejemplo.test') ORDER BY p.id;

-- Q2 suscripciones del cliente
SELECT id, estado, fecha_vencimiento, trial_ends_at, congelar_pendiente_desde, descongelar_pendiente_desde
FROM suscripciones WHERE cliente_id = (SELECT id FROM clientes WHERE email = 'prueba-a@ejemplo.test') ORDER BY id;

-- rol de staff para las cuentas de prueba
UPDATE clientes SET role = 'ceo' WHERE email = 'ceo-prueba@ejemplo.test';
```

```bash
# D1 estado de congelado en el demonio (uid de Firebase del cliente de prueba)
docker exec minecraft-panel-backend node -e "const d=require('./data/projects.json');console.log(JSON.stringify((d['<uid>']||{}).servers?.map(s=>({id:s.id,frozen:!!s.frozen,motivo:s.frozenMotivo||null}))))"

# S1 corrida real del scheduler / S2 simulacro
docker exec minecraft-panel-laravel php artisan suscripciones:vencer
docker exec minecraft-panel-laravel php artisan suscripciones:vencer --dry-run

# logs
docker logs --since 10m minecraft-panel-backend
docker exec minecraft-panel-laravel tail -n 100 storage/logs/laravel.log
```

## 6. Criterio de aprobación

- Los 16 pasos dan el resultado esperado.
- Ningún cliente reembolsado sin plan vigente queda con contenedores `Up` (revisar con `docker ps` y D1).
- Ninguna carpeta `servers/<id>` se borró.
- `php artisan test` y `node --test 'test/*.test.js'` en verde sobre el commit que se va a desplegar.
