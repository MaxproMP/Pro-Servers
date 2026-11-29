"""Proveedores de Mine AI: Groq (el de siempre) y Claude en Amazon Bedrock (API Converse con boto3).

Cada proveedor devuelve Respuesta(texto, tokens_entrada, tokens_salida, proveedor, modelo) o lanza ErrorProveedor con el
código HTTP que corresponde (503 sin configurar, 504 si tardó demasiado, 502 si el proveedor rechazó la consulta).
"""

import os
from dataclasses import dataclass

import httpx

TIMEOUT_S = 45
MAX_TOKENS_SALIDA = 2048

# Groq retira modelos sin aviso: se prueba GROQ_MODEL y, si no existe, el siguiente de la lista (igual que hacía Node).
MODELOS_GROQ_RESPALDO = ["openai/gpt-oss-120b", "qwen/qwen3.8-27b", "openai/gpt-oss-20b"]
GROQ_URL = "https://api.groq.com/openai/v1/chat/completions"


@dataclass
class Respuesta:
    texto: str
    tokens_entrada: int
    tokens_salida: int
    proveedor: str
    modelo: str


class ErrorProveedor(Exception):
    def __init__(self, status: int, mensaje: str):
        super().__init__(mensaje)
        self.status = status
        self.mensaje = mensaje


def _env(nombre: str, defecto: str = "") -> str:
    return os.environ.get(nombre, defecto).strip().strip('"').strip("'")


def proveedor_activo() -> str:
    return (_env("MINE_AI_PROVIDER") or "groq").lower()


def modelos_groq() -> list[str]:
    propio = _env("GROQ_MODEL")
    return list(dict.fromkeys([m for m in [propio, *MODELOS_GROQ_RESPALDO] if m]))


def consultar_groq(sistema: str, usuario: str, cliente: httpx.Client | None = None) -> Respuesta:
    clave = _env("GROQ_API_KEY")
    if not clave:
        raise ErrorProveedor(503, "Groq no está configurado (GROQ_API_KEY).")
    http = cliente or httpx.Client(timeout=TIMEOUT_S)
    ultimo = "Groq rechazó la consulta."
    try:
        for modelo in modelos_groq():
            try:
                r = http.post(GROQ_URL, headers={"Authorization": f"Bearer {clave}"}, json={
                    "model": modelo,
                    "messages": [{"role": "system", "content": sistema}, {"role": "user", "content": usuario}],
                    "temperature": 0.1,
                    "max_tokens": MAX_TOKENS_SALIDA,
                    "response_format": {"type": "json_object"},
                })
            except httpx.TimeoutException as e:
                raise ErrorProveedor(504, "Groq tardó demasiado en responder.") from e
            except httpx.HTTPError as e:
                raise ErrorProveedor(502, "No se pudo conectar con Groq.") from e
            try:
                datos = r.json()
            except ValueError:
                datos = {}
            if r.status_code == 200:
                uso = datos.get("usage") or {}
                texto = ((datos.get("choices") or [{}])[0].get("message") or {}).get("content") or ""
                return Respuesta(texto, int(uso.get("prompt_tokens") or 0), int(uso.get("completion_tokens") or 0), "groq", modelo)
            error = datos.get("error") or {}
            ultimo = error.get("message") or ultimo
            # Solo se prueba otro modelo si este no existe o fue dado de baja; clave o cuota son definitivos.
            if not (r.status_code == 404 or error.get("code") in ("model_not_found", "model_decommissioned")):
                raise ErrorProveedor(429 if r.status_code == 429 else 502, ultimo)
        raise ErrorProveedor(502, ultimo)
    finally:
        if cliente is None:
            http.close()


def _cliente_bedrock(region: str):
    import boto3
    from botocore.config import Config

    # Las credenciales salen de AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY (o del rol de la máquina); nunca se registran.
    return boto3.client("bedrock-runtime", region_name=region, config=Config(
        connect_timeout=5, read_timeout=TIMEOUT_S, retries={"max_attempts": 2, "mode": "standard"}))


def consultar_bedrock(sistema: str, usuario: str, cliente=None) -> Respuesta:
    modelo = _env("BEDROCK_MODEL_ID") or "anthropic.claude-haiku-5-5"
    region = _env("AWS_REGION")
    if not region:
        raise ErrorProveedor(503, "Bedrock no está configurado (AWS_REGION).")
    from botocore.exceptions import BotoCoreError, ClientError, ConnectTimeoutError, ReadTimeoutError

    try:
        bedrock = cliente or _cliente_bedrock(region)
        # Sin temperature: Claude Haiku 5.5 rechaza valores de muestreo distintos del predeterminado.
        r = bedrock.converse(
            modelId=modelo,
            system=[{"text": sistema}],
            messages=[{"role": "user", "content": [{"text": usuario}]}],
            inferenceConfig={"maxTokens": MAX_TOKENS_SALIDA},
        )
    except (ReadTimeoutError, ConnectTimeoutError) as e:
        raise ErrorProveedor(504, "Bedrock tardó demasiado en responder.") from e
    except ClientError as e:
        codigo = e.response.get("Error", {}).get("Code", "")
        raise ErrorProveedor(429 if codigo == "ThrottlingException" else 502, f"Bedrock rechazó la consulta ({codigo or 'error'}).") from e
    except BotoCoreError as e:
        raise ErrorProveedor(502, "No se pudo conectar con Bedrock.") from e

    if r.get("stopReason") in ("guardrail_intervened", "content_filtered"):
        raise ErrorProveedor(502, "Bedrock no respondió la consulta.")
    bloques = ((r.get("output") or {}).get("message") or {}).get("content") or []
    texto = "".join(b.get("text", "") for b in bloques if isinstance(b, dict))
    uso = r.get("usage") or {}
    return Respuesta(texto, int(uso.get("inputTokens") or 0), int(uso.get("outputTokens") or 0), "bedrock", modelo)


def consultar(sistema: str, usuario: str) -> Respuesta:
    proveedor = proveedor_activo()
    if proveedor == "groq":
        return consultar_groq(sistema, usuario)
    if proveedor == "bedrock":
        return consultar_bedrock(sistema, usuario)
    raise ErrorProveedor(503, f"MINE_AI_PROVIDER desconocido: {proveedor}")
