"""Recorte del log para no pasar el límite de tokens de entrada (100.000 por defecto).

No hay tokenizador local de cada proveedor, así que se estima por lo alto: 1 token cada 3 caracteres. Se conservan las
líneas más nuevas (el final del log), que es donde suele estar el error.
"""

import math

LIMITE_DURO = 100_000
MARGEN = 1_000  # respuesta del modelo y diferencias de la estimación


def estimar_tokens(texto: str) -> int:
    return math.ceil(len(texto) / 3)


def recortar_log(log: str, prompt_fijo: str, limite: int = LIMITE_DURO) -> tuple[str, bool]:
    """Devuelve (log que entra, se_recorto). El total estimado (prompt + log) no supera `limite` ni LIMITE_DURO."""
    presupuesto = min(limite, LIMITE_DURO) - estimar_tokens(prompt_fijo) - MARGEN
    if presupuesto <= 0:
        return "", bool(log)
    if estimar_tokens(log) <= presupuesto:
        return log, False
    max_chars = presupuesto * 3
    lineas = log.splitlines(keepends=True)
    elegidas: list[str] = []
    usados = 0
    for linea in reversed(lineas):
        if usados + len(linea) > max_chars:
            if not elegidas:  # una sola línea gigante: se queda con su final
                elegidas.append(linea[-max_chars:])
            break
        elegidas.append(linea)
        usados += len(linea)
    return "".join(reversed(elegidas)), True
