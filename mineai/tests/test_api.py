from app import proveedores
from app.proveedores import ErrorProveedor, Respuesta
from tests.conftest import TOKEN


def _ok(sistema, usuario):
    _ok.ultimo = (sistema, usuario)
    return Respuesta('{"mensaje": "ok", "paso_a_paso": []}', 1200, 80, "groq", "openai/gpt-oss-120b")


def test_sin_token_o_token_incorrecto_responde_401(cliente, monkeypatch):
    monkeypatch.setattr(proveedores, "consultar", _ok)
    assert cliente.post("/consultar", json={"log": "x"}).status_code == 401
    assert cliente.post("/consultar", json={"log": "x"}, headers={"X-Internal-Token": "otro"}).status_code == 401


def test_sin_secreto_configurado_el_servicio_queda_cerrado(cliente, monkeypatch):
    monkeypatch.setenv("MINEAI_INTERNAL_TOKEN", "")
    monkeypatch.setattr(proveedores, "consultar", _ok)
    assert cliente.post("/consultar", json={"log": "x"}, headers={"X-Internal-Token": ""}).status_code == 503


def test_consulta_devuelve_respuesta_tokens_proveedor_y_modelo(cliente, monkeypatch):
    monkeypatch.setattr(proveedores, "consultar", _ok)
    r = cliente.post("/consultar", json={"log": "ERROR mod roto", "pregunta": "¿por qué no arranca?", "idioma": "en"},
                     headers={"X-Internal-Token": TOKEN})
    assert r.status_code == 200
    assert r.json() == {"respuesta": '{"mensaje": "ok", "paso_a_paso": []}', "tokens_entrada": 1200, "tokens_salida": 80,
                        "proveedor": "groq", "modelo": "openai/gpt-oss-120b", "log_recortado": False}
    sistema, usuario = _ok.ultimo
    assert "English" in sistema and "¿por qué no arranca?" in usuario and usuario.endswith("ERROR mod roto")


def test_error_del_proveedor_se_propaga_con_su_codigo(cliente, monkeypatch):
    def falla(s, u):
        raise ErrorProveedor(504, "tardó")
    monkeypatch.setattr(proveedores, "consultar", falla)
    r = cliente.post("/consultar", json={"log": "x"}, headers={"X-Internal-Token": TOKEN})
    assert r.status_code == 504 and r.json()["detail"] == "tardó"


def test_log_enorme_se_recorta_bajo_100000_tokens(cliente, monkeypatch):
    monkeypatch.setattr(proveedores, "consultar", _ok)
    log = "".join(f"[12:00:{i % 60:02d}] linea {i} " + "x" * 80 + "\n" for i in range(10_000)) + "ULTIMA LINEA\n"
    r = cliente.post("/consultar", json={"log": log}, headers={"X-Internal-Token": TOKEN})
    assert r.status_code == 200 and r.json()["log_recortado"] is True
    _, usuario = _ok.ultimo
    assert len(usuario) / 3 < 100_000 and usuario.endswith("ULTIMA LINEA\n")


def test_valida_idioma_y_limite(cliente):
    h = {"X-Internal-Token": TOKEN}
    assert cliente.post("/consultar", json={"log": "x", "idioma": "fr"}, headers=h).status_code == 422
    assert cliente.post("/consultar", json={"log": "x", "max_tokens_entrada": 200_000}, headers=h).status_code == 422


def test_proveedor_desconocido_responde_503(cliente, monkeypatch):
    monkeypatch.setenv("MINE_AI_PROVIDER", "otro")
    r = cliente.post("/consultar", json={"log": "x"}, headers={"X-Internal-Token": TOKEN})
    assert r.status_code == 503
