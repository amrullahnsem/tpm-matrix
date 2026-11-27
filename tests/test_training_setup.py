"""Tests for Training Setup & Management System (Hume Cement Gopeng Works)."""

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


class TestTrainingRepository:
    def test_training_course_catalog_seeding(self, repo: Repository):
        courses = repo.list_training_courses(active_only=False)
        assert len(courses) >= 14
        codes = [c.course_code for c in courses]
        assert "TRN-AM-01" in codes
        assert "TRN-PM-02" in codes
        assert "TRN-LOTO-07" in codes

    def test_create_and_delete_course(self, repo: Repository):
        cid = repo.create_training_course({
            "course_code": "TRN-TEST-99",
            "title": "Kiln Alignment & Roller Bearing Overhaul",
            "competency_id": "comp-2",
            "department": "Raw Mill & Pyro-Processing Maintenance",
            "provider": "FLSmidth Support Asia",
            "duration_hours": 24,
            "is_active": True,
        })
        assert cid is not None
        courses = repo.list_training_courses(active_only=True)
        created = next(c for c in courses if c.course_code == "TRN-TEST-99")
        assert created.title == "Kiln Alignment & Roller Bearing Overhaul"
        assert created.duration_hours == 24

        # Deactivate
        repo.delete_training_course(created.id)
        active_courses = repo.list_training_courses(active_only=True)
        assert not any(c.course_code == "TRN-TEST-99" for c in active_courses)

    def test_assign_and_update_training(self, repo: Repository):
        emp = repo.list_employees()[0]
        rec_id = repo.assign_training({
            "employee_id": emp.id,
            "title": "Autonomous Maintenance CIL Protocol",
            "provider": "Malaysia TPM Institute",
            "completion_date": "2026-11-15",
            "status": "Scheduled",
            "reassessment_cycle": "2026 Q4 Periodic Review",
        })
        assert rec_id is not None

        # Verify in employee profile
        profile = repo.get_profile(emp.id)
        matching = [t for t in profile.training if t.id == rec_id]
        assert len(matching) == 1
        assert matching[0].status == "Scheduled"

        # Update status to Completed
        repo.update_training_status(rec_id, "Completed", "2026-11-15")
        profile2 = repo.get_profile(emp.id)
        matching2 = [t for t in profile2.training if t.id == rec_id]
        assert matching2[0].status == "Completed"


class TestTrainingEndpoints:
    def test_admin_portal_training_tab(self, admin_client: TestClient):
        res = admin_client.get("/admin?tab=training-setup")
        assert res.status_code == 200
        assert "Training Setup &amp; Matrix" in res.text or "Training Setup & Matrix" in res.text
        assert "Course Catalog" in res.text
        assert "Schedule / Assign Training" in res.text

    def test_admin_training_route(self, admin_client: TestClient):
        res = admin_client.get("/admin/training")
        assert res.status_code == 200
        assert "tab-training-setup" in res.text

    def test_api_training_catalog_and_records(self, client: TestClient):
        res = client.get("/api/training/courses")
        assert res.status_code == 200
        data = res.json()
        assert "courses" in data
        assert len(data["courses"]) >= 14

        rec_res = client.get("/api/training/records")
        assert rec_res.status_code == 200
        rec_data = rec_res.json()
        assert "records" in rec_data

    def test_assign_training_post(self, admin_client: TestClient, repo: Repository):
        emp = repo.list_employees()[0]
        res = admin_client.post(
            "/admin/training/assign",
            data={
                "employee_id": emp.id,
                "title": "Conveyor Belt Alignment & Tensioning",
                "provider": "Continental Belting",
                "completion_date": "2026-12-01",
                "status": "Scheduled",
                "reassessment_cycle": "2026 Q4 Periodic Review",
                "redirect_url": "/admin?tab=training-setup",
            },
            follow_redirects=True,
        )
        assert res.status_code == 200
        assert "Training scheduled successfully" in res.text or "scheduled" in res.text

    def test_update_record_status_post(self, admin_client: TestClient, repo: Repository):
        emp = repo.list_employees()[0]
        rec_id = repo.assign_training({
            "employee_id": emp.id,
            "title": "Hydraulic System Maintenance",
            "provider": "FLSmidth Support",
            "completion_date": "2026-10-20",
            "status": "In Progress",
            "reassessment_cycle": "2026 Q4 Periodic Review",
        })

        res = admin_client.post(
            "/admin/training/record/status",
            data={
                "record_id": rec_id,
                "status": "Completed",
                "completion_date": "2026-10-25",
                "redirect_url": f"/employee/{emp.id}",
            },
            follow_redirects=True,
        )
        assert res.status_code == 200
        assert "Training status updated successfully" in res.text or "status updated" in res.text

    def test_employee_dashboard_displays_training_and_gaps(self, client: TestClient, repo: Repository):
        emp = repo.list_employees()[0]
        res = client.get(f"/employee/{emp.id}")
        assert res.status_code == 200
        assert "Training History &amp; Schedules" in res.text or "Training History" in res.text
        assert "Schedule / Log Training" in res.text
