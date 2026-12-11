# Acceso a MongoDB desde la VPS (propuesta, NO aplicada)

## Cómo está expuesto hoy (verificado el 2026-12-11, solo lectura)

- No hay MongoDB propio: no figura en `docker-compose.yml`, no hay contenedor y nada escucha en 27017 en la VM.
- Laravel tiene conexiones abiertas a 3 nodos en IPs públicas, puerto 27017: `52.184.144.35`, `52.184.144.36`,
  `52.184.149.188`. Es el clúster administrado (MongoDB Atlas según `CLAUDE.md`). No pude confirmar el proveedor por DNS
  inverso, y la lista de acceso del clúster no se ve desde la VM.
- Por lo tanto, quién puede conectarse lo decide la **lista de acceso por IP del clúster** (Atlas → Network Access), más
  usuario y contraseña. No hay ningún firewall ni bind propio que tocar.

## Por qué no se puede autorizar la IP de Tailscale (100.74.32.58)

El clúster está en internet: la VPS le llega por su salida pública, no por Tailscale. El clúster ve `212.28.178.127`,
nunca `100.74.32.58`. Una regla con la IP de Tailscale no dejaría entrar a nadie.

## Cambio propuesto (para aplicar a mano, con OK)

1. **Lista de acceso del clúster:** agregar solo la IP pública de la VPS, con comentario.
   ```
   atlas accessLists create 212.28.178.127/32 --type ipAddress --comment "VPS demonio Node" --projectId <ID_PROYECTO>
   ```
   (o en la consola: Network Access → Add IP Address → `212.28.178.127/32`). Revisar que no haya `0.0.0.0/0`.
   Cuando el demonio deje la VM, quitar la IP de la VM si solo la usaba Node (Laravel sigue necesitándola).
2. **Usuario propio para el demonio:** `readWrite` solo sobre la base de la aplicación (colecciones `servidores`,
   `logs_servidor`, `audit_events`). En la VPS va en `MONGO_URI_SERVIDORES` y `MONGO_DB_SERVIDORES`, así no se copia
   `DB_DSN` de `core/.env` a otra máquina.
3. **Al arrancar en la VPS**, el demonio reemplaza el índice `puerto_unico` por `host_puerto_unico` (único por
   `host` + `port`). Es un cambio de índice, no de datos. Si la colección ya tiene servidores, revisar antes que no
   haya dos con el mismo `host` y `port`.

## Alternativa si se quiere tráfico solo por Tailscale

Requiere un MongoDB propio (o un proxy) dentro de la red Tailscale, escuchando solo en su IP. Es otro proyecto: hoy los
datos viven en el clúster administrado.
