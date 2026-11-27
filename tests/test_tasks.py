"""My Tasks: each person sees what is waiting for them."""

from __future__ import annotations

import datetime as dt

from starlette.testclient import TestClient

import app.server as server
from app import tasks as rules
from app.auth import SESSION_COOKIE_NAME, create_session_token
from app.repository import Repository

SUPERVISOR = {"username": "aziz.abdullah", "display_name": "Abdul Aziz Bin Abdullah", "role": "supervisor", "source": "ldap"}
VIEWER = {
    "username": "ridzuan.hashim", "display_name": "Mohd Ridzuan Bin Hashim",
    "role": "viewer", "employee_id": "emp-101", "source": "ldap",
}
TEAM = ["emp-101", "emp-102", "emp-103", "emp-104", "emp-105"]
NOV = dt.date(2026, 11, 13)   # emp-101 was last assessed on 2026-10-19, inside this quarter


def sign_in(client: TestClient, user: dict) -> TestClient:
    client.cookies.set(SESSION_COOKIE_NAME, create_session_token(user))
    return client


def build(repo: Repository, today: dt.date, team=TEAM, own=None, warnings=()):
    return rules.build(get_profile=repo.get_profile, team_ids=list(team), own_id=own, setup_warnings=warnings, today=today)


class TestReviewCycle:
    def test_quarter_bounds(self):
        assert rules.quarter_bounds(NOV) == (dt.date(2026, 10, 1), dt.date(2026, 12, 31))
        assert rules.quarter_bounds(NOV, -1) == (dt.date(2026, 7, 1), dt.date(2026, 9, 30))
        assert rules.quarter_bounds(dt.date(2026, 12, 31), 1) == (dt.date(2027, 1, 1), dt.date(2027, 3, 31))
        assert rules.cycle_name(NOV) == "2026 Q4"


class TestSupervisorTasks:
    def test_people_not_assessed_this_cycle_are_tasks(self, repo: Repository):
        data = build(repo, NOV)
        assess = {t.employee_id for t in data["tasks"] if t.kind == "assess"}
        assert assess == {"emp-102", "emp-103", "emp-104", "emp-105"}
        assert data["progress"] == {"total": 5, "done": 1}
        first = next(t for t in data["tasks"] if t.kind == "assess")
        assert first.url.startswith("/assess/") and first.action == "Assess now"
        assert first.due == dt.date(2026, 12, 31)

    def test_assessed_person_gets_follow_up_tasks_instead(self, repo: Repository):
        kinds = {t.kind for t in build(repo, NOV)["tasks"] if t.employee_id == "emp-101"}
        assert kinds == {"finish", "training"}   # skills still unchecked + gaps with no training booked

    def test_due_soon_in_the_last_month_of_the_quarter(self, repo: Repository):
        early = next(t for t in build(repo, NOV)["tasks"] if t.employee_id == "emp-102")
        late = next(t for t in build(repo, dt.date(2026, 12, 15))["tasks"] if t.employee_id == "emp-102")
        assert early.urgency == "later"
        assert late.urgency == "soon"

    def test_missing_a_whole_cycle_is_overdue_and_listed_first(self, repo: Repository):
        data = build(repo, dt.date(2027, 5, 10))   # emp-101 last assessed Oct 2026, so Q1 2027 was missed
        assert data["tasks"][0].employee_id == "emp-101"
        assert data["tasks"][0].urgency == "overdue"
        assert data["tasks"][0].due_label == "Overdue"
        assert data["counts"]["overdue"] == 1

    def test_task_disappears_once_the_assessment_is_saved(self, repo: Repository):
        repo.record_assessment(
            employee_id="emp-102", assessor_name="Abdul Aziz Bin Abdullah", cycle_name="2026 Q4 Periodic Review",
            assessment_date=NOV.isoformat(), ratings={"comp-1": 4},
        )
        data = build(repo, NOV)
        assert "emp-102" not in {t.employee_id for t in data["tasks"] if t.kind == "assess"}
        assert data["progress"]["done"] == 2

    def test_booked_training_clears_the_training_task(self, repo: Repository):
        repo.ensure_training_tables()
        repo.assign_training({"employee_id": "emp-101", "title": "LOTO refresher", "status": "Scheduled", "completion_date": "2026-12-01"})
        kinds = {t.kind for t in build(repo, NOV)["tasks"] if t.employee_id == "emp-101"}
        assert "training" not in kinds


class TestOwnAndSetupTasks:
    def test_technician_sees_only_their_own_items(self, repo: Repository):
        data = build(repo, NOV, team=[], own="emp-101")
        assert data["tasks"] and all(t.kind == "own" and t.employee_id == "emp-101" for t in data["tasks"])
        assert any("need training" in t.title for t in data["tasks"])
        assert data["progress"]["total"] == 0

    def test_information_only_items_do_not_count_as_waiting(self, repo: Repository):
        data = build(repo, NOV, team=[], own="emp-102")   # not assessed this cycle: an FYI for the technician
        info = [t for t in data["tasks"] if t.urgency == "info"]
        assert info and data["counts"]["action"] == len(data["tasks"]) - len(info)

    def test_setup_warnings_become_admin_tasks(self, repo: Repository):
        data = build(repo, NOV, team=[], warnings=[{"tab": "positions", "text": "1 job position with no required skill levels"}])
        assert data["tasks"][0].kind == "setup"
        assert data["tasks"][0].url == "/admin?tab=positions"


class TestTasksPage:
    def test_supervisor_page_lists_tasks_and_badge(self, anon_client: TestClient):
        page = sign_in(anon_client, SUPERVISOR).get("/tasks")
        assert page.status_code == 200
        assert "Assess Ahmad Faizal Bin Othman" in page.text
        assert "Assess now" in page.text
        assert 'class="badge"' in page.text
        assert "people assessed" in page.text

    def test_badge_shows_on_other_pages_too(self, anon_client: TestClient):
        assert 'class="badge"' in sign_in(anon_client, SUPERVISOR).get("/reports").text

    def test_viewer_can_open_my_tasks(self, anon_client: TestClient):
        page = sign_in(anon_client, VIEWER).get("/tasks")
        assert page.status_code == 200
        assert "need training" in page.text
        assert "Assess now" not in page.text

    def test_all_caught_up_message(self, client: TestClient):
        page = client.get("/tasks")   # the admin supervises nobody and setup is complete
        assert page.status_code == 200
        assert "all caught up" in page.text
        assert 'class="badge"' not in page.text

    def test_anonymous_is_sent_to_login(self, anon_client: TestClient):
        res = anon_client.get("/tasks", follow_redirects=False)
        assert res.status_code == 302 and res.headers["location"].startswith("/login")

    def test_login_lands_on_my_tasks(self, anon_client: TestClient):
        res = anon_client.post("/login", data={"username": "admin", "password": "admin123", "next": "/"}, follow_redirects=False)
        assert res.headers["location"] == "/tasks"

    def test_saving_offers_the_next_person(self, anon_client: TestClient):
        client = sign_in(anon_client, SUPERVISOR)
        res = client.post("/assess/emp-102", data={"rating_comp-1": "4"})
        assert res.status_code == 200
        assert "Next: Assess" in res.text
        assert "/assess/emp-102" not in res.text.split("Next: Assess")[0].rsplit("<a", 1)[1]
        # and the saved person is no longer a pending assessment
        pending = {t.employee_id for t in server._tasks_for(SUPERVISOR)["tasks"] if t.kind == "assess"}
        assert "emp-102" not in pending
