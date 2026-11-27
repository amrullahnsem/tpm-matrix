"""Sample team for trying out My Tasks.

Creates six sample people who report to one supervisor, each in a different
state so every kind of task shows up. All sample people have an e-mail ending
in @sample.local, which is how they are found again for removal.

    python seed/sample_team.py            # add the sample team
    python seed/sample_team.py --remove   # take it out again
"""

from __future__ import annotations

import argparse
import datetime as dt
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from app.repository import Repository  # noqa: E402

SUPERVISOR = "Amrullah Asyraf Bin Khairu Azman (amrullah.asyraf)"
ASSESSOR = "Amrullah Asyraf Bin Khairu Azman"
DEPARTMENT = "MECHANICAL EXECUTION"
POSITION_TITLE = "Mechanical Fitter (Sample)"
SAMPLE_DOMAIN = "@sample.local"
SAMPLE_MARK = "(Sample)"

# The supervisor is also added as a person, so the same login can try the
# technician side: doing an exercise from My Tasks.
SELF_NAME = "Amrullah Asyraf Bin Khairu Azman"
SELF_USERNAME = "amrullah.asyraf"
SELF_SUPERVISOR = "Plant Manager (Sample)"

# name, years, what state they are in
PEOPLE = [
    ("Hafizuddin Bin Rahman", 2, "never"),        # never assessed            -> Assess
    ("Lim Wei Jie", 6, "overdue"),                # last assessed in Q1       -> Assess (overdue)
    ("Muthu a/l Krishnan", 4, "last_quarter"),    # last assessed last quarter -> Assess
    ("Nor Aina Binti Yusof", 3, "gaps"),          # assessed, has gaps        -> Plan training
    ("Faridah Binti Salleh", 5, "partial"),       # assessed, half checked, training booked -> Finish checking
    ("Chan Kok Leong", 9, "all_good"),            # assessed, meets everything -> no task
]


def quarter_start(day: dt.date, offset: int = 0) -> dt.date:
    index = day.year * 4 + (day.month - 1) // 3 + offset
    return dt.date(index // 4, (index % 4) * 3 + 1, 1)


def cycle(day: dt.date) -> str:
    return f"{day.year} Q{(day.month - 1) // 3 + 1} Periodic Review"


def remove(repo: Repository) -> int:
    repo.ensure_exercise_tables()
    repo.ensure_skill_tables()
    with repo.connect() as conn:
        ids = [r[0] for r in conn.execute("SELECT id FROM employees WHERE email LIKE ?", ("%" + SAMPLE_DOMAIN,))]
        for (exercise_id,) in conn.execute("SELECT id FROM exercises WHERE title LIKE ?", ("%" + SAMPLE_MARK,)).fetchall():
            conn.execute("DELETE FROM exercise_questions WHERE exercise_id = ?", (exercise_id,))
            conn.execute("DELETE FROM exercise_assignments WHERE exercise_id = ?", (exercise_id,))
            conn.execute("DELETE FROM exercises WHERE id = ?", (exercise_id,))
        for emp_id in ids:
            conn.execute("DELETE FROM exercise_assignments WHERE employee_id = ?", (emp_id,))
            conn.execute("DELETE FROM skill_assignments WHERE employee_id = ?", (emp_id,))
            for (assessment_id,) in conn.execute("SELECT id FROM assessments WHERE employee_id = ?", (emp_id,)).fetchall():
                conn.execute("DELETE FROM assessment_scores WHERE assessment_id = ?", (assessment_id,))
            conn.execute("DELETE FROM assessments WHERE employee_id = ?", (emp_id,))
            conn.execute("DELETE FROM employee_current_scores WHERE employee_id = ?", (emp_id,))
            conn.execute("DELETE FROM training_records WHERE employee_id = ?", (emp_id,))
            conn.execute("DELETE FROM employees WHERE id = ?", (emp_id,))
        for (pos_id,) in conn.execute("SELECT id FROM positions WHERE title = ?", (POSITION_TITLE,)).fetchall():
            conn.execute("DELETE FROM position_requirements WHERE position_id = ?", (pos_id,))
            conn.execute("DELETE FROM positions WHERE id = ?", (pos_id,))
        conn.commit()
    return len(ids)


def add(repo: Repository, today: dt.date) -> list[str]:
    repo.ensure_setup_tables()
    repo.ensure_training_tables()
    if DEPARTMENT not in repo.list_plant_departments():
        repo.save_department(None, DEPARTMENT)
    position = next((p for p in repo.list_position_records() if p["title"] == POSITION_TITLE), None)
    position_id = position["id"] if position else repo.save_position(None, POSITION_TITLE, DEPARTMENT, copy_from="pos-2")
    required = repo.get_position_requirements(position_id)
    skills = sorted(required)

    this_quarter = quarter_start(today)
    dates = {
        "overdue": quarter_start(today, -2) + dt.timedelta(days=40),      # two quarters back
        "last_quarter": quarter_start(today, -1) + dt.timedelta(days=50),
        "current": max(this_quarter, today - dt.timedelta(days=7)),
    }

    summary = []
    gaps_person = ""
    for index, (name, years, state) in enumerate(PEOPLE, start=1):
        person_id = repo.save_person({
            "full_name": name,
            "email": f"sample.{index}{SAMPLE_DOMAIN}",
            "department": DEPARTMENT,
            "position_id": position_id,
            "supervisor": SUPERVISOR,
            "years_of_experience": years,
        })

        ratings: dict[str, int] = {}
        when = dates["current"]
        if state == "overdue":
            when = dates["overdue"]
            ratings = {s: max(required[s] - (1 if i % 4 == 0 else 0), 0) for i, s in enumerate(skills)}
        elif state == "last_quarter":
            when = dates["last_quarter"]
            ratings = {s: required[s] for s in skills}
        elif state == "gaps":
            ratings = {s: max(required[s] - (2 if i % 5 == 0 else 1 if i % 3 == 0 else 0), 0) for i, s in enumerate(skills)}
        elif state == "partial":
            ratings = {s: required[s] for s in skills[: len(skills) // 2]}
            ratings[skills[0]] = max(required[skills[0]] - 1, 0)
        elif state == "all_good":
            ratings = {s: min(required[s] + (1 if i % 6 == 0 else 0), 5) for i, s in enumerate(skills)}

        if ratings:
            repo.record_assessment(
                employee_id=person_id, assessor_name=ASSESSOR, cycle_name=cycle(when),
                assessment_date=when.isoformat(), ratings=ratings, remarks="Sample data",
            )
        if state == "partial":
            repo.assign_training({
                "employee_id": person_id, "course_id": None, "title": "5S & Workplace Organisation refresher (Sample)",
                "provider": "Internal", "completion_date": (today + dt.timedelta(days=21)).isoformat(),
                "status": "Scheduled", "reassessment_cycle": None, "notes": "Sample data",
            })
        summary.append(f"{name}: {state}")
        if state == "gaps":
            gaps_person = person_id

    # --- the supervisor as a person, with two exercises waiting -----------------
    self_id = repo.save_person({
        "full_name": SELF_NAME, "email": f"{SELF_USERNAME}{SAMPLE_DOMAIN}", "department": DEPARTMENT,
        "position_id": position_id, "supervisor": SELF_SUPERVISOR, "years_of_experience": 8,
    })
    weak = skills[:2]
    repo.record_assessment(
        employee_id=self_id, assessor_name=SELF_SUPERVISOR, cycle_name=cycle(dates["current"]),
        assessment_date=dates["current"].isoformat(), remarks="Sample data",
        ratings={s: max(required[s] - 1, 0) if s in weak else required[s] for s in skills},
    )
    names = {c.id: c.name for c in repo.list_competencies()}
    due = (today + dt.timedelta(days=10)).isoformat()

    quiz_id = repo.save_exercise(
        {"title": f"{names[weak[0]]} basics quiz {SAMPLE_MARK}", "kind": "quiz", "competency_id": weak[0],
         "pass_mark": 67, "created_by": SELF_SUPERVISOR,
         "instructions": "Three quick questions. You can try again if you do not pass."},
        [
            {"question": "Before starting work on a machine, what comes first?",
             "a": "Start the job straight away", "b": "Check the work area and isolate the machine",
             "c": "Wait for the next shift", "correct": "b"},
            {"question": "You notice something abnormal during a routine check. What do you do?",
             "a": "Tag it and report it", "b": "Ignore it if the machine still runs", "correct": "a"},
            {"question": "Where do you find the standard way to do a task?",
             "a": "Ask whoever is nearby", "b": "Guess from experience",
             "c": "In the One Point Lesson (OPL) or SOP for that task", "correct": "c"},
        ],
    )
    read_id = repo.save_exercise(
        {"title": f"{names[weak[1]]}: read the standard {SAMPLE_MARK}", "kind": "read", "competency_id": weak[1],
         "created_by": SELF_SUPERVISOR,
         "instructions": "Open the OPL Library and read the lesson for this skill. "
                         "Note the safety precautions and the checking interval, then confirm below."},
    )
    repo.assign_exercise(quiz_id, [self_id], SELF_SUPERVISOR, due)
    repo.assign_exercise(read_id, [self_id], SELF_SUPERVISOR, due)
    summary.append(f"{SELF_NAME}: yourself, with 2 exercises to do")

    # --- one team member has already finished an exercise -> Re-assess task -------
    gap_skill = next(g.competency_id for g in repo.get_profile(gaps_person).gaps if g.status.value == "Gap")
    done_id = repo.save_exercise(
        {"title": f"{names[gap_skill]}: read the standard {SAMPLE_MARK}", "kind": "read", "competency_id": gap_skill,
         "created_by": ASSESSOR, "instructions": "Read the OPL for this skill, then confirm."},
    ) if gap_skill != weak[1] else read_id
    repo.assign_exercise(done_id, [gaps_person], ASSESSOR, due)
    finished = next(a for a in repo.list_assignments(gaps_person) if a["exercise_id"] == done_id)
    repo.submit_assignment(finished["id"], confirmed=True)
    summary.append("Nor Aina Binti Yusof: finished one exercise (waiting for your re-assessment)")
    return summary


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--remove", action="store_true", help="remove the sample team")
    args = parser.parse_args()
    repo = Repository()
    removed = remove(repo)   # always start clean so the script can be re-run
    if args.remove:
        print(f"Removed {removed} sample people.")
        return
    for line in add(repo, dt.date.today()):
        print("added", line)


if __name__ == "__main__":
    main()
