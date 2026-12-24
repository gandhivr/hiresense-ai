from conftest import TOKEN


def test_health_is_public(client):
    r = client.get("/health")
    assert r.status_code == 200
    assert r.json() == {"status": "ok"}


def test_internal_requires_token(client):
    assert client.get("/internal/v1/ping").status_code == 401
    assert client.get("/internal/v1/ping", headers={"X-Internal-Token": "wrong"}).status_code == 401


def test_internal_accepts_valid_token(client):
    r = client.get("/internal/v1/ping", headers={"X-Internal-Token": TOKEN})
    assert r.status_code == 200


def test_correlation_id_is_echoed(client):
    r = client.get("/health", headers={"X-Correlation-ID": "abc123"})
    assert r.headers["X-Correlation-ID"] == "abc123"


def test_correlation_id_is_created_when_missing(client):
    r = client.get("/health")
    assert len(r.headers["X-Correlation-ID"]) >= 16
