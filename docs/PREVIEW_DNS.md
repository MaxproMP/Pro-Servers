# Vista previa de planes: DNS y publicación

La vista previa es una copia estática (portada, planes y checkout) con los precios de borrador de
`core/config/planes.php`. No cobra, no llama a Laravel ni a Firebase, pide usuario y contraseña, y no se indexa.
Se genera con `python3 tools/preview/generar.py` y se verifica con `python3 tools/preview/verificar.py`.
La carpeta `preview/` está en `.gitignore`.

## 1. Registro en Cloudflare (lo crea Máximo)

| Campo | Valor |
|---|---|
| Tipo | `CNAME` |
| Nombre | `preview` (queda `preview.professional-servers.com.ar`) |
| Destino | `professional-servers.com.ar` |
| Proxy | **Activado** (nube naranja) |
| TTL | Auto |

Notas:

- El CNAME al dominio raíz apunta al mismo servidor de origen que el sitio, sin escribir la IP.
- Con el proxy activado, el certificado lo da Cloudflare y la IP del servidor no queda expuesta.
- El certificado de origen actual (`ssl/origin.crt`) es para `professional-servers.com.ar` y no incluye
  subdominios. Funciona si el modo SSL/TLS de Cloudflare es **Full**. Si es **Full (strict)**, hay que emitir un
  certificado de origen de Cloudflare para `*.professional-servers.com.ar` antes de publicar.
- No hace falta tocar reglas de caché: nginx responde `Cache-Control: no-store`.

## 2. Publicar la carpeta (después de confirmar el DNS)

No se hizo nada de esto. Cambia el contenedor `nginx` de producción, así que va con su propia confirmación.

1. Generar y verificar en el worktree:
   ```bash
   cd ~/wt-bloqueantes
   python3 tools/preview/generar.py && python3 tools/preview/verificar.py
   ```
2. Copiar `preview/` al servidor, fuera de `frontend/`, por ejemplo a `~/Proservers/preview/`. No commitearla.
3. Agregar tres volúmenes de solo lectura al servicio `nginx` en `docker-compose.yml`. `nginx.conf` no cambia:
   ```yaml
   - ./preview/sitio:/usr/share/nginx/preview:ro
   - ./preview/nginx-preview.conf:/etc/nginx/conf.d/preview.conf:ro
   - ./preview/.htpasswd-local:/etc/nginx/preview.htpasswd:ro
   ```
   `.htpasswd-local` se generó con permisos 600. Los workers de nginx tienen que poder leerlo: `chmod 644` o
   `chown 101:101` (el usuario `nginx` de `nginx:alpine`).
4. `docker compose up -d nginx` y después `docker exec <contenedor nginx> nginx -t`.
5. Comprobar:
   - `curl -I https://preview.professional-servers.com.ar/` responde 401.
   - Con usuario y contraseña responde 200 y trae `X-Robots-Tag: noindex, nofollow`.
   - El sitio principal sigue igual.
6. Para sacarla: quitar los tres volúmenes, `docker compose up -d nginx`, y borrar el registro DNS.

## Medios de pago y sesión

- `preview/config-pagos.json` (fuera de git, permisos 600) decide qué muestra el checkout de la vista previa. Lo
  completa Máximo a mano, nunca desde `core/.env`:
  - `transferencia.mostrar`, con `alias`, `cbu` (22 dígitos) y `titular`;
  - `uala.mostrar`, con `ualaLinkEjemplo` opcional (una URL `https://` que se muestra como texto y no se abre).
    Las credenciales de Ualá nunca van acá.

  Con `mostrar: false` el medio aparece como "Próximamente". Transferencia con `mostrar: true` y algún dato vacío no
  aparece; Ualá con `mostrar: true` aparece aunque no haya link. Nada
  se cobra ni se crea: el botón queda en "Vista previa, no disponible".
- Sesión: cada carga (recarga, otra página u otra pestaña) pide usuario y contraseña, y 5 minutos sin actividad
  devuelven al pedido de credenciales. Para eso la página, ya cargada, pide `/salir` con credenciales inválidas y el
  navegador olvida las guardadas. Imágenes, video, fuentes, CSS/JS y traducciones se sirven sin contraseña: son los
  mismos archivos del sitio público. El HTML y `/data/` siguen protegidos.
- Después de regenerar `preview/` en el servidor hay que recrear el `proxy`
  (`docker compose -p proservers up -d --no-deps proxy`): hasta entonces los montajes siguen apuntando a los archivos
  viejos.

## Credenciales

- Usuario: `revision`.
- La contraseña está en `preview/.credenciales-local` (permisos 600, fuera de git).
- El hash está en `preview/.htpasswd-local` (SHA-512 crypt).
- Para cambiarla:
  ```bash
  openssl passwd -6 -stdin
  ```
  Pegá la contraseña, Enter y Ctrl-D, y reemplazá la línea `revision:<hash>`.
