from pathlib import Path
import shutil
import pytest
from starlette.testclient import TestClient

from app.auth import SESSION_COOKIE_NAME, create_session_token
from app.repository import DB_PATH, Repository

ADMIN_USER = {
    "username": "admin",
    "display_name": "System Administrator",
    "email": "admin@hume.net",
    "role": "admin",
    "source": "local",
}


def _remove_sample_team(repository: Repository) -> None:
    import importlib.util

    script = Path(__file__).resolve().parent.parent / "seed" / "sample_team.py"
    spec = importlib.util.spec_from_file_location("sample_team", script)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    module.remove(repository)


@pytest.fixture()
def repo(tmp_path: Path) -> Repository:
    target = tmp_path / "matrix.db"
    shutil.copy(DB_PATH, target)
    repository = Repository(target)
    _remove_sample_team(repository)  # try-out data must not change what the tests count
    return repository


@pytest.fixture()
def anon_client(repo: Repository, monkeypatch: pytest.MonkeyPatch) -> TestClient:
    """A client that has not signed in."""
    import app.server as server

    monkeypatch.setattr(server, "repo", repo)
    monkeypatch.setattr(server, "OUTPUT_DIR", repo.db_path.parent / "reports")
    return TestClient(server.app)


@pytest.fixture()
def client(anon_client: TestClient) -> TestClient:
    """A signed-in client (administrator). Every page now requires a login."""
    anon_client.cookies.set(SESSION_COOKIE_NAME, create_session_token(ADMIN_USER))
    return anon_client


def sign_in(client: TestClient, user: dict) -> TestClient:
    client.cookies.set(SESSION_COOKIE_NAME, create_session_token(user))
    return client
