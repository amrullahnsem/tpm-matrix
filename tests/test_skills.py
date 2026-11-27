"""Assigned skills: a supervisor picks a department, people and skills; each person sees them under My Skills."""

from __future__ import annotations

import datetime as dt

from starlette.testclient import TestClient

import app.server as server
from app import tasks as rules
from app.auth import SESSION_COOKIE_NAME, create_session_token
from app.repository import Repository

SUPERVISOR = {"username": "aziz.abdullah", "display_name": "Abdul Aziz Bin Abdullah", "role": "supervisor", "source": "ldap"}
TECH = {
    "username": "ridzuan.hashim", "display_name": "Mohd Ridzuan Bin Hashim",
    "role": "viewer", "employee_id": "emp-101", "source": "ldap",
}
QUESTIONS = [{"question": "First?", "a": "right", "b": "wrong", "correct": "a"}]
TODAY = dt.date.today()
DUE = (TODAY + dt.timedelta(days=30)).isoformat()


def sign_in(client: TestClient, user: dict) -> TestClient:
    client.cookies.set(SESSION_COOKIE_NAME, create_session_token(user))
    server._clear_task_cache()
    return client


def skill_with_status(repo: Repository, status: str, employee_id: str = "emp-101") -> str:
    return next(g.competency_id for g in repo.get_profile(employee_id).gaps if g.status.value == status)


def progress(repo: Repository, employee_id: str = "emp-101") -> dict[str, dict]:
    items = rules.skill_progress(
        repo.list_skill_assignments(employee_id), repo.list_assignments(employee_id), repo.get_profile(employee_id), TODAY
    )
    return {i["competency_id"]: i for i in items}


class TestAssigning:
    def test_assigns_each_skill_to_each_person(self, repo: Repository):
        result = repo.assign_skills(["emp-101", "emp-102"], ["comp-1", "comp-2"], "Boss", DUE)
        assert result["created"] == 4
        assert len(repo.list_skill_assignments("emp-101")) == 2
        assert {s["employee_id"] for s in repo.list_skill_assignments()} == {"emp-101", "emp-102"}

    def test_assigning_again_only_updates_the_due_date(self, repo: Repository):
        repo.assign_skills(["emp-101"], ["comp-1"], "Boss", DUE)
        later = (TODAY + dt.timedelta(days=60)).isoformat()
        result = repo.assign_skills(["emp-101"], ["comp-1"], "Boss", later)
        assert result == {"created": 0, "updated": 1, "exercises": 0}
        assert [s["due_date"] for s in repo.list_skill_assignments("emp-101")] == [later]

    def test_needs_people_and_skills(self, repo: Repository):
        for people, skills in (([], ["comp-1"]), (["emp-101"], [])):
            try:
                repo.assign_skills(people, skills, "Boss", DUE)
            except ValueError:
                continue
            raise AssertionError("expected a ValueError")

    def test_exercises_for_the_skill_are_handed_out(self, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.save_exercise({"title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": 100}, QUESTIONS)
        result = repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        assert result["exercises"] == 1
        assert [a["title"] for a in repo.list_assignments("emp-101")] == ["Basics quiz"]

    def test_remove(self, repo: Repository):
        repo.assign_skills(["emp-101"], ["comp-1"], "Boss", DUE)
        assignment_id = repo.list_skill_assignments("emp-101")[0]["id"]
        assert repo.remove_skill_assignment(assignment_id) == "emp-101"
        assert repo.list_skill_assignments("emp-101") == []
        assert repo.remove_skill_assignment(assignment_id) is None


class TestProgress:
    def test_skill_already_at_the_required_level_is_passed(self, repo: Repository):
        skill = skill_with_status(repo, "Achieved")
        repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        assert progress(repo)[skill]["state"] == "passed"

    def test_skill_without_exercise_waits_for_the_supervisor(self, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        assert progress(repo)[skill]["state"] == "assess"

    def test_passing_the_exercise_passes_the_skill(self, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.save_exercise({"title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": 100}, QUESTIONS)
        repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        item = progress(repo)[skill]
        assert item["state"] == "todo" and item["next_exercise"]["title"] == "Basics quiz"

        exercise = repo.get_exercise(item["next_exercise"]["exercise_id"])
        repo.submit_assignment(item["next_exercise"]["id"], answers={exercise["questions"][0]["id"]: "a"})
        item = progress(repo)[skill]
        assert item["state"] == "passed" and item["by_exercise"] is True
        # the rating on the profile is untouched: it is still a gap there
        assert skill_with_status(repo, "Gap") == skill

    def test_failed_exercise_keeps_the_skill_open(self, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.save_exercise({"title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": 100}, QUESTIONS)
        repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        item = progress(repo)[skill]
        exercise = repo.get_exercise(item["next_exercise"]["exercise_id"])
        repo.submit_assignment(item["next_exercise"]["id"], answers={exercise["questions"][0]["id"]: "b"})
        assert progress(repo)[skill]["state"] == "todo"

    def test_overdue_flag(self, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.assign_skills(["emp-101"], [skill], "Boss", (TODAY - dt.timedelta(days=1)).isoformat())
        assert progress(repo)[skill]["overdue"] is True


class TestPages:
    def test_supervisor_picks_department_and_sees_its_people(self, anon_client: TestClient):
        client = sign_in(anon_client, SUPERVISOR)
        page = client.get("/skills").text
        assert "Choose a department" in page and "Crusher Maintenance" in page
        page = client.get("/skills?dept=Crusher+Maintenance").text
        assert "Mohd Ridzuan Bin Hashim" in page
        assert "Tan Wei Lun" not in page  # he is in another department

    def test_assign_through_the_form(self, anon_client: TestClient, repo: Repository):
        client = sign_in(anon_client, SUPERVISOR)
        skill = skill_with_status(repo, "Gap")
        res = client.post(
            "/skills/assign",
            data={"dept": "Crusher Maintenance", "employee_ids": ["emp-101", "emp-102"], "competency_ids": [skill], "due_date": DUE},
        )
        assert "2 skill assignments added for 2 people" in res.text
        assert "Assigned in Crusher Maintenance" in res.text
        assert len(repo.list_skill_assignments()) == 2

    def test_form_needs_a_person_and_a_skill(self, anon_client: TestClient, repo: Repository):
        client = sign_in(anon_client, SUPERVISOR)
        res = client.post("/skills/assign", data={"dept": "Crusher Maintenance", "competency_ids": ["comp-1"], "due_date": DUE})
        assert "Please tick at least one person" in res.text
        assert repo.list_skill_assignments() == []

    def test_remove_through_the_form(self, anon_client: TestClient, repo: Repository):
        client = sign_in(anon_client, SUPERVISOR)
        repo.assign_skills(["emp-101"], ["comp-1"], "Boss", DUE)
        assignment_id = repo.list_skill_assignments()[0]["id"]
        res = client.post("/skills/remove", data={"id": assignment_id, "dept": "Crusher Maintenance"})
        assert "Skill removed" in res.text
        assert repo.list_skill_assignments() == []

    def test_person_sees_assigned_skills_and_can_start(self, anon_client: TestClient, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.save_exercise({"title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": 100}, QUESTIONS)
        repo.assign_skills(["emp-101"], [skill], "Abdul Aziz Bin Abdullah", DUE)
        client = sign_in(anon_client, TECH)
        page = client.get("/my-skills").text
        name = next(c.name for c in repo.list_competencies() if c.id == skill)
        assert name in page and "Basics quiz" in page and "/training/" in page
        assert "My Skills" in client.get("/tasks").text  # menu entry

    def test_person_with_nothing_assigned(self, anon_client: TestClient):
        client = sign_in(anon_client, TECH)
        assert "No skills assigned" in client.get("/my-skills").text

    def test_viewer_cannot_assign(self, anon_client: TestClient, repo: Repository):
        client = sign_in(anon_client, TECH)
        assert client.get("/skills").status_code == 403
        res = client.post("/skills/assign", data={"employee_ids": ["emp-102"], "competency_ids": ["comp-1"]})
        assert res.status_code == 403
        assert repo.list_skill_assignments() == []


class TestTasks:
    def test_supervisor_gets_a_task_for_skills_without_exercise(self, anon_client: TestClient, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.record_assessment(  # assessed this cycle, so no full-assessment task hides it
            employee_id="emp-101", assessor_name="Boss", cycle_name="Test", assessment_date=TODAY.isoformat(),
            ratings={skill: 0}, remarks="",
        )
        repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        client = sign_in(anon_client, SUPERVISOR)
        name = next(c.name for c in repo.list_competencies() if c.id == skill)
        assert f"Assess Mohd Ridzuan Bin Hashim on {name}" in client.get("/tasks").text

    def test_person_gets_the_exercise_as_a_task(self, anon_client: TestClient, repo: Repository):
        skill = skill_with_status(repo, "Gap")
        repo.save_exercise({"title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": 100}, QUESTIONS)
        repo.assign_skills(["emp-101"], [skill], "Boss", DUE)
        client = sign_in(anon_client, TECH)
        assert "Training: Basics quiz" in client.get("/tasks").text
