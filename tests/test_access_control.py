"""Sign-in is required everywhere, and each role only sees what it should."""

from __future__ import annotations

import pytest
from starlette.testclient import TestClient

import app.server as server
from app.auth import SESSION_COOKIE_NAME, create_session_token


def sign_in(client: TestClient, user: dict) -> TestClient:
    client.cookies.set(SESSION_COOKIE_NAME, create_session_token(user))
    return client

SUPERVISOR = {
    "username": "aziz.abdullah",
    "display_name": "Abdul Aziz Bin Abdullah",
    "email": "aziz.abdullah@hume.net",
    "title": "Maintenance Supervisor",
    "role": "supervisor",
    "source": "ldap",
}
VIEWER = {
    "username": "ridzuan.hashim",
    "display_name": "Mohd Ridzuan Bin Hashim",
    "email": "ridzuan.hashim@hume.net",
    "title": "Senior Mechanical Technician - Crusher",
    "role": "viewer",
    "employee_id": "emp-101",
    "source": "ldap",
}


class TestSignInRequired:
    @pytest.mark.parametrize("path", ["/", "/employee/emp-101", "/assess/emp-101", "/reports", "/opl", "/deployment", "/admin"])
    def test_pages_redirect_to_login(self, anon_client: TestClient, path: str):
        res = anon_client.get(path, follow_redirects=False)
        assert res.status_code == 302
        assert res.headers["location"].startswith("/login?next=")

    @pytest.mark.parametrize(
        "path",
        ["/api/employees", "/api/employees/emp-101", "/api/auth/ldap-users", "/deployment/backup/db", "/reports/individual/download?employee=emp-101"],
    )
    def test_data_is_not_served_without_login(self, anon_client: TestClient, path: str):
        res = anon_client.get(path, follow_redirects=False)
        assert res.status_code in (302, 401)
        assert "employees" not in res.text

    def test_anonymous_cannot_submit_assessment(self, anon_client: TestClient):
        res = anon_client.post(
            "/api/assessments",
            json={"employeeId": "emp-101", "assessorName": "x", "cycleName": "c", "ratings": {"comp-1": 5}},
        )
        assert res.status_code == 401

    def test_health_and_login_stay_public(self, anon_client: TestClient):
        assert anon_client.get("/healthz").status_code == 200
        assert anon_client.get("/login").status_code == 200

    def test_login_never_redirects_to_another_site(self, anon_client: TestClient):
        res = anon_client.post(
            "/login",
            data={"username": "admin", "password": "admin123", "next": "https://evil.example/phish"},
            follow_redirects=False,
        )
        assert res.status_code == 303
        assert res.headers["location"] == "/tasks"
        assert server._safe_next("//evil.example") == "/"
        assert server._safe_next("/reports") == "/reports"


class TestViewer:
    def test_home_goes_to_own_profile(self, anon_client: TestClient):
        client = sign_in(anon_client, VIEWER)
        res = client.get("/", follow_redirects=False)
        assert res.status_code == 302
        assert res.headers["location"] == "/me"
        own = client.get("/me", follow_redirects=False)
        assert own.headers["location"] == "/employee/emp-101"

    def test_can_open_own_profile_chart_and_opl(self, anon_client: TestClient):
        client = sign_in(anon_client, VIEWER)
        page = client.get("/employee/emp-101")
        assert page.status_code == 200
        assert "New Assessment" not in page.text
        assert client.get("/employee/emp-101/chart.svg").status_code == 200
        assert client.get("/opl").status_code == 200

    @pytest.mark.parametrize("path", ["/employee/emp-102", "/assess/emp-101", "/reports", "/admin", "/deployment", "/api/employees"])
    def test_cannot_open_other_people_or_tools(self, anon_client: TestClient, path: str):
        client = sign_in(anon_client, VIEWER)
        res = client.get(path, follow_redirects=False)
        assert res.status_code == 403


class TestSupervisor:
    def test_home_shows_my_team_with_status(self, anon_client: TestClient):
        client = sign_in(anon_client, SUPERVISOR)
        page = client.get("/")
        assert page.status_code == 200
        assert "My Team" in page.text
        assert "Welcome, Abdul" in page.text
        assert "Mohd Ridzuan Bin Hashim" in page.text

    def test_can_switch_to_whole_plant(self, anon_client: TestClient):
        client = sign_in(anon_client, SUPERVISOR)
        page = client.get("/?view=all")
        assert page.status_code == 200
        assert "All Configured Departments" in page.text

    def test_can_assess_but_not_administer(self, anon_client: TestClient):
        client = sign_in(anon_client, SUPERVISOR)
        assert client.get("/assess/emp-101").status_code == 200
        assert client.get("/reports").status_code == 200
        assert client.get("/admin").status_code == 403
        assert client.get("/admin/system").status_code == 403
        assert client.get("/deployment/backup/db").status_code == 403

    def test_assessor_name_comes_from_the_login(self, anon_client: TestClient, repo):
        client = sign_in(anon_client, SUPERVISOR)
        page = client.get("/assess/emp-101").text
        assert 'name="assessor_name" value="Abdul Aziz Bin Abdullah"' in page
        res = client.post("/assess/emp-101", data={"rating_comp-1": "4"})
        assert res.status_code == 200
        latest = repo.get_profile("emp-101").assessments[0]
        assert latest.assessor_name == "Abdul Aziz Bin Abdullah"
        assert latest.cycle_name == server._quarter_cycle(__import__("datetime").date.today())


class TestRoleAtSignIn:
    def test_supervisor_with_a_team_stays_supervisor(self, repo, monkeypatch):
        monkeypatch.setattr(server, "repo", repo)
        user = server._finalize_user({k: v for k, v in SUPERVISOR.items() if k != "role"} | {"role": "supervisor"})
        assert user["role"] == "supervisor"

    def test_tracked_technician_becomes_viewer(self, repo, monkeypatch):
        monkeypatch.setattr(server, "repo", repo)
        user = server._finalize_user({k: v for k, v in VIEWER.items() if k not in ("role", "employee_id")} | {"role": "supervisor"})
        assert user["role"] == "viewer"
        assert user["employee_id"] == "emp-101"

    def test_admin_stays_admin(self, repo, monkeypatch):
        monkeypatch.setattr(server, "repo", repo)
        user = server._finalize_user({"username": "admin", "display_name": "System Administrator", "role": "admin"})
        assert user["role"] == "admin"


class TestAdminSplit:
    def test_plant_setup_has_no_it_content(self, client: TestClient):
        page = client.get("/admin").text
        assert "People, Departments" in page
        assert "Employee Setup" in page
        assert "Docker / Container" not in page
        assert "Linux VM" not in page

    def test_it_system_has_no_plant_setup_tabs(self, client: TestClient):
        page = client.get("/admin/system").text
        assert "EFLOW System Administration" in page
        assert "Docker / Container" in page
        assert "tab-employee-setup" not in page


class TestAdminUsersSetting:
    def test_listed_username_is_admin_whatever_ad_says(self, anon_client: TestClient, monkeypatch):
        import app.auth as auth

        user = dict(SUPERVISOR)
        sign_in(anon_client, user)
        assert anon_client.get("/admin").status_code == 403

        monkeypatch.setattr(auth, "ADMIN_USERS", {"aziz.abdullah"})
        assert anon_client.get("/admin").status_code == 200
        assert server._finalize_user(user)["role"] == "admin" or server._role_of(user) == "admin"
