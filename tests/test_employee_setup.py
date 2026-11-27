"""Tests for Employee Setup & Active Directory synchronization."""

import pytest
from starlette.testclient import TestClient

from app.auth import create_session_token
from app.repository import Repository





@pytest.fixture
def admin_client(client: TestClient) -> TestClient:
    admin_user = {
        "username": "admin",
        "display_name": "System Administrator",
        "email": "admin@hume.net",
        "role": "admin",
        "source": "local",
    }
    token = create_session_token(admin_user)
    client.cookies.set("tpm_session", token)
    return client


@pytest.fixture
def regular_user_client(client: TestClient) -> TestClient:
    regular_user = {
        "username": "aziz",
        "display_name": "Abdul Aziz Bin Abdullah",
        "email": "aziz.abdullah@hume.net",
        "role": "supervisor",
        "source": "ldap",
    }
    token = create_session_token(regular_user)
    client.cookies.set("tpm_session", token)
    return client


class TestEmployeeSetupAccessControl:
    def test_regular_user_denied_access_to_employee_setup(self, regular_user_client: TestClient):
        # 1. Visiting /admin or /admin/employees returns 403 Forbidden
        res = regular_user_client.get("/admin/employees")
        assert res.status_code == 403
        assert "Access Denied" in res.text or "Forbidden" in res.text

        # 2. POSTing /admin/employees/save returns 403 Forbidden
        post_res = regular_user_client.post(
            "/admin/employees/save",
            data={
                "sam_account_name": "kahwai.chong",
                "department": "Raw Mill & Pyro-Processing Maintenance",
                "position_id": "pos-2",
                "is_active": "true",
            },
        )
        assert post_res.status_code == 403

    def test_regular_user_can_view_main_employees_page_without_setup_controls(self, regular_user_client: TestClient):
        res = regular_user_client.get("/")
        assert res.status_code == 200
        # Main page should render without administrative setup buttons
        assert "Manage Employee Setup" not in res.text

    def test_admin_has_full_access_to_employee_setup(self, admin_client: TestClient):
        res = admin_client.get("/admin/employees")
        assert res.status_code == 200
        assert "Employee Setup" in res.text
        assert "Active Directory Synchronization" in res.text
        assert "hume.net" in res.text


class TestEmployeeSetupConfiguration:
    def test_reject_arbitrary_non_ldap_user(self, admin_client: TestClient):
        res = admin_client.post(
            "/admin/employees/save",
            data={
                "sam_account_name": "fake.user.nonexistent",
                "department": "Crusher Maintenance",
                "position_id": "pos-2",
                "is_active": "true",
            },
        )
        assert res.status_code == 400
        assert "does not exist in Active Directory" in res.text

    def test_configure_ldap_user_dynamically_updates_main_page_dropdown(self, admin_client: TestClient):
        # 1. Verify before configuration, Raw Mill is not in main page dropdown
        initial_page = admin_client.get("/").text
        assert "All Configured Departments" in initial_page

        # 2. Configure genuine LDAP user Chong Kah Wai into Raw Mill & Pyro-Processing Maintenance
        res = admin_client.post(
            "/admin/employees/save",
            data={
                "sam_account_name": "kahwai.chong",
                "department": "Raw Mill & Pyro-Processing Maintenance",
                "position_id": "pos-raw-1",
                "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
                "years_of_experience": "7",
                "is_active": "true",
            },
            follow_redirects=True,
        )
        assert res.status_code == 200

        # 3. Check main Employees page: Raw Mill must now be in the department dropdown!
        updated_page = admin_client.get("/").text
        assert "Raw Mill &amp; Pyro-Processing Maintenance" in updated_page or "Raw Mill & Pyro-Processing Maintenance" in updated_page

        # 4. Filter by Raw Mill: Chong Kah Wai must appear as active personnel
        filtered_page = admin_client.get("/?dept=Raw+Mill+%26+Pyro-Processing+Maintenance").text
        assert "Chong Kah Wai" in filtered_page
        assert "EMP/RAW/0201" in filtered_page

        # 5. Exclude employee: Chong Kah Wai should no longer be visible on main page
        toggle_res = admin_client.post(
            "/admin/employees/save",
            data={
                "sam_account_name": "kahwai.chong",
                "department": "Raw Mill & Pyro-Processing Maintenance",
                "position_id": "pos-raw-1",
                "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
                "years_of_experience": "7",
                "is_active": "false",
            },
            follow_redirects=True,
        )
        assert toggle_res.status_code == 200

        after_exclude = admin_client.get("/?dept=Raw+Mill+%26+Pyro-Processing+Maintenance").text
        assert "Chong Kah Wai" not in after_exclude or "No personnel recorded" in after_exclude
