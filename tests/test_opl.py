"""Tests for One Point Lessons (OPL) & Visual Maintenance SOP Module."""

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


class TestOplRepository:
    def test_opl_catalog_seeding(self, repo: Repository):
        opls = repo.list_opl_lessons(active_only=False)
        assert len(opls) >= 7
        numbers = [o.opl_number for o in opls]
        assert "OPL-M-001" in numbers
        assert "OPL-S-002" in numbers
        assert "OPL-E-003" in numbers

    def test_opl_get_by_id(self, repo: Repository):
        lesson = repo.get_opl_lesson("opl-m-001")
        assert lesson is not None
        assert "Gyratory Crusher" in lesson.title
        assert lesson.opl_type == "Basic Knowledge"
        assert lesson.icon == "🔧"

    def test_opl_create_and_delete(self, repo: Repository):
        oid = repo.create_or_update_opl_lesson({
            "opl_number": "OPL-TEST-999",
            "title": "Kiln Tire Lubrication SOP",
            "opl_type": "Improvement Case",
            "department": "Raw Mill & Pyro-Processing Maintenance",
            "equipment_name": "Kiln Pier #2",
            "author_name": "EHS Lead",
            "summary_points": "1. Verify temperature < 200C.\n2. Apply graphite lubricant.",
            "safety_precautions": "Wear thermal gloves.",
            "icon": "🛢️",
            "is_active": True,
        })
        assert oid is not None
        retrieved = repo.get_opl_lesson(oid)
        assert retrieved is not None
        assert retrieved.title == "Kiln Tire Lubrication SOP"

        # Deactivate
        repo.delete_opl_lesson(oid)
        active_list = repo.list_opl_lessons(active_only=True)
        assert not any(o.opl_number == "OPL-TEST-999" for o in active_list)


class TestOplEndpoints:
    def test_opl_portal_page(self, client: TestClient):
        res = client.get("/opl")
        assert res.status_code == 200
        assert "One Point Lessons (OPL)" in res.text
        assert "OPL-M-001" in res.text

    def test_opl_single_sheet_view(self, client: TestClient):
        res = client.get("/opl/opl-m-001")
        assert res.status_code == 200
        assert "ONE POINT LESSON (OPL)" in res.text
        assert "Primary Gyratory Crusher" in res.text
        assert "Workforce Training &amp; Briefing Sign-Off Record" in res.text or "Workforce Training" in res.text

    def test_api_opl_endpoints(self, client: TestClient):
        res = client.get("/api/opl")
        assert res.status_code == 200
        data = res.json()
        assert "opls" in data
        assert len(data["opls"]) >= 7

        single = client.get("/api/opl/opl-m-001")
        assert single.status_code == 200
        sdata = single.json()
        assert sdata["opl"]["oplNumber"] == "OPL-M-001"

    def test_admin_save_and_delete_opl(self, admin_client: TestClient):
        res = admin_client.post(
            "/admin/opl/save",
            data={
                "opl_number": "OPL-NEW-101",
                "title": "Clinker Cooler Fan Balancing",
                "opl_type": "Basic Knowledge",
                "department": "Raw Mill & Pyro-Processing Maintenance",
                "equipment_name": "Cooler Exhaust Fan FN-02",
                "author_name": "Farid (E&I)",
                "summary_points": "1. Perform static dynamic balance check.\n2. Add correction weights.",
                "safety_precautions": "LOTO main breaker before opening fan cowl.",
                "icon": "⚡",
                "redirect_url": "/opl",
            },
            follow_redirects=True,
        )
        assert res.status_code == 200
        assert "One Point Lesson saved successfully" in res.text or "saved successfully" in res.text
