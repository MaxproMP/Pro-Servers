import pytest
from fastapi.testclient import TestClient

from app.main import app

TOKEN = "secreto-de-prueba"


@pytest.fixture(autouse=True)
def entorno(monkeypatch):
    for v in ["MINE_AI_PROVIDER", "GROQ_API_KEY", "GROQ_MODEL", "BEDROCK_MODEL_ID", "AWS_REGION", "AWS_ACCESS_KEY_ID", "AWS_SECRET_ACCESS_KEY"]:
        monkeypatch.delenv(v, raising=False)
    monkeypatch.setenv("MINEAI_INTERNAL_TOKEN", TOKEN)


@pytest.fixture
def cliente():
    return TestClient(app)
