#!/usr/bin/env python3
"""Arma i18n/<area>.json. Lee de stdin un JSON { "prefijo del texto en español": ["English", "中文"] }.
El prefijo debe identificar un único texto extraído de las fuentes (o ser el texto completo). Una clave que empieza con "=" es un texto
explícito (para cadenas de JavaScript, patrones con {0} o textos dinámicos que el extractor no ve).
Uso: python3 tools/crear-area.py <area> <fuente.html> [<fuente2.html> ...] < mapa.json"""
import sys, json, os, re
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import importlib.util
sp = importlib.util.spec_from_file_location('ext', os.path.join(os.path.dirname(os.path.abspath(__file__)), 'extraer-textos.py')); ext = importlib.util.module_from_spec(sp); sp.loader.exec_module(ext)
raiz = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
area, fuentes = sys.argv[1], sys.argv[2:]
mapa = json.load(sys.stdin)
claves = {}
for f in fuentes: claves.update(ext.extraer(os.path.join(raiz, f)))
salida, errores = {}, []
for pref, par in mapa.items():
    if pref.startswith('='): salida[ext.norm(pref[1:])] = par; continue
    p = ext.norm(pref)
    if p in claves: salida[p] = par; continue
    c = [k for k in claves if k.startswith(p)]
    if len(c) == 1: salida[c[0]] = par
    else: errores.append(f'prefijo {"ambiguo" if c else "sin coincidencias"}: "{pref[:60]}" ({len(c)})')
if errores: print('AVISO · prefijos sin resolver (se omiten):\n  ' + '\n  '.join(errores))
os.makedirs(os.path.join(raiz, 'i18n'), exist_ok=True)
json.dump(salida, open(os.path.join(raiz, 'i18n', area + '.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
ya = set()
for f in os.listdir(os.path.join(raiz, 'i18n')):
    if f.endswith('.json'): ya |= {ext.norm(k) for k in json.load(open(os.path.join(raiz, 'i18n', f), encoding='utf-8'))}
falta = [k for k in claves if k not in ya]
print(f'{area}: {len(salida)} entradas · sin traducir (revisar si son nombres propios): {len(falta)}')
for k in falta: print('   -', k[:90])
