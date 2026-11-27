#!/usr/bin/env python3
"""Genera preview/: copia estática de la portada (landing-v2), planes.html y checkout.html para revisar los planes.

- Los precios salen de core/config/planes.php (leído con `php`), con el mismo cálculo que App\\Support\\Catalogo.
- Las páginas leen /data/planes.json; no llaman a Laravel, ni a Firebase, ni al demonio.
- El checkout no cobra: el botón de pago queda deshabilitado ("Vista previa, no disponible").
- Transferencia y Ualá Bis se muestran según preview/config-pagos.json (fuera de git, lo completa Máximo a mano;
  nunca sale de core/.env). mostrar=false: "Próximamente". Transferencia con mostrar=true y algún dato vacío: no
  se muestra. Ualá con mostrar=true: disponible (ualaLinkEjemplo es opcional).
- Cada página lleva <meta name="robots" content="noindex, nofollow"> y el aviso de vista previa.
- Sesión: cada carga pide usuario y contraseña (en cualquier pestaña) y 5 minutos sin actividad expulsan (SESION).

Uso (desde la raíz del repo):  python3 tools/preview/generar.py
preview/ está en .gitignore: no se commitea.
"""
import json
import re
import shutil
import subprocess
import sys
from datetime import datetime, timezone
from decimal import ROUND_HALF_UP, Decimal
from pathlib import Path

RAIZ = Path(__file__).resolve().parents[2]
FRONT = RAIZ / 'frontend'
SALIDA = RAIZ / 'preview'
SITIO = SALIDA / 'sitio'
AVISO = 'Vista previa, precios sujetos a confirmación'
DOMINIO = 'preview.professional-servers.com.ar'
CONFIG_PAGOS = SALIDA / 'config-pagos.json'
PLANTILLA_PAGOS = {
    'transferencia': {'mostrar': True, 'alias': '', 'cbu': '', 'titular': ''},
    'uala': {'mostrar': True, 'ualaLinkEjemplo': ''},
}


def leer_config() -> dict:
    """config/planes.php es un `return [...]` sin env(): se evalúa con php y se pasa a JSON."""
    php = 'echo json_encode(require $argv[1], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);'
    out = subprocess.run(['php', '-r', php, str(RAIZ / 'core/config/planes.php')], check=True, capture_output=True, text=True).stdout
    return json.loads(out)


def descuentos() -> dict:
    src = (RAIZ / 'core/app/Http/Controllers/CheckoutController.php').read_text()
    m = re.search(r'const DESCUENTOS = \[([^\]]+)\]', src)
    return {int(k): int(v) for k, v in re.findall(r'(\d+)\s*=>\s*(\d+)', m.group(1))}


def trial() -> tuple:
    src = (RAIZ / 'core/config/services.php').read_text()
    m = re.search(r"'trial' => \[\s*'dias' => (\d+),\s*'planes' => \[([^\]]*)\]", src)
    return int(m.group(1)), re.findall(r"'([a-z-]+)'", m.group(2))


def r2(x) -> float:
    """round() de PHP (mitad hacia arriba) a dos decimales."""
    return float(Decimal(str(x)).quantize(Decimal('0.01'), rounding=ROUND_HALF_UP))


def catalogo(cfg: dict) -> list:
    """Misma salida que Catalogo::publico() (sin el id de la tabla planes, que acá no existe)."""
    desc, (_, prueba) = descuentos(), trial()
    planes = []
    for nombre, p in cfg.items():
        if p.get('estado') not in ('publicado', 'solo_cotizar', 'oculto') or p['estado'] == 'oculto':
            continue
        venta = p['estado'] == 'publicado' and float(p.get('precio_mensual') or 0) > 0 and float(p.get('precio_anual') or 0) > 0
        precios = None
        if venta:
            precios = {str(c): r2(p['precio_anual']) if c == 12 else r2(Decimal(str(p['precio_mensual'])) * c * (1 - Decimal(d) / 100)) for c, d in desc.items()}
        planes.append({
            'id': None, 'nombre': nombre, 'titulo': p.get('titulo', nombre), 'estado': 'publicado' if venta else 'solo_cotizar',
            'memoria_mb': int(p['memoria_mb']), 'cpu_cores': int(p['cpu_cores']), 'almacenamiento_gb': int(p['almacenamiento_gb']),
            'max_jugadores': None if p['max_jugadores'] is None else int(p['max_jugadores']),
            'precio_mensual': r2(p['precio_mensual']) if venta else None, 'precios': precios,
            'prueba': venta and nombre in prueba,
        })
    return planes


def config_pagos() -> dict:
    """Lee preview/config-pagos.json (lo crea vacío si falta) y decide el estado de cada medio en la vista previa.
    Los errores nombran el campo, nunca el valor."""
    if not CONFIG_PAGOS.exists():
        SALIDA.mkdir(exist_ok=True)
        CONFIG_PAGOS.write_text(json.dumps(PLANTILLA_PAGOS, ensure_ascii=False, indent=2) + '\n')
        CONFIG_PAGOS.chmod(0o600)
        print(f'Se creó {CONFIG_PAGOS.relative_to(RAIZ)} vacío: completalo para mostrar transferencia y Ualá Bis.')
    try:
        c = json.loads(CONFIG_PAGOS.read_text())
    except json.JSONDecodeError as e:
        sys.exit(f'{CONFIG_PAGOS.name}: JSON inválido (línea {e.lineno}).')
    t, u = c.get('transferencia') or {}, c.get('uala') or {}
    txt = lambda d, k: str(d.get(k) or '').strip()
    alias, cbu, titular, link = txt(t, 'alias'), txt(t, 'cbu'), txt(t, 'titular'), txt(u, 'ualaLinkEjemplo')
    errores = []
    if alias and not re.fullmatch(r'[A-Za-z0-9.-]{6,20}', alias):
        errores.append('transferencia.alias: 6 a 20 caracteres, letras, números, punto o guion')
    if cbu and not re.fullmatch(r'\d{22}', cbu):
        errores.append('transferencia.cbu: 22 dígitos, sin espacios')
    if titular and (len(titular) > 80 or re.search(r'[<>"`\\]', titular)):
        errores.append('transferencia.titular: hasta 80 caracteres, sin < > " ` ni \\')
    if link and not re.fullmatch(r'https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/?#=&%-]*)?', link) or len(link) > 300:
        errores.append('uala.ualaLinkEjemplo: una URL https:// de hasta 300 caracteres')
    if errores:
        sys.exit(f'{CONFIG_PAGOS.name}:\n  ' + '\n  '.join(errores))
    estado = lambda mostrar, listo: 'proximamente' if mostrar is not True else ('activo' if listo else 'oculto')
    return {
        'transferencia': estado(t.get('mostrar'), bool(alias and cbu and titular)),
        'uala': estado(u.get('mostrar'), True),  # el link de ejemplo es opcional; las credenciales nunca van acá
        'datos': {'transferencia': {'alias': alias, 'cbu': cbu, 'titular': titular}, 'uala': {'link': link}},
    }


def js_json(x) -> str:
    """JSON seguro dentro de <script> (sin '</' ni separadores de línea de JS)."""
    return json.dumps(x, ensure_ascii=False).replace('<', '\\u003c').replace('\u2028', '\\u2028').replace('\u2029', '\\u2029')


def reemplazar(texto: str, viejo: str, nuevo: str, archivo: str) -> str:
    n = texto.count(viejo)
    if n != 1:
        sys.exit(f'{archivo}: se esperaba 1 coincidencia de {viejo[:60]!r} y hay {n}. Revisá el generador.')
    return texto.replace(viejo, nuevo)


BANNER = ('<div role="note" data-preview style="position:fixed;left:12px;bottom:12px;z-index:2147483647;padding:8px 14px;'
          'border-radius:999px;background:#f59e0b;color:#1a1203;font:700 13px/1.2 system-ui,sans-serif;'
          'box-shadow:0 8px 24px rgba(0,0,0,.45)">' + AVISO + '</div>')
META = '<meta name="robots" content="noindex, nofollow">'
# Marco amarillo fijo en toda la pantalla: identifica el modo desarrollo (vista previa), distinto de producción.
MARCO = ('<div aria-hidden="true" data-preview-marco style="position:fixed;inset:0;border:4px solid #facc15;pointer-events:none;'
         'z-index:2147483646"></div><div role="note" data-preview-modo style="position:fixed;top:0;left:50%;transform:translateX(-50%);'
         'z-index:2147483647;padding:3px 12px;border-radius:0 0 8px 8px;background:#facc15;color:#1a1203;'
         'font:800 11px/1.3 system-ui,sans-serif;letter-spacing:.08em;pointer-events:none">MODO DESARROLLO</div>')
INACTIVIDAD_MIN = 5
# La autenticación básica no tiene "cerrar sesión": el navegador guarda la contraseña hasta que se cierra. Al terminar
# de cargar, la página pide /salir con credenciales inválidas a propósito; el navegador descarta las guardadas, así que
# la próxima carga (recarga, otra página u otra pestaña) vuelve a pedirlas. Tras INACTIVIDAD_MIN minutos sin actividad
# la página se recarga y queda en el pedido de credenciales.
SESION = """<script>
/* Vista previa: credenciales en cada carga y expulsión por inactividad (ver SESION en tools/preview/generar.py). */
(() => {
  const LIMITE = __MIN__ * 60 * 1000;
  const olvidar = (luego) => {
    const x = new XMLHttpRequest();
    x.open('GET', '/salir?' + Date.now(), true, 'salir', 'x' + Math.random().toString(36).slice(2));
    x.onloadend = () => { if (luego) luego(); };
    x.send();
  };
  let ultima = Date.now(), fuera = false;
  const expulsar = () => { if (!fuera) { fuera = true; olvidar(() => location.reload()); } };
  ['pointerdown', 'pointermove', 'keydown', 'wheel', 'scroll', 'touchstart'].forEach(e => addEventListener(e, () => { ultima = Date.now(); }, { capture: true, passive: true }));
  const revisar = () => { if (Date.now() - ultima >= LIMITE) expulsar(); };
  setInterval(revisar, 5000);
  document.addEventListener('visibilitychange', revisar);
  addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
  addEventListener('load', () => setTimeout(() => olvidar(), 1500));
})();
</script>""".replace('__MIN__', str(INACTIVIDAD_MIN))


def comun(html: str, archivo: str) -> str:
    html = reemplazar(html, '<head>', '<head>\n' + META, archivo)
    html = reemplazar(html, '</body>', SESION + '\n</body>', archivo)
    return reemplazar(html, '<body>', '<body>\n' + MARCO + BANNER, archivo)


def sin_firebase(html: str, archivo: str, auth_stub: str) -> str:
    """Saca Firebase (la vista previa no tiene sesión) y deja un objeto auth equivalente."""
    a = html.index('import { initializeApp, getApps, getApp }')
    b = html.index('}));', a) + len('}));')
    guardia = ("/* Vista previa: ninguna llamada sale al backend (también lo corta nginx con 404). */\n"
               "const fetch = (u, o) => (/^\\/(api\\/|ping$)/.test(String(u)) ? Promise.reject(new Error('Vista previa, sin servidor')) : window.fetch(u, o));\n")
    return html[:a] + '/* Vista previa: sin Firebase ni sesión. */\n' + auth_stub + '\n' + guardia + html[b:]


def planes_html() -> None:
    f = 'planes.html'
    h = comun((FRONT / f).read_text(), f)
    h = sin_firebase(h, f, "const auth = { currentUser: null, authStateReady: async () => {} };")
    h = reemplazar(h, "fetch('/api/plans', { headers: { Accept: 'application/json' }, cache: 'no-store' })",
                   "fetch('/data/planes.json', { headers: { Accept: 'application/json' }, cache: 'no-store' })", f)
    h = reemplazar(h, "await fetch('/ping', { cache: 'no-store' })", "await Promise.reject(new Error('vista previa'))", f)
    h = reemplazar(h, """  await auth.authStateReady();
  if (!auth.currentUser) {
    toast('Iniciá sesión para continuar. Te llevamos al acceso…');""", """  if (false) { // vista previa: el checkout se ve sin iniciar sesión
    toast('Iniciá sesión para continuar. Te llevamos al acceso…');""", f)
    h = reemplazar(h, """  e.preventDefault();
  await auth.authStateReady();
  if (!auth.currentUser) return location.href = '/index.html';""", """  e.preventDefault();
  $('ent-status').textContent = 'Vista previa, no disponible: no se envía ningún pedido.'; return;""", f)
    # Sin refresco periódico: después de olvidar las credenciales (SESION) volvería a pedir la contraseña.
    h = reemplazar(h, "setInterval(() => loadPlans().then(systemStatus), 60000);", "/* vista previa: sin refresco periódico (ver SESION) */", f)
    (SITIO / f).write_text(h)


def checkout_html(pagos: dict) -> None:
    f = 'checkout.html'
    h = comun((FRONT / f).read_text(), f)
    h = sin_firebase(h, f, "const auth = { currentUser: { getIdToken: async () => '' }, authStateReady: async () => {} };")
    a = h.index('async function api(path, opts = {}) {')
    b = h.index('\n}\n', a) + 3
    # transferencia_mp: siempre disponible sin procesar (es el checkout de Mercado Pago; no muestra datos).
    estados = {'mercadopago': 'activo', 'tarjeta': 'activo', 'transferencia_mp': 'activo', 'uala': pagos['uala'], 'transferencia': pagos['transferencia']}
    # Solo viajan a la página los datos de los medios que se muestran.
    datos = {k: v for k, v in pagos['datos'].items() if estados[k] == 'activo'}
    h = h[:a] + """/* Vista previa: sin servidor. Estados de preview/config-pagos.json (no de core/.env); nada se cobra ni se crea. */
const PV_ESTADOS = """ + js_json(estados) + """;
const PV_DATOS = """ + js_json(datos) + """;
const PV_PASARELAS = { success: true, estados: PV_ESTADOS, pasarelas: Object.fromEntries(Object.entries(PV_ESTADOS).map(([k, v]) => [k, v === 'activo'])) };
async function api(path) {
  if (path === '/api/checkout/pasarelas') return PV_PASARELAS;
  throw Object.assign(new Error('Vista previa, no disponible'), { status: 0 });
}
""" + h[b:]
    h = reemplazar(h, "  $('btn-pay').disabled = !m || !online(m.id) || !S.cot?.monto_ars;\n  $('pay-label').textContent = !m ? 'Elegí un medio de pago' : online(m.id) ? `Pagar con ${m.corto || m.nombre}` : 'Próximamente';",
                   "  $('btn-pay').disabled = true;\n  $('pay-label').textContent = 'Vista previa, no disponible';", f)
    h = reemplazar(h, """<span class="chip am">Próximamente</span>'}<span class="radio"></span></button>`).join('');""",
                   """<span class="chip am">Próximamente</span>'}<span class="chip am" data-pv-medio>Vista previa: sin procesar</span><span class="radio"></span></button>`).join('');""", f)
    h = reemplazar(h, """    : m.id === 'transferencia'
      ? `<li>Te mostramos los datos de la cuenta, el monto exacto y una referencia.</li><li>Transferí ese monto y poné la referencia en el concepto.</li><li>Cuando confirmamos la acreditación, tu plan se activa.</li><li>La transferencia se confirma a mano, puede demorar en acreditarse.</li>`""",
                   """    : m.id === 'transferencia'
      ? `<li>Vista previa: sin procesar. Estos son los datos de la cuenta; el monto exacto y la referencia se generan al confirmar el pago.</li><li>Alias: <b>${esc(PV_DATOS.transferencia.alias)}</b></li><li>CBU: <b>${esc(PV_DATOS.transferencia.cbu)}</b></li><li>Titular: <b>${esc(PV_DATOS.transferencia.titular)}</b></li><li>La transferencia se confirma a mano, puede demorar en acreditarse.</li>`
      : m.id === 'uala'
      ? `<li>Vista previa: sin procesar. Al pagar te llevamos al link de cobro de Ualá Bis.</li>${PV_DATOS.uala.link ? `<li>Link de ejemplo (no se abre): <code>${esc(PV_DATOS.uala.link)}</code></li>` : ''}`""", f)
    h = reemplazar(h, "$('btn-pay').onclick = pagar;", "$('btn-pay').onclick = null; // vista previa: no cobra", f)
    h = reemplazar(h, "$('btn-trial').onclick = activarPrueba;", "$('btn-trial').disabled = true; // vista previa", f)
    h = reemplazar(h, "fetch('/api/plans', { headers: { Accept: 'application/json' } })", "fetch('/data/planes.json', { headers: { Accept: 'application/json' } })", f)
    h = reemplazar(h, "fetch('/ping')", "Promise.reject(new Error('vista previa'))", f)
    (SITIO / f).write_text(h)


def portada() -> None:
    destino = SITIO / 'landing-v2'
    for x in ('assets', 'img', 'vendor'):
        shutil.copytree(FRONT / 'landing-v2' / x, destino / x)
    shutil.copy2(FRONT / 'landing-v2' / 'styles.css', destino / 'styles.css')
    shutil.copy2(FRONT / 'landing-v2' / 'og.png', destino / 'og.png')
    f = 'landing-v2/index.html'
    (destino / 'index.html').write_text(comun((FRONT / f).read_text(), f))
    f = 'landing-v2/main.js'
    js = reemplazar((FRONT / f).read_text(), "fetch('/api/plans', { headers: { Accept: 'application/json' } })",
                    "fetch('/data/planes.json', { headers: { Accept: 'application/json' } })", f)
    js = reemplazar(js, 'salen de /api/plans (config/planes.php)', 'salen de /data/planes.json (vista previa, generado de config/planes.php)', f)
    (destino / 'main.js').write_text(js)


NGINX = r"""# Vista previa de planes: preview.professional-servers.com.ar
# Generado por tools/preview/generar.py. Archivo aparte: no modifica nginx.conf del dominio principal.
# Se activa recién cuando Máximo cree el DNS (docs/PREVIEW_DNS.md) y se monte en el contenedor nginx:
#   ./preview/sitio             -> /usr/share/nginx/preview:ro
#   ./preview/.htpasswd-local   -> /etc/nginx/preview.htpasswd:ro
#   ./preview/nginx-preview.conf -> /etc/nginx/conf.d/preview.conf:ro
# El server_name exacto tiene prioridad sobre el "_" de nginx.conf, así que no cambia nada del sitio principal.

server {
    listen 80;
    server_name __DOMINIO__;
    add_header X-Robots-Tag "noindex, nofollow" always;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    server_name __DOMINIO__;

    # Mismo certificado de origen que el sitio principal (CN professional-servers.com.ar, sin SAN):
    # sirve con Cloudflare en modo SSL "Full"; con "Full (strict)" haría falta un certificado que cubra el subdominio.
    ssl_certificate     /etc/nginx/ssl/origin.crt;
    ssl_certificate_key /etc/nginx/ssl/origin.key;
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_ciphers         HIGH:!aNULL:!MD5;

    root  /usr/share/nginx/preview;
    index index.html;

    auth_basic           "ProServers - vista previa";
    auth_basic_user_file /etc/nginx/preview.htpasswd;

    # add_header en este bloque reemplaza a los heredados: se repiten los de seguridad.
    add_header X-Robots-Tag "noindex, nofollow" always;
    add_header X-Frame-Options "DENY" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "no-referrer" always;
    add_header Cache-Control "no-store" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline'; font-src 'self' data:; img-src 'self' data:; media-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'none'; frame-ancestors 'none'" always;

    location = /robots.txt {
        auth_basic off;
        add_header X-Robots-Tag "noindex, nofollow" always;
        default_type text/plain;
        return 200 "User-agent: *\nDisallow: /\n";
    }

    # La vista previa no tiene backend: nada se reenvía a Laravel ni al demonio.
    location /api/      { return 404; }
    location = /ping    { return 404; } # el pie de página lo consulta; sin contraseña para no abrir el cuadro de login
    location /socket.io/ { return 404; }
    location ~ /\.      { deny all; }

    # Cierre de sesión: /salir es un archivo vacío protegido como el resto (no un `return`, que nginx ejecuta antes que
    # auth_basic). La página lo pide con credenciales inválidas: 401, y el navegador olvida las guardadas.

    # Estáticos sin precios (los mismos archivos que sirve el sitio público): sin contraseña, para que la página siga
    # cargando imágenes, video, fuentes y traducciones después de olvidar las credenciales. El HTML y /data/ siguen
    # protegidos.
    location ^~ /assets/i18n/ { auth_basic off; try_files $uri =404; }
    location ~* \.(?:css|js|png|jpe?g|webp|avif|gif|svg|ico|woff2?|ttf|otf|mp4|webm)$ { auth_basic off; try_files $uri =404; }

    location = / { rewrite ^ /landing-v2/index.html last; }
    location / { try_files $uri $uri/ =404; }
}
"""


def main() -> None:
    cfg = leer_config()
    pagos = config_pagos()  # antes de borrar nada: si el archivo tiene errores, no se toca preview/
    if SALIDA.exists():
        for hijo in (SITIO, SALIDA / 'nginx-preview.conf'):
            if hijo.is_dir():
                shutil.rmtree(hijo)
            elif hijo.exists():
                hijo.unlink()
    SITIO.mkdir(parents=True)
    (SITIO / 'data').mkdir()
    (SITIO / 'salir').write_text('')  # ver SESION

    dias, _ = trial()
    datos = {
        'vista_previa': AVISO,
        'generado': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'fuente': 'core/config/planes.php',
        'trial_dias': dias,
        'planes': catalogo(cfg),
    }
    (SITIO / 'data' / 'planes.json').write_text(json.dumps(datos, ensure_ascii=False, indent=1) + '\n')

    shutil.copytree(FRONT / 'assets', SITIO / 'assets')
    shutil.copytree(FRONT / 'img', SITIO / 'img')
    planes_html()
    checkout_html(pagos)
    portada()
    (SALIDA / 'nginx-preview.conf').write_text(NGINX.replace('__DOMINIO__', DOMINIO))
    print(f'preview/ generado: {len(datos["planes"])} planes en data/planes.json')


if __name__ == '__main__':
    main()
