"""Plant Setup: departments, job positions and people can be managed on screen."""

from __future__ import annotations

import pytest
from starlette.testclient import TestClient

from app.auth import SESSION_COOKIE_NAME, create_session_token
from app.repository import Repository

SUPERVISOR = {
    "username": "aziz.abdullah",
    "display_name": "Abdul Aziz Bin Abdullah",
    "role": "supervisor",
    "source": "ldap",
}


class TestDepartments:
    def test_existing_data_is_carried_over(self, repo: Repository):
        names = {d["name"] for d in repo.list_department_records()}
        assert {"Crusher Maintenance", "Operations & TPM"} <= names
        crusher = next(d for d in repo.list_department_records() if d["name"] == "Crusher Maintenance")
        assert crusher["code"] == "CRU"
        assert crusher["people_count"] == 4

    def test_add_department(self, repo: Repository):
        dept_id = repo.save_department(None, "  Kiln   Maintenance ", "kln", "Ir. Lim")
        record = next(d for d in repo.list_department_records() if d["id"] == dept_id)
        assert record["name"] == "Kiln Maintenance"
        assert record["code"] == "KLN"
        assert "Kiln Maintenance" in repo.list_plant_departments()

    def test_duplicate_and_blank_names_are_rejected(self, repo: Repository):
        with pytest.raises(ValueError, match="already exists"):
            repo.save_department(None, "crusher maintenance")
        with pytest.raises(ValueError, match="enter a department name"):
            repo.save_department(None, "   ")

    def test_rename_follows_through_to_people_and_positions(self, repo: Repository):
        dept = next(d for d in repo.list_department_records() if d["name"] == "Crusher Maintenance")
        repo.save_department(dept["id"], "Crushing Plant", "CRU", "")
        assert repo.get_employee("emp-101").department == "Crushing Plant"
        assert repo.get_position("pos-1")["department"] == "Crushing Plant"
        assert "Crusher Maintenance" not in repo.list_plant_departments()

    def test_cannot_deactivate_a_department_with_people(self, repo: Repository):
        dept = next(d for d in repo.list_department_records() if d["name"] == "Crusher Maintenance")
        with pytest.raises(ValueError, match="still has 4 active people"):
            repo.set_department_active(dept["id"], False)

    def test_deactivate_and_reactivate_an_empty_department(self, repo: Repository):
        dept_id = repo.save_department(None, "Limestone Yard")
        repo.set_department_active(dept_id, False)
        assert "Limestone Yard" not in repo.list_plant_departments()
        repo.set_department_active(dept_id, True)
        assert "Limestone Yard" in repo.list_plant_departments()


class TestPositions:
    def test_add_position_copying_required_levels(self, repo: Repository):
        pos_id = repo.save_position(None, "Crusher Fitter", "Crusher Maintenance", copy_from="pos-2")
        assert repo.get_position_requirements(pos_id) == repo.get_position_requirements("pos-2")

    def test_blank_position_is_flagged_until_levels_are_set(self, repo: Repository):
        pos_id = repo.save_position(None, "Quarry Operator", "Crusher Maintenance")
        record = next(p for p in repo.list_position_records() if p["id"] == pos_id)
        assert record["requirement_count"] == 0
        repo.set_position_requirements(pos_id, {"comp-1": 4, "comp-2": 0, "comp-3": None})
        assert repo.get_position_requirements(pos_id) == {"comp-1": 4, "comp-2": 0}

    def test_required_levels_must_be_valid(self, repo: Repository):
        with pytest.raises(ValueError, match="between 0 and 5"):
            repo.set_position_requirements("pos-2", {"comp-1": 6})
        with pytest.raises(ValueError, match="Unknown skill"):
            repo.set_position_requirements("pos-2", {"comp-nope": 3})

    def test_changing_a_required_level_changes_the_gap(self, repo: Repository):
        before = next(g for g in repo.get_profile("emp-102").gaps if g.competency_id == "comp-1")
        repo.set_position_requirements("pos-2", {"comp-1": 5})
        after = next(g for g in repo.get_profile("emp-102").gaps if g.competency_id == "comp-1")
        assert after.required_score == 5
        assert after.required_score != before.required_score or before.required_score == 5

    def test_position_needs_a_known_department_and_unique_title(self, repo: Repository):
        with pytest.raises(ValueError, match="choose a department"):
            repo.save_position(None, "Ghost", "No Such Department")
        with pytest.raises(ValueError, match="already exists"):
            repo.save_position(None, "mechanical maintenance technician", "Crusher Maintenance")

    def test_position_in_use_cannot_be_removed(self, repo: Repository):
        with pytest.raises(ValueError, match="assigned to"):
            repo.delete_position("pos-2")
        spare = repo.save_position(None, "Spare Role", "Crusher Maintenance", copy_from="pos-2")
        repo.delete_position(spare)
        assert repo.get_position(spare) is None
        assert repo.get_position_requirements(spare) == {}


class TestPeople:
    def _new(self, **overrides):
        data = {
            "full_name": "Lee Chong Wei",
            "department": "Crusher Maintenance",
            "position_id": "pos-2",
            "supervisor": "Abdul Aziz Bin Abdullah (aziz)",
            "years_of_experience": "4",
        }
        data.update(overrides)
        return data

    def test_add_person_without_an_ad_account(self, repo: Repository):
        person_id = repo.save_person(self._new())
        person = repo.get_employee(person_id)
        assert person.full_name == "Lee Chong Wei"
        assert person.employee_number == "EMP/CRU/0106"  # next in the Crusher series
        assert person.is_active == 1
        # they can be assessed straight away
        profile = repo.get_profile(person_id)
        assert profile.overall.assessed_count == 0
        assert len(profile.scores) == 23

    def test_numbers_follow_the_department_code(self, repo: Repository):
        repo.save_department(None, "Kiln Maintenance", "KLN")
        pos = repo.save_position(None, "Kiln Burner", "Kiln Maintenance", copy_from="pos-2")
        first = repo.save_person(self._new(department="Kiln Maintenance", position_id=pos))
        second = repo.save_person(self._new(full_name="Second Person", department="Kiln Maintenance", position_id=pos))
        assert repo.get_employee(first).employee_number == "EMP/KLN/0001"
        assert repo.get_employee(second).employee_number == "EMP/KLN/0002"

    def test_edit_person_keeps_their_history(self, repo: Repository):
        before = len(repo.get_profile("emp-101").assessments)
        repo.save_person(
            {"id": "emp-101", "full_name": "Mohd Ridzuan Bin Hashim", "employee_number": "EMP/CRU/0101",
             "department": "Operations & TPM", "position_id": "pos-3", "supervisor": "Tan Wei Lun", "years_of_experience": 6}
        )
        person = repo.get_employee("emp-101")
        assert (person.department, person.position_id, person.supervisor) == ("Operations & TPM", "pos-3", "Tan Wei Lun")
        assert len(repo.get_profile("emp-101").assessments) == before

    @pytest.mark.parametrize(
        "overrides, message",
        [
            ({"full_name": " "}, "full name"),
            ({"department": "Nowhere"}, "choose a department"),
            ({"position_id": "pos-nope"}, "choose a job position"),
            ({"employee_number": "EMP/CRU/0101"}, "already used by"),
            ({"years_of_experience": "abc"}, "whole number"),
            ({"join_date": "31/12/2025"}, "not a valid date"),
        ],
    )
    def test_bad_input_is_rejected_with_a_clear_message(self, repo: Repository, overrides, message):
        with pytest.raises(ValueError, match=message):
            repo.save_person(self._new(**overrides))

    def test_supervisor_options_include_current_supervisors_and_staff(self, repo: Repository):
        options = repo.list_supervisor_options()
        assert "Abdul Aziz Bin Abdullah (aziz)" in options
        assert "Tan Wei Lun" in options


class TestSetupScreens:
    def test_plant_setup_shows_the_three_steps(self, client: TestClient):
        page = client.get("/admin").text
        for text in ("1. Departments", "2. Job Positions", "3. People", "Add department", "Add job position", "Add person"):
            assert text in page

    def test_add_department_position_and_person_through_the_forms(self, client: TestClient, repo: Repository):
        res = client.post("/admin/departments/save", data={"name": "Kiln Maintenance", "code": "KLN"}, follow_redirects=False)
        assert res.status_code == 303 and "msg=" in res.headers["location"]

        res = client.post(
            "/admin/positions/save",
            data={"title": "Kiln Burner", "department": "Kiln Maintenance", "copy_from": "pos-2"},
            follow_redirects=False,
        )
        assert res.status_code == 303 and "tab=positions" in res.headers["location"]
        position = next(p for p in repo.list_position_records() if p["title"] == "Kiln Burner")

        res = client.post(
            "/admin/people/save",
            data={
                "full_name": "Ali Bin Abu", "department": "Kiln Maintenance", "position_id": position["id"],
                "supervisor": "__other__", "supervisor_other": "Lim Ah Kow", "years_of_experience": "3",
            },
            follow_redirects=True,
        )
        assert res.status_code == 200
        assert "Person added to the matrix" in res.text
        person = next(e for e in repo.list_employees() if e.full_name == "Ali Bin Abu")
        assert person.supervisor == "Lim Ah Kow"
        assert person.employee_number == "EMP/KLN/0001"

        # the new department is now offered on the home page filter
        assert "Kiln Maintenance" in client.get("/?view=all").text

    def test_blank_position_goes_straight_to_required_levels(self, client: TestClient, repo: Repository):
        res = client.post(
            "/admin/positions/save", data={"title": "Quarry Operator", "department": "Crusher Maintenance"}, follow_redirects=False
        )
        assert res.status_code == 303
        location = res.headers["location"]
        assert location.startswith("/admin/positions/pos-quarry-operator")
        page = client.get(location)
        assert page.status_code == 200
        assert "Save required levels" in page.text

        res = client.post(
            "/admin/positions/pos-quarry-operator/requirements",
            data={"req_comp-1": "3", "req_comp-2": "", "req_comp-3": "5"},
            follow_redirects=False,
        )
        assert res.status_code == 303
        assert repo.get_position_requirements("pos-quarry-operator") == {"comp-1": 3, "comp-3": 5}

    def test_errors_come_back_as_a_message_not_a_crash(self, client: TestClient):
        res = client.post("/admin/departments/save", data={"name": "Crusher Maintenance"}, follow_redirects=True)
        assert res.status_code == 200
        assert "already exists" in res.text

    def test_deactivated_person_leaves_the_lists_but_keeps_history(self, client: TestClient, repo: Repository):
        res = client.post("/admin/people/active", data={"id": "emp-105", "active": "0"}, follow_redirects=False)
        assert res.status_code == 303
        assert all(e.id != "emp-105" for e in repo.list_employees())
        assert repo.get_profile("emp-105").employee.is_active == 0
        client.post("/admin/people/active", data={"id": "emp-105", "active": "1"})
        assert any(e.id == "emp-105" for e in repo.list_employees())

    def test_checklist_warns_about_people_without_a_supervisor(self, client: TestClient, repo: Repository):
        repo.save_person({"full_name": "No Boss", "department": "Crusher Maintenance", "position_id": "pos-2", "supervisor": ""})
        page = client.get("/admin").text
        assert "1 person has no supervisor" in page

    @pytest.mark.parametrize(
        "path, data",
        [
            ("/admin/departments/save", {"name": "Hack"}),
            ("/admin/positions/save", {"title": "Hack", "department": "Crusher Maintenance"}),
            ("/admin/people/save", {"full_name": "Hack", "department": "Crusher Maintenance", "position_id": "pos-2"}),
            ("/admin/positions/pos-2/requirements", {"req_comp-1": "0"}),
        ],
    )
    def test_only_admins_can_change_setup(self, anon_client: TestClient, repo: Repository, path, data):
        assert anon_client.post(path, data=data, follow_redirects=False).status_code == 302
        anon_client.cookies.set(SESSION_COOKIE_NAME, create_session_token(SUPERVISOR))
        assert anon_client.post(path, data=data, follow_redirects=False).status_code == 403
        assert "Hack" not in {d["name"] for d in repo.list_department_records()}
        assert all(e.full_name != "Hack" for e in repo.list_all_employees())


class TestCompanyDepartments:
    def test_company_list_is_loaded_with_unique_codes(self, repo: Repository):
        from app.repository import COMPANY_DEPARTMENT_CODES

        active = {d["name"]: d["code"] for d in repo.list_department_records() if d["is_active"]}
        for name, code in COMPANY_DEPARTMENT_CODES.items():
            assert active.get(name) == code
        assert len(COMPANY_DEPARTMENT_CODES) == 26
        assert len(set(COMPANY_DEPARTMENT_CODES.values())) == 26

    def test_person_in_a_company_department_gets_its_number_series(self, repo: Repository):
        assert repo.suggest_employee_number("MECHANICAL EXECUTION") == "EMP/MEX/0001"
        assert repo.suggest_employee_number("PRODUCTION PYRO") == "EMP/PPY/0001"
