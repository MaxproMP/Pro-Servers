# Runbook de deploy — `fix/bloqueantes-cobro`

Solo escrito: nada de esto se ejecutó. Seguilo en orden y frená en el primer paso que no dé lo esperado (paso 8).

Convenciones:

- `P=~/Proservers` es el checkout de producción. `core/` está **montado en vivo** en `laravel-api` y en `scheduler`: el
  código de Laravel cambia en cuanto cambia el checkout, sin rebuild. Por eso la migración va antes del merge.
- `SHA_REVISADO` es el commit de la rama que pasó la revisión y la prueba previa (`docs/PRUEBA_PREVIA_DEPLOY.md`).
- `FECHA=$(date +%Y%m%d)`.
- Requisito: la prueba previa aprobada, y `php artisan test` y los tests de Node en verde sobre `SHA_REVISADO`.

## 1. Verificar versiones

```bash
cd $P
git fetch --all
git rev-parse --short main                         # c3a38c7
git rev-parse --short fix/bloqueantes-cobro        # SHA_REVISADO
git merge-base --is-ancestor main fix/bloqueantes-cobro && echo "fast-forward OK"
git status --short                                 # solo cambios conocidos (hoy: frontend/index.html del selector de idioma)
```

Si `main` no está en `c3a38c7`, o el merge no es fast-forward, frená y revisá.

`frontend/index.html` tiene un cambio sin commitear (el selector de idioma ya publicado). La rama no lo toca, así que no
bloquea el merge, pero conviene commitearlo antes.

## 2. Puntos de rollback

```bash
# imágenes actuales
docker tag proservers-backend:latest     proservers-backend:rollback-pre-bloqueantes-$FECHA
docker tag proservers-laravel-api:latest proservers-laravel-api:rollback-pre-bloqueantes-$FECHA
docker images | grep rollback-pre-bloqueantes-$FECHA            # deben aparecer las dos

# base de servidores del demonio (frozen / frozenMotivo)
cp -p $P/data/projects.json $P/data/projects.json.pre-bloqueantes-$FECHA

# SQL Server: copia antes de migrar
#   - SQL administrado (Azure SQL u otro): restore point / snapshot desde el proveedor, anotar la hora exacta.
#   - SQL Server propio:  BACKUP DATABASE [<base>] TO DISK = N'/var/opt/mssql/backup/pre-bloqueantes-<FECHA>.bak' WITH COPY_ONLY, INIT;
```

Nunca borrar tags `rollback-*`.

## 3. Demonio (`backend`) primero

El demonio nuevo es compatible con el Laravel actual: `motivo` y `conservarReembolso` son opcionales y, sin ellos, el
congelado funciona como siempre. Lo inverso no vale: un Laravel nuevo con el demonio viejo liberaría servidores de
reembolsados. Por eso el demonio va primero.

```bash
# se construye desde la rama sin tocar todavía el checkout de producción
git -C $P worktree add /tmp/deploy-bloqueantes fix/bloqueantes-cobro
docker build -t proservers-backend:latest /tmp/deploy-bloqueantes/backend
cd $P && docker compose up -d --no-deps --no-build backend
docker ps --filter name=minecraft-panel-backend --format '{{.Status}}'      # Up
docker logs --since 2m minecraft-panel-backend                               # sin errores de arranque
curl -fsS https://www.professional-servers.com.ar/ping                      # OK
```

## 4. Migración (antes del código de Laravel)

Es aditiva (dos columnas nullable en `suscripciones`) y el código actual la ignora. En SQL Server, `ADD` de una columna
nullable sin default solo cambia metadatos: toma un bloqueo de esquema muy breve, no reescribe la tabla.

```bash
cd $P
git checkout fix/bloqueantes-cobro -- core/database/migrations/2026_11_22_000001_add_congelar_pendiente_to_suscripciones_table.php
docker exec minecraft-panel-laravel php artisan migrate --force
docker exec minecraft-panel-laravel php artisan migrate:status | grep 2026_11_22_000001   # Ran
```

(`git checkout <rama> -- <archivo>` deja el archivo en el índice con el mismo contenido que trae la rama: el merge del
paso 5 no choca.)

## 5. Laravel

```bash
cd $P
git checkout main
git merge --ff-only fix/bloqueantes-cobro
git rev-parse --short HEAD                          # SHA_REVISADO
docker exec minecraft-panel-laravel php artisan optimize:clear
docker compose restart laravel-api                  # vacía la opcache de php-fpm
curl -fsS https://www.professional-servers.com.ar/api/ | head -c 200    # JSON de estado
docker exec minecraft-panel-laravel tail -n 50 storage/logs/laravel.log # sin errores nuevos
git worktree remove /tmp/deploy-bloqueantes
```

## 6. Scheduler

```bash
cd $P
docker compose up -d --no-build scheduler
docker exec minecraft-panel-scheduler php artisan schedule:list           # suscripciones:vencer · 03:00 America/Argentina/Buenos_Aires
docker exec minecraft-panel-scheduler id                                  # uid=33 gid=33
docker exec minecraft-panel-scheduler php artisan suscripciones:vencer --dry-run
```

El dry-run tiene que listar solo lo esperable. Si listaría congelar a clientes que pagan, frená (paso 8) **antes de las
03:00**.

## 7. Pruebas de humo

1. `curl -fsS https://www.professional-servers.com.ar/ping` → OK.
2. Login con una cuenta de staff. El panel y el admin cargan.
3. **Alta de plan:** en el admin, abrir Planes y guardar un plan sin cambios. Responde 200.
4. **Reembolso de prueba**, sin dinero real, con una cuenta de prueba propia:
   - el admin registra un "pago manual" chico sobre la suscripción de la cuenta de prueba;
   - el CEO lo reembolsa desde Contabilidad;
   - debe quedar: pago `reembolsado`, suscripción `reembolsada` con `congelar_pendiente_desde` NULL, y los servidores
     de la cuenta detenidos con `frozenMotivo:'reembolso'` (comando D1 de la prueba previa).
5. Crear un servidor normal con la cuenta de prueba: no lleva `CF_API_KEY`
   (`docker inspect mc-<id> --format '{{json .Config.Env}}' | grep -c CF_API_KEY` → 0).

## 8. Rollback

Hacé rollback si pasa cualquiera de estas cosas:

- `/ping` o `/api/` fallan;
- aparecen errores 500 nuevos en `laravel.log`;
- la migración falla;
- el dry-run quiere congelar clientes con plan vigente;
- los servidores de un cliente que paga quedan detenidos;
- falla la prueba de humo del reembolso.

Va en orden inverso. **Primero la migración, con el archivo todavía presente.**

```bash
cd $P
docker compose stop scheduler

# a) base (solo si se llegó al paso 4)
docker exec minecraft-panel-laravel php artisan migrate:rollback --step=1 --force
docker exec minecraft-panel-laravel php artisan migrate:status | grep 2026_11_22_000001   # Pending

# b) código de Laravel (solo si se llegó al paso 5)
git checkout main
git reset --keep c3a38c7          # --keep: falla en vez de pisar cambios locales sin commitear
git status --short                # si quedó el archivo de la migración en el índice: git restore --staged --worktree <archivo>
docker exec minecraft-panel-laravel php artisan optimize:clear
docker compose restart laravel-api

# c) demonio
docker tag proservers-backend:rollback-pre-bloqueantes-$FECHA proservers-backend:latest
docker compose up -d --no-deps --no-build backend

# d) scheduler con el código anterior
docker compose up -d --no-build scheduler

curl -fsS https://www.professional-servers.com.ar/ping
```

Notas:

- El `projects.json` viejo **no** se restaura salvo que esté corrupto. Los campos `frozenMotivo` que queden no molestan
  al demonio anterior, y restaurarlo pisaría servidores creados después del deploy.
- Las suscripciones que quedaron `reembolsada` siguen fuera de `vigentes()` también con el código anterior.
- Si el rollback de la migración falla, restaurá la copia del paso 2 y avisá antes de reintentar.

## 9. Variables de Mercado Pago (las cargás vos, en `core/.env`)

Orden:

1. **Durante todo este deploy:** `PAGOS_ACTIVOS=false`. El checkout responde 503 y los botones muestran "Próximamente".
2. **Después del paso 7 aprobado**, cargar las credenciales nuevas (las anteriores se pegaron en un chat y hay que
   rotarlas):
   - `MP_MODO=productivas`
   - `MP_ACCESS_TOKEN=APP_USR-…`
   - `MP_PUBLIC_KEY=APP_USR-…`
   - `MP_WEBHOOK_SECRET=…`
   - `MP_TASA_ARS=…`

   En el panel de MP, el webhook apunta a `https://www.professional-servers.com.ar/api/webhooks/mercadopago`.
3. Los contenedores leen `env_file` al crearse, así que hay que recrearlos:
   `docker compose up -d --force-recreate --no-build laravel-api scheduler`.
   El demonio también lee `core/.env`, pero no usa variables de MP.
4. Verificar con `PAGOS_ACTIVOS` todavía en `false`:
   `docker exec minecraft-panel-laravel php artisan tinker --execute="echo config('services.mercadopago.modo');"` → `productivas`.
   El token no se imprime.
5. Pasar `PAGOS_ACTIVOS=true` y recrear igual que en el punto 3. `GET /api/checkout/pasarelas` muestra `mercadopago: true`.
6. Hacer un cobro real mínimo con una cuenta propia, verificar que se activa, reembolsarlo desde el admin y devolver el
   dinero en la consola de MP.
7. Si algo falla: `PAGOS_ACTIVOS=false` y recrear. Es el interruptor de corte inmediato y no requiere rollback de código.

## 10. Cuando se despliegue `feature/metodos-pago` (no incluido en los pasos 1–9)

Misma secuencia (rollback, migración antes del código, Laravel, scheduler), con estos agregados:

1. **Antes:** confirmar los precios de `core/config/planes.php` (hoy son borrador) y dejar en `core/.env`
   `TRANSFERENCIA_HABILITADA=false`, `MP_TRANSFERENCIA_HABILITADA=false` y `UALA_HABILITADO=false` (o sin definir). Guía de habilitación: `docs/HABILITAR_PAGOS.md`.
2. **Migración:** `2026_11_23_000001_add_transferencia_y_pasarelas_to_pagos_table` (cinco columnas nullable en `pagos`).
   Rollback: `migrate:rollback --step=1`.
3. **Laravel:** después del `optimize:clear`, aplicar el catálogo a la tabla `planes`:
   ```bash
   docker exec minecraft-panel-laravel php artisan planes:sincronizar --dry-run   # revisar qué cambia
   docker exec minecraft-panel-laravel php artisan planes:sincronizar
   ```
   Cambia el precio de la tabla (MRR del Panel Admin) y la visibilidad; RAM, CPU, disco y jugadores ya coinciden. Para
   volver atrás, restaurar `config/planes.php` anterior y correrlo de nuevo.
4. **Scheduler:** `schedule:list` tiene que mostrar también `pagos:vencer-transferencias` (cada hora).
5. **Humo:** `/api/plans` devuelve los precios nuevos y Netherite/Ghost Warrior con `estado: solo_cotizar`;
   con `PAGOS_ACTIVOS=true`, `/api/checkout/pasarelas` muestra `estados` con solo `mercadopago` y `tarjeta` en `activo`.
