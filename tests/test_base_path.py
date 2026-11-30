"""Publishing the site under a folder, e.g. https://host/tpm-matrix/ (BASE_PATH=/tpm-matrix)."""

from __future__ import annotations

import pytest
from starlette.testclient import TestClient

import app.server as server


@pytest.fixture()
def under_folder(monkeypatch: pytest.MonkeyPatch):
    monkeypatch.setattr(server, "BASE_PATH", "/tpm-matrix")


def test_redirects_and_links_get_the_folder(anon_client: TestClient, under_folder):
    res = anon_client.get("/tasks", follow_redirects=False)  # proxy removed the folder
    assert res.headers["location"] == "/tpm-matrix/login?next=/tasks"
    page = anon_client.get("/login").text
    assert 'action="/tpm-matrix/login"' in page
    assert 'action="/login"' not in page


def test_works_when_the_proxy_keeps_the_folder(client: TestClient, under_folder):
    res = client.get("/tpm-matrix/tasks")
    assert res.status_code == 200
    assert 'href="/tpm-matrix/tasks"' in res.text
    assert "/tpm-matrix/tpm-matrix" not in res.text


def test_extra_slashes_from_the_proxy(client: TestClient, under_folder):
    assert client.get("//tasks").status_code == 200


def test_sign_in_goes_to_a_page_inside_the_folder(anon_client: TestClient, under_folder, monkeypatch):
    admin = {"username": "admin", "display_name": "Admin", "role": "admin", "source": "local"}
    monkeypatch.setattr(server.auth_module, "authenticate_user_detailed", lambda u, p: (admin, None))
    res = anon_client.post("/login", data={"username": "admin", "password": "x", "next": "//////"}, follow_redirects=False)
    assert res.status_code == 303
    assert res.headers["location"] == "/tpm-matrix/tasks"
    assert "set-cookie" in res.headers


def test_no_folder_changes_nothing(anon_client: TestClient):
    res = anon_client.get("/tasks", follow_redirects=False)
    assert res.headers["location"] == "/login?next=/tasks"
