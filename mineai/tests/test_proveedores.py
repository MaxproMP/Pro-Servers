import httpx
import pytest
from botocore.exceptions import ClientError, ReadTimeoutError

from app import proveedores
from app.proveedores import ErrorProveedor


def _groq(respuestas):
    """Cliente httpx con transporte simulado: devuelve las respuestas en orden y guarda los pedidos."""
    pedidos = []

    def manejar(req):
        pedidos.append(req)
        status, cuerpo = respuestas.pop(0)
        return httpx.Response(status, json=cuerpo)

    return httpx.Client(transport=httpx.MockTransport(manejar)), pedidos


OK_GROQ = {"choices": [{"message": {"content": '{"mensaje":"ok"}'}}], "usage": {"prompt_tokens": 900, "completion_tokens": 40}}


def test_groq_sin_clave_no_llama_y_responde_503():
    with pytest.raises(ErrorProveedor) as e:
        proveedores.consultar_groq("s", "u")
    assert e.value.status == 503


def test_groq_devuelve_texto_y_tokens(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "k")
    http, pedidos = _groq([(200, OK_GROQ)])
    r = proveedores.consultar_groq("sis", "usr", http)
    assert (r.texto, r.tokens_entrada, r.tokens_salida, r.proveedor, r.modelo) == ('{"mensaje":"ok"}', 900, 40, "groq", "openai/gpt-oss-120b")
    assert pedidos[0].headers["Authorization"] == "Bearer k"


def test_groq_modelo_retirado_pasa_al_siguiente(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "k")
    monkeypatch.setenv("GROQ_MODEL", "retirado")
    http, pedidos = _groq([(404, {"error": {"code": "model_not_found"}}), (200, OK_GROQ)])
    assert proveedores.consultar_groq("s", "u", http).modelo == "openai/gpt-oss-120b"
    assert len(pedidos) == 2


def test_groq_clave_invalida_no_reintenta(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "k")
    http, pedidos = _groq([(401, {"error": {"message": "Invalid API Key"}})])
    with pytest.raises(ErrorProveedor) as e:
        proveedores.consultar_groq("s", "u", http)
    assert e.value.status == 502 and len(pedidos) == 1


def test_groq_timeout_es_504(monkeypatch):
    monkeypatch.setenv("GROQ_API_KEY", "k")

    def lento(req):
        raise httpx.ReadTimeout("lento", request=req)
    with pytest.raises(ErrorProveedor) as e:
        proveedores.consultar_groq("s", "u", httpx.Client(transport=httpx.MockTransport(lento)))
    assert e.value.status == 504


class BedrockFalso:
    def __init__(self, respuesta=None, error=None):
        self.respuesta, self.error, self.llamadas = respuesta, error, []

    def converse(self, **kw):
        self.llamadas.append(kw)
        if self.error:
            raise self.error
        return self.respuesta


OK_BEDROCK = {"output": {"message": {"role": "assistant", "content": [{"text": '{"mensaje":'}, {"text": '"ok"}'}]}},
              "usage": {"inputTokens": 1500, "outputTokens": 60, "totalTokens": 1560}, "stopReason": "end_turn"}


def test_bedrock_sin_region_responde_503():
    with pytest.raises(ErrorProveedor) as e:
        proveedores.consultar_bedrock("s", "u", BedrockFalso(OK_BEDROCK))
    assert e.value.status == 503


def test_bedrock_usa_converse_con_el_modelo_por_defecto(monkeypatch):
    monkeypatch.setenv("AWS_REGION", "us-east-2")
    b = BedrockFalso(OK_BEDROCK)
    r = proveedores.consultar_bedrock("sistema", "usuario", b)
    assert (r.texto, r.tokens_entrada, r.tokens_salida, r.proveedor, r.modelo) == ('{"mensaje":"ok"}', 1500, 60, "bedrock", "anthropic.claude-haiku-5-5")
    kw = b.llamadas[0]
    assert kw["modelId"] == "anthropic.claude-haiku-5-5" and kw["system"] == [{"text": "sistema"}]
    assert kw["messages"] == [{"role": "user", "content": [{"text": "usuario"}]}]
    assert "temperature" not in kw["inferenceConfig"]


def test_bedrock_modelo_por_variable(monkeypatch):
    monkeypatch.setenv("AWS_REGION", "us-east-2")
    monkeypatch.setenv("BEDROCK_MODEL_ID", "anthropic.otro")
    b = BedrockFalso(OK_BEDROCK)
    assert proveedores.consultar_bedrock("s", "u", b).modelo == "anthropic.otro"


def test_bedrock_errores(monkeypatch):
    monkeypatch.setenv("AWS_REGION", "us-east-2")
    lim = ClientError({"Error": {"Code": "ThrottlingException", "Message": "x"}}, "Converse")
    neg = ClientError({"Error": {"Code": "AccessDeniedException", "Message": "x"}}, "Converse")
    for err, status in [(lim, 429), (neg, 502), (ReadTimeoutError(endpoint_url="https://bedrock"), 504)]:
        with pytest.raises(ErrorProveedor) as e:
            proveedores.consultar_bedrock("s", "u", BedrockFalso(error=err))
        assert e.value.status == status


def test_seleccion_por_variable(monkeypatch):
    llamado = []
    monkeypatch.setattr(proveedores, "consultar_groq", lambda s, u: llamado.append("groq"))
    monkeypatch.setattr(proveedores, "consultar_bedrock", lambda s, u: llamado.append("bedrock"))
    proveedores.consultar("s", "u")
    monkeypatch.setenv("MINE_AI_PROVIDER", "Bedrock")
    proveedores.consultar("s", "u")
    assert llamado == ["groq", "bedrock"]
