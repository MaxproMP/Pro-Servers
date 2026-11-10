#!/usr/bin/env python3
"""Lista los textos en español de una página para armar su diccionario: nodos de texto, atributos y cadenas de JavaScript.
Uso: python3 tools/extraer-textos.py frontend/planes.html [--sin-traducir]   (con --sin-traducir muestra solo los que faltan en i18n/*.json)"""
import re, sys, html, json, glob, os
ES_WORDS = {'de','la','el','que','tu','tus','para','con','por','en','un','una','se','no','los','las','del','al','más','ya','solo','es','y','o','su','sus','te','mi','hay','sin','este','esta','estos','cada','todo','todos','desde','hasta','si','como','lo','le','ni','nos','muy','aún','todavía','podés','querés','tenés','elegí','escribí','ingresá'}
ACENTOS = re.compile(r'[áéíóúñ¿¡ÁÉÍÓÚÑü]')
def norm(s): return re.sub(r'\s+', ' ', html.unescape(s)).strip()
def parece_es(t):
    if not re.search(r'[A-Za-zÁÉÍÓÚáéíóúñÑ]{2}', t): return False
    if re.search(r'^(https?:|/|#|\.|\{|\[|<|\w+\(|[\w-]+:\s*[\w#.-]+;)', t): return False
    if re.fullmatch(r'[\w./#:?=&%-]+', t) and ' ' not in t: return bool(ACENTOS.search(t))
    palabras = re.findall(r"[A-Za-zÁÉÍÓÚáéíóúñÑü]+", t.lower())
    if ACENTOS.search(t): return True
    return len(palabras) >= 2 and any(w in ES_WORDS for w in palabras)
def segmentos_plantilla(t):
    """Separa una plantilla HTML en los textos que acaban como nodos de texto; ${expr} -> {n}."""
    out = []
    partes = re.split(r'<[^>]*>', t)
    for p in partes:
        n = [0]
        def r(m): v = '{%d}' % n[0]; n[0] += 1; return v
        p2 = re.sub(r'\$\{(?:[^{}]|\{[^{}]*\})*\}', r, p)
        p2 = norm(p2)
        if p2 and not re.fullmatch(r'(\{\d+\}[\s·:,.()/-]*)+', p2): out.append(p2)
    return out
def extraer(path):
    s = open(path, encoding='utf-8').read()
    res = {}
    def add(t, fuente):
        t = norm(t)
        if not t or t in res: return
        if fuente in ('html', 'attr', 'title', 'meta', 'js-html'):
            ok = bool(re.search(r'[A-Za-zÁÉÍÓÚáéíóúñÑ]{2}', t)) and not re.search(r'=>|[{}]{2}|^[\W\d_]+$', t)
        else:
            ok = parece_es(t) or bool(re.fullmatch(r'[A-ZÁÉÍÓÚÑ][a-záéíóúñ]{3,}( [A-Za-záéíóúñ]+)*', t))
        if ok: res[t] = fuente
    cuerpo = re.sub(r'<script[\s\S]*?</script>|<style[\s\S]*?</style>|<!--[\s\S]*?-->', '', s)
    for t in re.findall(r'>([^<>]+)<', cuerpo): add(t, 'html')
    for t in re.findall(r'(?:placeholder|title|aria-label|alt)="([^"]{2,})"', cuerpo): add(t, 'attr')
    for t in re.findall(r'<title>([^<]+)</title>', s): add(t, 'title')
    for t in re.findall(r'<meta[^>]+(?:name="description"|property="og:(?:title|description)")[^>]+content="([^"]+)"', s): add(t, 'meta')
    for t in re.findall(r'<meta[^>]+content="([^"]+)"[^>]+(?:name="description"|property="og:(?:title|description)")', s): add(t, 'meta')
    for b in re.findall(r'<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)</script>', s):
        b = re.sub(r'/\*[\s\S]*?\*/|(?<![:\'"`])//[^\n]*', '', b)
        for m in re.finditer(r'`((?:[^`\\]|\\.|\$\{(?:[^{}]|\{[^{}]*\})*\})*)`', b):
            t = m.group(1)
            if '<' in t:
                for seg in segmentos_plantilla(t): add(seg, 'js-html')
            else:
                n = [0]
                def r(mm): v = '{%d}' % n[0]; n[0] += 1; return v
                add(re.sub(r'\$\{(?:[^{}]|\{[^{}]*\})*\}', r, t), 'js')
        for m in re.finditer(r"'((?:[^'\\\n]|\\.)*)'|\"((?:[^\"\\\n]|\\.)*)\"", b):
            t = (m.group(1) or m.group(2) or '').replace("\\'", "'").replace('\\"', '"')
            if '<' in t:
                for seg in segmentos_plantilla(t): add(seg, 'js-html')
            else: add(t, 'js')
    return res
def traducidos():
    d = set()
    for f in glob.glob(os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'i18n', '*.json')):
        d |= {norm(k) for k in json.load(open(f, encoding='utf-8'))}
    return d
if __name__ == '__main__':
    res = extraer(sys.argv[1])
    ya = traducidos() if '--sin-traducir' in sys.argv else set()
    falta = {k: v for k, v in res.items() if k not in ya}
    if '--json' in sys.argv: print(json.dumps({k: ["", ""] for k in falta}, ensure_ascii=False, indent=1))
    else:
        for k, v in falta.items(): print(f'[{v}] {k}')
        print(f'--- {len(falta)} sin traducir de {len(res)} detectados', file=sys.stderr)
