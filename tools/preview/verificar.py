#!/usr/bin/env python3
"""Verifica preview/ sin servidor:
1. data/planes.json coincide con core/config/planes.php (mismos planes, precios y estados).
2. Ningún HTML/JS de preview/sitio tiene precios escritos a mano.
3. Cada página tiene noindex y el aviso de vista previa; el checkout no puede cobrar; no queda ninguna llamada al backend.
Sale con código 1 ante el primer grupo de errores.
"""
import json
import re
import subprocess
import sys
from pathlib import Path

RAIZ = Path(__file__).resolve().parents[2]
SITIO = RAIZ / 'preview' / 'sitio'
AVISO = 'Vista previa, precios sujetos a confirmación'
errores = []

php = 'echo json_encode(require $argv[1], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);'
cfg = json.loads(subprocess.run(['php', '-r', php, str(RAIZ / 'core/config/planes.php')], check=True, capture_output=True, text=True).stdout)
datos = json.loads((SITIO / 'data' / 'planes.json').read_text())
js = {p['nombre']: p for p in datos['planes']}

# 1. JSON == config
esperados = [n for n, p in cfg.items() if p['estado'] != 'oculto']
if list(js) != esperados:
    errores.append(f'planes distintos: json={list(js)} config={esperados}')
for n in esperados:
    c, j = cfg[n], js.get(n, {})
    if j.get('estado') != c['estado']:
        errores.append(f'{n}: estado {j.get("estado")} != {c["estado"]}')
    if c['estado'] == 'publicado':
        if j.get('precio_mensual') != c['precio_mensual']:
            errores.append(f'{n}: precio mensual {j.get("precio_mensual")} != {c["precio_mensual"]}')
        if (j.get('precios') or {}).get('12') != c['precio_anual']:
            errores.append(f'{n}: precio anual {(j.get("precios") or {}).get("12")} != {c["precio_anual"]}')
        if (j.get('precios') or {}).get('1') != c['precio_mensual']:
            errores.append(f'{n}: total de 1 mes distinto del precio mensual')
    elif j.get('precio_mensual') is not None or j.get('precios') is not None:
        errores.append(f'{n}: solo_cotizar no debe tener precio')
    for k in ('memoria_mb', 'cpu_cores', 'almacenamiento_gb', 'max_jugadores'):
        if j.get(k) != c[k]:
            errores.append(f'{n}: {k} {j.get(k)} != {c[k]}')

# 2. Sin precios escritos a mano en el HTML/JS de la vista previa
PRECIO = re.compile(r'(?:US\$|USD|\$)\s?\d|\d+(?:[.,]\d+)?\s?(?:USD|US\$|dólares)|precio:\s*\d')
paginas = [SITIO / 'planes.html', SITIO / 'checkout.html', SITIO / 'landing-v2' / 'index.html', SITIO / 'landing-v2' / 'main.js']
for f in paginas:
    for m in PRECIO.finditer(f.read_text()):
        errores.append(f'{f.relative_to(SITIO)}: posible precio fijo {m.group(0)!r}')

# 3. noindex, aviso, checkout sin cobro, sin llamadas al backend ni a Firebase
for f in paginas[:3]:
    t = f.read_text()
    if '<meta name="robots" content="noindex, nofollow">' not in t:
        errores.append(f'{f.relative_to(SITIO)}: falta meta robots noindex')
    if AVISO not in t:
        errores.append(f'{f.relative_to(SITIO)}: falta el aviso de vista previa')
    if 'data-preview-marco' not in t or '>MODO DESARROLLO</div>' not in t:
        errores.append(f'{f.relative_to(SITIO)}: falta el marco amarillo de modo desarrollo')
GUARDIA = "const fetch = (u, o) => (/^\\/(api\\/|ping$)/.test(String(u)) ? Promise.reject("
for f in paginas:
    t = f.read_text()
    if 'firebasejs' in t:
        errores.append(f'{f.relative_to(SITIO)}: queda Firebase')
    if f.suffix == '.html' and f.name != 'index.html' and GUARDIA not in t:
        errores.append(f'{f.relative_to(SITIO)}: falta la guardia que corta las llamadas al backend')
    if f.name == 'main.js' and '/api/' in t:
        errores.append('landing-v2/main.js: queda una llamada al backend')
    if "'/api/plans'" in t:
        errores.append(f'{f.relative_to(SITIO)}: el catálogo no sale de /data/planes.json')
co = (SITIO / 'checkout.html').read_text()
for necesario in ("$('btn-pay').disabled = true;", "'Vista previa, no disponible'", "$('btn-pay').onclick = null;"):
    if necesario not in co:
        errores.append(f'checkout.html: falta {necesario!r}')
if 'throw Object.assign(new Error(\'Vista previa, no disponible\')' not in co:
    errores.append('checkout.html: api() no está anulada')

# 4. Medios de pago: estados según preview/config-pagos.json, aviso junto a cada medio, sin Google Pay ni enlaces de cobro.
pc = json.loads((RAIZ / 'preview' / 'config-pagos.json').read_text())
t, u = pc.get('transferencia') or {}, pc.get('uala') or {}
lleno = lambda d, *ks: all(str(d.get(k) or '').strip() for k in ks)
est = lambda d, listo: 'proximamente' if d.get('mostrar') is not True else ('activo' if listo else 'oculto')
esperado = {'mercadopago': 'activo', 'tarjeta': 'activo', 'transferencia_mp': 'activo', 'uala': est(u, True),
            'transferencia': est(t, lleno(t, 'alias', 'cbu', 'titular'))}
m = re.search(r'^const PV_ESTADOS = (\{.*\});$', co, re.M)
if not m or json.loads(m.group(1)) != esperado:
    errores.append(f'checkout.html: estados {m and m.group(1)} != config-pagos.json {esperado}')
d = re.search(r'^const PV_DATOS = (\{.*\});$', co, re.M)
if not d or set(json.loads(d.group(1))) != {k for k in ('uala', 'transferencia') if esperado[k] == 'activo'}:
    errores.append('checkout.html: PV_DATOS debe tener solo los medios que se muestran')
if 'data-pv-medio>Vista previa: sin procesar</span>' not in co:
    errores.append('checkout.html: falta el aviso "Vista previa: sin procesar" junto a cada medio')
if re.search(r'google', co, re.I):
    errores.append('checkout.html: queda una mención de Google Pay')
if re.search(r'href=[^>]*PV_DATOS', co):
    errores.append('checkout.html: el link de Ualá no puede ser un enlace')

# 5. Sesión: credenciales en cada carga, expulsión por inactividad, y nginx sin abrir HTML ni /data/ sin contraseña.
for f in paginas[:3]:
    t = f.read_text()
    if "x.open('GET', '/salir?'" not in t or 'const LIMITE = 5 * 60 * 1000;' not in t:
        errores.append(f'{f.relative_to(SITIO)}: falta la sesión (credenciales en cada carga y 5 min de inactividad)')
    if 'setInterval(() => loadPlans()' in t:
        errores.append(f'{f.relative_to(SITIO)}: queda un refresco periódico que pediría la contraseña')
if not (SITIO / 'salir').is_file():
    errores.append('falta sitio/salir')
ng = (RAIZ / 'preview' / 'nginx-preview.conf').read_text()
publico = re.search(r'location ~\* \\\.\(\?:([^)]*)\)\$ \{ auth_basic off;', ng)
if not publico or re.search(r'\b(html?|json)\b', publico.group(1)):
    errores.append('nginx-preview.conf: los estáticos sin contraseña no pueden incluir html ni json')
if 'location = /salir' in ng:
    errores.append('nginx-preview.conf: /salir no puede ser un `return` (se saltea auth_basic)')
if 'location = /ping    { return 404; }' not in ng:
    errores.append('nginx-preview.conf: /ping debe responder 404 sin pedir contraseña')

if errores:
    print('\n'.join('ERROR ' + e for e in errores))
    sys.exit(1)
print(f'OK: {len(js)} planes iguales a config/planes.php; sin precios fijos en {len(paginas)} archivos; noindex y aviso en {len(paginas) - 1} páginas; checkout sin cobro; '
      f'medios según config-pagos.json (uala={esperado["uala"]}, transferencia={esperado["transferencia"]}).')
