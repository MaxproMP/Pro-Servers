#!/usr/bin/env python3
"""Copia TRANSFERENCIA_ALIAS, TRANSFERENCIA_CBU y TRANSFERENCIA_TITULAR de un core/.env a preview/config-pagos.json.
Lee solo esas tres variables y no imprime ningún valor (solo "cargado" o "vacío"). Las credenciales de Ualá no se copian:
la vista previa no las usa y no deben quedar en una página servida.

Uso (lo corre Máximo):  python3 tools/preview/copiar-transferencia.py ~/Proservers/core/.env
"""
import json
import os
import sys
from pathlib import Path

CLAVES = {'TRANSFERENCIA_ALIAS': 'alias', 'TRANSFERENCIA_CBU': 'cbu', 'TRANSFERENCIA_TITULAR': 'titular'}
CONFIG = Path(__file__).resolve().parents[2] / 'preview' / 'config-pagos.json'

if len(sys.argv) != 2:
    sys.exit(__doc__)
valores = {}
for linea in Path(sys.argv[1]).expanduser().read_text(encoding='utf-8').splitlines():
    linea = linea.strip()
    if linea.startswith('export '):
        linea = linea[7:].lstrip()
    clave, igual, valor = linea.partition('=')
    if not igual or clave.strip() not in CLAVES:
        continue
    valor = valor.strip()
    if valor[:1] in ('"', "'") and valor[-1:] == valor[:1] and len(valor) >= 2:
        valor = valor[1:-1]
    else:
        valor = valor.split(' #', 1)[0].strip()
    valores[CLAVES[clave.strip()]] = valor

if not CONFIG.exists():
    sys.exit(f'Falta {CONFIG}: corré antes python3 tools/preview/generar.py')
cfg = json.loads(CONFIG.read_text(encoding='utf-8'))
t = cfg.setdefault('transferencia', {})
t.setdefault('mostrar', True)
for campo in CLAVES.values():
    t[campo] = valores.get(campo, '')
tmp = CONFIG.with_suffix('.tmp')
tmp.write_text(json.dumps(cfg, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
os.chmod(tmp, 0o600)
tmp.replace(CONFIG)
for env, campo in CLAVES.items():
    print(f'{env}: {"cargado" if t[campo] else "VACÍO en el .env"}')
