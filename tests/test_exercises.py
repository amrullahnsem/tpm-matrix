"""Training exercises: a supervisor sets one for a skill, the person completes it, progress updates."""

from __future__ import annotations

import datetime as dt

import pytest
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
OTHER_TECH = {"username": "faizal.othman", "display_name": "Ahmad Faizal Bin Othman", "role": "viewer", "employee_id": "emp-102"}
QUESTIONS = [
    {"question": "First?", "a": "right", "b": "wrong", "correct": "a"},
    {"question": "Second?", "a": "wrong", "b": "right", "c": "also wrong", "correct": "b"},
]


def sign_in(client: TestClient, user: dict) -> TestClient:
    client.cookies.set(SESSION_COOKIE_NAME, create_session_token(user))
    server._clear_task_cache()
    return client


def gap_skill(repo: Repository, employee_id: str = "emp-101") -> str:
    return next(g.competency_id for g in repo.get_profile(employee_id).gaps if g.status.value == "Gap")


def make_quiz(repo: Repository, skill: str, pass_mark: int = 100) -> str:
    return repo.save_exercise({"title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": pass_mark}, QUESTIONS)


def answers(repo: Repository, exercise_id: str, letters: str) -> dict[str, str]:
    return {q["id"]: letter for q, letter in zip(repo.get_exercise(exercise_id)["questions"], letters)}


class TestCreating:
    def test_quiz_and_read_exercises(self, repo: Repository):
        quiz = repo.get_exercise(make_quiz(repo, "comp-4", 80))
        assert quiz["kind"] == "quiz" and quiz["pass_mark"] == 80
        assert [q["correct"] for q in quiz["questions"]] == ["a", "b"]
        assert len(quiz["questions"][1]["options"]) == 3
        read = repo.save_exercise({"title": "Read LOTO", "kind": "read", "competency_id": "comp-107", "instructions": "Read it"})
        assert repo.get_exercise(read)["questions"] == []

    @pytest.mark.parametrize(
        "data, questions, message",
        [
            ({"title": "", "kind": "read", "competency_id": "comp-4", "instructions": "x"}, [], "title"),
            ({"title": "T", "kind": "video", "competency_id": "comp-4"}, [], "type of exercise"),
            ({"title": "T", "kind": "read", "competency_id": "comp-4"}, [], "what the person should read"),
            ({"title": "T", "kind": "read", "competency_id": "nope", "instructions": "x"}, [], "choose the skill"),
            ({"title": "T", "kind": "quiz", "competency_id": "comp-4"}, [], "at least one question"),
            ({"title": "T", "kind": "quiz", "competency_id": "comp-4"}, [{"question": "Q", "a": "x", "b": "y"}], "which answer is correct"),
            ({"title": "T", "kind": "quiz", "competency_id": "comp-4"}, [{"question": "Q", "a": "x", "correct": "a"}], "answers A and B"),
            ({"title": "T", "kind": "quiz", "competency_id": "comp-4", "pass_mark": 150}, QUESTIONS, "between 1 and 100"),
        ],
    )
    def test_bad_exercises_are_rejected_clearly(self, repo: Repository, data, questions, message):
        with pytest.raises(ValueError, match=message):
            repo.save_exercise(data, questions)


class TestAssigningAndDoing:
    def test_assign_skips_people_who_already_have_it_open(self, repo: Repository):
        ex = make_quiz(repo, "comp-4")
        assert repo.assign_exercise(ex, ["emp-101", "emp-102", "emp-101"], "Sup", "2026-12-01") == 2
        assert repo.assign_exercise(ex, ["emp-101"], "Sup", None) == 0
        assert repo.assign_exercise(ex, ["emp-nobody"], "Sup", None) == 0
        with pytest.raises(ValueError, match="not a valid date"):
            repo.assign_exercise(ex, ["emp-103"], "Sup", "soon")

    def test_failing_then_passing_a_quiz(self, repo: Repository):
        ex = make_quiz(repo, "comp-4", pass_mark=100)
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        assignment = repo.list_assignments("emp-101")[0]
        before = len(repo.get_profile("emp-101").training)

        first = repo.submit_assignment(assignment["id"], answers(repo, ex, "aa"))
        assert (first["status"], first["score"], first["attempts"]) == ("failed", 50, 1)
        assert [r["correct"] for r in first["review"]] == [True, False]
        assert len(repo.get_profile("emp-101").training) == before   # nothing in history until passed

        second = repo.submit_assignment(assignment["id"], answers(repo, ex, "ab"))
        assert (second["status"], second["score"], second["attempts"]) == ("passed", 100, 2)
        assert second["completed_at"] == dt.date.today().isoformat()
        history = repo.get_profile("emp-101").training
        assert len(history) == before + 1
        assert any("Basics quiz" in t.title and "Quiz passed, 100%" in (t.provider or "") for t in history)

        with pytest.raises(ValueError, match="already completed"):
            repo.submit_assignment(assignment["id"], answers(repo, ex, "ab"))

    def test_every_question_must_be_answered(self, repo: Repository):
        ex = make_quiz(repo, "comp-4")
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        assignment = repo.list_assignments("emp-101")[0]
        with pytest.raises(ValueError, match="Not answered: 2"):
            repo.submit_assignment(assignment["id"], {repo.get_exercise(ex)["questions"][0]["id"]: "a"})
        assert repo.get_assignment(assignment["id"])["attempts"] == 0

    def test_read_exercise_needs_the_confirmation_tick(self, repo: Repository):
        ex = repo.save_exercise({"title": "Read LOTO", "kind": "read", "competency_id": "comp-107", "instructions": "Read it"})
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        assignment = repo.list_assignments("emp-101")[0]
        with pytest.raises(ValueError, match="tick the box"):
            repo.submit_assignment(assignment["id"])
        assert repo.submit_assignment(assignment["id"], confirmed=True)["status"] == "passed"

    def test_passing_does_not_change_the_skill_rating(self, repo: Repository):
        skill = gap_skill(repo)
        rating = next(g.rating_score for g in repo.get_profile("emp-101").gaps if g.competency_id == skill)
        ex = make_quiz(repo, skill)
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        repo.submit_assignment(repo.list_assignments("emp-101")[0]["id"], answers(repo, ex, "ab"))
        after = next(g.rating_score for g in repo.get_profile("emp-101").gaps if g.competency_id == skill)
        assert after == rating   # only the supervisor's re-assessment changes the rating


class TestTasks:
    TODAY = dt.date(2026, 11, 13)

    def _build(self, repo, team=("emp-101",), own=None, today=None):
        return rules.build(
            get_profile=repo.get_profile, team_ids=list(team), own_id=own, setup_warnings=[],
            today=today or self.TODAY, get_assignments=repo.list_assignments,
        )["tasks"]

    def test_person_gets_a_training_task_with_the_due_date(self, repo: Repository):
        ex = make_quiz(repo, gap_skill(repo))
        repo.assign_exercise(ex, ["emp-101"], "Sup", "2026-11-30")
        task = next(t for t in self._build(repo, team=[], own="emp-101") if t.kind == "exercise")
        assert task.title == "Training: Basics quiz"
        assert (task.action, task.urgency, task.due) == ("Start", "later", dt.date(2026, 11, 30))
        assert task.url.startswith("/training/")

    def test_urgency_follows_the_due_date_and_failed_tries(self, repo: Repository):
        ex = make_quiz(repo, gap_skill(repo))
        repo.assign_exercise(ex, ["emp-101"], "Sup", "2026-11-30")
        pick = lambda day: next(t for t in self._build(repo, team=[], own="emp-101", today=day) if t.kind == "exercise")  # noqa: E731
        assert pick(dt.date(2026, 11, 25)).urgency == "soon"
        assert pick(dt.date(2026, 12, 2)).urgency == "overdue"
        repo.submit_assignment(repo.list_assignments("emp-101")[0]["id"], answers(repo, ex, "bb"))
        retry = pick(self.TODAY)
        assert (retry.action, retry.urgency) == ("Try again", "soon")
        assert "Last try: 50%" in retry.detail

    def test_open_exercise_replaces_the_plan_training_task(self, repo: Repository):
        assert any(t.kind == "training" for t in self._build(repo))
        repo.assign_exercise(make_quiz(repo, gap_skill(repo)), ["emp-101"], "Sup", None)
        assert not any(t.kind == "training" for t in self._build(repo))

    def test_supervisor_is_asked_to_reassess_after_completion(self, repo: Repository):
        skill = gap_skill(repo)
        ex = make_quiz(repo, skill)
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        assert not any(t.kind == "reassess" for t in self._build(repo))
        repo.submit_assignment(repo.list_assignments("emp-101")[0]["id"], answers(repo, ex, "ab"))

        task = next(t for t in self._build(repo, today=dt.date.today()) if t.kind == "reassess")
        assert task.url == f"/assess/emp-101?focus={skill}"
        assert "Re-assess Mohd Ridzuan Bin Hashim on" in task.title
        assert not any(t.kind == "exercise" for t in self._build(repo, team=[], own="emp-101", today=dt.date.today()))

    def test_reassess_task_clears_once_the_skill_is_reassessed(self, repo: Repository):
        skill = gap_skill(repo)
        ex = make_quiz(repo, skill)
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        repo.submit_assignment(repo.list_assignments("emp-101")[0]["id"], answers(repo, ex, "ab"))
        repo.record_assessment(
            employee_id="emp-101", assessor_name="Sup", cycle_name="x",
            assessment_date=dt.date.today().isoformat(), ratings={skill: 5},
        )
        assert not any(t.kind == "reassess" for t in self._build(repo, today=dt.date.today()))


class TestScreens:
    def test_full_loop_through_the_screens(self, anon_client: TestClient, repo: Repository):
        skill = gap_skill(repo)
        sup = sign_in(anon_client, SUPERVISOR)
        assert sup.get(f"/exercises/new?employee=emp-101&competency={skill}").status_code == 200

        res = sup.post(
            "/exercises/save",
            data={
                "title": "Basics quiz", "kind": "quiz", "competency_id": skill, "pass_mark": "100",
                "q1_text": "First?", "q1_a": "right", "q1_b": "wrong", "q1_correct": "a",
                "q2_text": "Second?", "q2_a": "wrong", "q2_b": "right", "q2_correct": "b",
                "employee_ids": "emp-101", "due_date": "2026-12-01",
            },
            follow_redirects=True,
        )
        assert res.status_code == 200
        assert "Exercise created and given to 1 person" in res.text
        assert "Mohd Ridzuan Bin Hashim" in res.text

        assignment = repo.list_assignments("emp-101")[0]
        ex = assignment["exercise_id"]

        tech = sign_in(anon_client, TECH)
        assert "Training: Basics quiz" in tech.get("/tasks").text
        page = tech.get(f"/training/{assignment['id']}")
        assert page.status_code == 200 and "Submit answers" in page.text

        wrong = tech.post(f"/training/{assignment['id']}/submit", data={f"answer_{k}": v for k, v in answers(repo, ex, "aa").items()})
        assert "Not passed yet. Score: 50%" in wrong.text
        right = tech.post(f"/training/{assignment['id']}/submit", data={f"answer_{k}": v for k, v in answers(repo, ex, "ab").items()})
        assert "Well done" in right.text and "Score: 100%" in right.text

        profile = tech.get("/employee/emp-101").text
        assert "Training exercises (1 of 1 done)" in profile
        assert "1 of 1 exercise done" in profile

        sup = sign_in(anon_client, SUPERVISOR)
        assert "Re-assess Mohd Ridzuan Bin Hashim on" in sup.get("/tasks").text
        assert sup.get(f"/assess/emp-101?focus={skill}").status_code == 200

    def test_only_the_owner_can_submit(self, anon_client: TestClient, repo: Repository):
        ex = repo.save_exercise({"title": "Read LOTO", "kind": "read", "competency_id": "comp-107", "instructions": "Read it"})
        repo.assign_exercise(ex, ["emp-101"], "Sup", None)
        assignment = repo.list_assignments("emp-101")[0]

        other = sign_in(anon_client, OTHER_TECH)
        assert other.get(f"/training/{assignment['id']}").status_code == 403
        assert other.post(f"/training/{assignment['id']}/submit", data={"confirmed": "1"}).status_code == 403

        sup = sign_in(anon_client, SUPERVISOR)
        preview = sup.get(f"/training/{assignment['id']}")
        assert preview.status_code == 200 and "This is a preview" in preview.text
        assert sup.post(f"/training/{assignment['id']}/submit", data={"confirmed": "1"}).status_code == 403
        assert repo.get_assignment(assignment["id"])["status"] == "assigned"

    def test_technicians_cannot_create_or_assign(self, anon_client: TestClient, repo: Repository):
        tech = sign_in(anon_client, TECH)
        assert tech.get("/exercises").status_code == 403
        assert tech.get("/exercises/new").status_code == 403
        res = tech.post("/exercises/save", data={"title": "X", "kind": "read", "competency_id": "comp-4", "instructions": "x"})
        assert res.status_code == 403
        assert repo.list_exercises(active_only=False) == []

    def test_supervisor_can_only_assign_within_their_own_team(self, anon_client: TestClient, repo: Repository):
        outsider = repo.save_person(
            {"full_name": "Not My Staff", "department": "Crusher Maintenance", "position_id": "pos-2", "supervisor": "Someone Else"}
        )
        ex = repo.save_exercise({"title": "Read LOTO", "kind": "read", "competency_id": "comp-107", "instructions": "Read it"})
        sup = sign_in(anon_client, SUPERVISOR)
        sup.post("/exercises/assign", data={"exercise_id": ex, "employee_ids": [outsider, "emp-102"]})
        assert repo.list_assignments(outsider) == []
        assert len(repo.list_assignments("emp-102")) == 1

    def test_create_error_comes_back_as_a_message(self, anon_client: TestClient):
        sup = sign_in(anon_client, SUPERVISOR)
        res = sup.post("/exercises/save", data={"title": "Quiz", "kind": "quiz", "competency_id": "comp-4"}, follow_redirects=True)
        assert res.status_code == 200
        assert "at least one question" in res.text
