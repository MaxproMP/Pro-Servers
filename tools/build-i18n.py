#!/usr/bin/env python3
"""Genera frontend/assets/i18n/{en,zh}.json a partir de i18n/*.json.
Formato de cada fuente: { "texto en español": ["English", "中文"] }. Los marcadores {0}, {1}… deben coincidir en las tres versiones.
Uso: python3 tools/build-i18n.py   (falla con código 1 si hay errores)"""
import json, re, sys, glob, os
raiz = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
fuentes = sorted(glob.glob(os.path.join(raiz, 'i18n', '*.json')))
salida = {'en': {}, 'zh': {}}
origen = {}
errores = []
marc = lambda s: sorted(re.findall(r'\{\d+\}', s))
for f in fuentes:
    nombre = os.path.basename(f)
    try:
        datos = json.load(open(f, encoding='utf-8'))
    except Exception as e:
        errores.append(f'{nombre}: JSON inválido ({e})'); continue
    for es, par in datos.items():
        if not (isinstance(par, list) and len(par) == 2 and all(isinstance(x, str) and x.strip() for x in par)):
            errores.append(f'{nombre}: "{es[:50]}" debe tener [inglés, chino] no vacíos'); continue
        clave = re.sub(r'\s+', ' ', es).strip()
        for i, lang in enumerate(('en', 'zh')):
            if marc(es) != marc(par[i]):
                errores.append(f'{nombre}: marcadores distintos en {lang}: "{es[:50]}"')
        if clave in origen and salida['en'][clave] != par[0]:
            errores.append(f'{nombre}: "{clave[:50]}" ya definido en {origen[clave]} con otra traducción')
        origen[clave] = nombre
        salida['en'][clave], salida['zh'][clave] = par[0], par[1]
if errores:
    print('\n'.join(errores)); sys.exit(1)
os.makedirs(os.path.join(raiz, 'frontend/assets/i18n'), exist_ok=True)
for lang, d in salida.items():
    with open(os.path.join(raiz, f'frontend/assets/i18n/{lang}.json'), 'w', encoding='utf-8') as fh:
        json.dump(dict(sorted(d.items())), fh, ensure_ascii=False, separators=(',', ':'))
print(f'{len(origen)} textos · fuentes: {", ".join(os.path.basename(f) for f in fuentes)}')
