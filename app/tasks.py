"""My Tasks: what is waiting for the signed-in person, most urgent first.

Review rule: everyone is assessed once per quarter (the review cycle).
  - due      : not yet assessed in the current quarter
  - overdue  : the previous quarter was missed as well
  - due soon : the quarter ends within DUE_SOON_DAYS
"""

from __future__ import annotations

import datetime as dt
from dataclasses import dataclass
from typing import Any, Callable, Iterable

DUE_SOON_DAYS = 31
_URGENCY_ORDER = {"overdue": 0, "soon": 1, "later": 2, "info": 3}
_OPEN_TRAINING = {"scheduled", "planned", "in progress", "ongoing", "booked"}


@dataclass(slots=True)
class Task:
    kind: str            # assess | finish | training | reassess | exercise | skill | own | setup
    title: str
    detail: str
    url: str
    action: str          # button label
    urgency: str         # overdue | soon | later | info
    icon: str
    due: dt.date | None = None
    employee_id: str | None = None

    @property
    def due_label(self) -> str:
        if self.urgency == "overdue":
            return "Overdue"
        if self.due is None:
            return ""
        return f"Due {self.due.strftime('%d %b %Y')}"


def quarter_bounds(day: dt.date, offset: int = 0) -> tuple[dt.date, dt.date]:
    """First and last day of the quarter containing ``day`` (shifted by ``offset`` quarters)."""
    index = day.year * 4 + (day.month - 1) // 3 + offset
    year, quarter = divmod(index, 4)
    start = dt.date(year, quarter * 3 + 1, 1)
    next_index = index + 1
    next_start = dt.date(next_index // 4, (next_index % 4) * 3 + 1, 1)
    return start, next_start - dt.timedelta(days=1)


def cycle_name(day: dt.date) -> str:
    start, _ = quarter_bounds(day)
    return f"{start.year} Q{(start.month - 1) // 3 + 1}"


def last_assessed(profile: Any) -> dt.date | None:
    """Date of the person's most recent recorded assessment, if any."""
    latest: dt.date | None = None
    for assessment in profile.assessments:
        try:
            when = dt.date.fromisoformat(str(assessment.assessment_date)[:10])
        except ValueError:
            continue
        if latest is None or when > latest:
            latest = when
    return latest


def assessed_this_cycle(profile: Any, today: dt.date) -> bool:
    latest = last_assessed(profile)
    return bool(latest and latest >= quarter_bounds(today)[0])


def _cycle_urgency(latest: dt.date | None, today: dt.date) -> str:
    previous_start, _ = quarter_bounds(today, -1)
    _, cycle_end = quarter_bounds(today)
    if latest is not None and latest < previous_start:
        return "overdue"
    return "soon" if (cycle_end - today).days <= DUE_SOON_DAYS else "later"


def _plural(count: int, word: str) -> str:
    return f"{count} {word}{'' if count == 1 else 's'}"


def _as_date(text: Any) -> dt.date | None:
    try:
        return dt.date.fromisoformat(str(text)[:10])
    except (TypeError, ValueError):
        return None


def exercise_tasks(assignments: Iterable[dict], today: dt.date) -> list[Task]:
    """Training exercises the person still has to do themselves."""
    tasks: list[Task] = []
    for a in assignments:
        if a["status"] == "passed":
            continue
        due = _as_date(a.get("due_date"))
        failed = a["status"] == "failed"
        if due and due < today:
            urgency = "overdue"
        elif failed or (due and (due - today).days <= 7):
            urgency = "soon"
        else:
            urgency = "later"
        what = "Quiz" if a["kind"] == "quiz" else "Read and confirm"
        detail = f"{what} for {a['competency_name']}."
        if failed:
            detail += f" Last try: {a['score']}%. You need {a['pass_mark']}% to pass."
        tasks.append(Task(
            kind="exercise", title=f"Training: {a['title']}", detail=detail,
            url=f"/training/{a['id']}", action="Try again" if failed else "Start",
            urgency=urgency, icon="graduation", due=due, employee_id=a["employee_id"],
        ))
    return tasks


def reassess_tasks(profile: Any, assignments: list[dict]) -> list[Task]:
    """Skills where the person finished their exercises and the supervisor should confirm the new level."""
    person = profile.employee
    latest = last_assessed(profile)
    gap_ids = {g.competency_id for g in profile.gaps if g.status.value == "Gap"}
    by_skill: dict[str, list[dict]] = {}
    for a in assignments:
        by_skill.setdefault(a["competency_id"], []).append(a)
    tasks: list[Task] = []
    for competency_id, items in by_skill.items():
        if competency_id not in gap_ids or any(a["status"] != "passed" for a in items):
            continue
        finished = max((_as_date(a.get("completed_at")) or dt.date.min) for a in items)
        if latest is not None and latest >= finished:
            continue  # already re-assessed since the training
        count = len(items)
        tasks.append(Task(
            kind="reassess", title=f"Re-assess {person.full_name} on {items[0]['competency_name']}",
            detail=f"{_plural(count, 'exercise')} completed. Confirm the new skill level.",
            url=f"/assess/{person.id}?focus={competency_id}", action="Re-assess",
            urgency="soon", icon="target", employee_id=person.id,
        ))
    return tasks


def skill_progress(skills: Iterable[dict], assignments: Iterable[dict], profile: Any, today: dt.date) -> list[dict]:
    """Where a person stands on each skill they were told to complete.

    state:
      passed   every exercise for the skill is passed, or the supervisor has rated
               the skill at the level the job needs
      todo     an exercise for this skill is still open (the person's move)
      assess   there is no exercise for this skill; the supervisor assesses it directly

    Passing by exercise does not change the person's rating on their profile.
    """
    by_skill: dict[str, list[dict]] = {}
    for a in assignments:
        by_skill.setdefault(a["competency_id"], []).append(a)
    gaps = {g.competency_id: g for g in profile.gaps}
    items: list[dict] = []
    for skill in skills:
        exercises = by_skill.get(skill["competency_id"], [])
        open_ones = [a for a in exercises if a["status"] != "passed"]
        gap = gaps.get(skill["competency_id"])
        rated_ok = bool(gap and gap.status.value == "Achieved")
        if rated_ok:
            state = "passed"
        elif open_ones:
            state = "todo"
        elif exercises:
            state = "passed"
        else:
            state = "assess"
        due = _as_date(skill.get("due_date"))
        items.append({
            **skill,
            "state": state,
            "due": due,
            "overdue": bool(due and due < today and state != "passed"),
            "exercises": exercises,
            "exercises_done": len(exercises) - len(open_ones),
            "next_exercise": open_ones[0] if open_ones else None,
            "by_exercise": bool(exercises) and not open_ones and not rated_ok,
            "rating": gap.rating_score if gap else None,
            "required": gap.required_score if gap else None,
        })
    return items


def skill_tasks(profile: Any, items: Iterable[dict], today: dt.date, skip_skills: set[str] = frozenset()) -> list[Task]:
    """Assigned skills a supervisor has to assess because there is no exercise for them."""
    person = profile.employee
    waiting = [i for i in items if i["state"] == "assess" and i["competency_id"] not in skip_skills]
    if not waiting:
        return []
    dues = [i["due"] for i in waiting if i["due"]]
    due = min(dues) if dues else None
    if due and due < today:
        urgency = "overdue"
    elif due and (due - today).days <= 7:
        urgency = "soon"
    else:
        urgency = "later"
    if len(waiting) == 1:
        title = f"Assess {person.full_name} on {waiting[0]['competency_name']}"
        detail = "You assigned this skill. Rate it to confirm the level."
    else:
        title = f"Assess {person.full_name} on {len(waiting)} assigned skills"
        detail = "Starting with " + waiting[0]["competency_name"] + ". Rate each one to confirm the level."
    return [Task(
        kind="skill", title=title, detail=detail, url=f"/assess/{person.id}?focus={waiting[0]['competency_id']}",
        action="Assess", urgency=urgency, icon="target", due=due, employee_id=person.id,
    )]


def team_tasks(
    profiles: Iterable[Any], today: dt.date, get_assignments: Callable[[str], list[dict]] = lambda _id: []
) -> tuple[list[Task], dict[str, int]]:
    """Tasks a supervisor has for the people in their team, plus cycle progress."""
    tasks: list[Task] = []
    _, cycle_end = quarter_bounds(today)
    total = done = 0
    for profile in profiles:
        person = profile.employee
        total += 1
        latest = last_assessed(profile)
        gaps = [g for g in profile.gaps if g.status.value == "Gap"]
        unchecked = profile.overall.unassessed_count

        if not assessed_this_cycle(profile, today):
            if latest is None:
                reason = "No assessment on record yet."
            else:
                reason = f"Last assessed {latest.strftime('%d %b %Y')}."
            tasks.append(Task(
                kind="assess", title=f"Assess {person.full_name}",
                detail=f"{reason} {person.position_title}.",
                url=f"/assess/{person.id}", action="Assess now",
                urgency=_cycle_urgency(latest, today), icon="clipboard", due=cycle_end, employee_id=person.id,
            ))
            continue

        done += 1
        if unchecked:
            tasks.append(Task(
                kind="finish", title=f"Finish checking {person.full_name}",
                detail=f"{_plural(unchecked, 'skill')} not checked yet.",
                url=f"/assess/{person.id}", action="Continue",
                urgency=_cycle_urgency(latest, today), icon="search", due=cycle_end, employee_id=person.id,
            ))
        assignments = get_assignments(person.id)
        tasks += reassess_tasks(profile, assignments)
        if gaps:
            booked = any((t.status or "").strip().lower() in _OPEN_TRAINING for t in profile.training)
            booked = booked or any(a["status"] != "passed" for a in assignments)
            waiting = any(t.kind == "reassess" and t.employee_id == person.id for t in tasks)
            if not booked and not waiting:
                critical = any(g.priority.value == "Critical" for g in gaps)
                tasks.append(Task(
                    kind="training", title=f"Plan training for {person.full_name}",
                    detail=f"{_plural(len(gaps), 'skill gap')} and no training booked. "
                           f"Start with {gaps[0].competency_name}.",
                    url=f"/exercises/new?employee={person.id}&competency={gaps[0].competency_id}", action="Create exercise",
                    urgency="soon" if critical else "later", icon="graduation", employee_id=person.id,
                ))
    return tasks, {"total": total, "done": done}


def own_tasks(profile: Any, today: dt.date) -> list[Task]:
    """What a person should know about their own profile."""
    tasks: list[Task] = []
    person = profile.employee
    gaps = [g for g in profile.gaps if g.status.value == "Gap"]
    for record in profile.training:
        if (record.status or "").strip().lower() in _OPEN_TRAINING:
            when = f" on {record.completion_date}" if record.completion_date else ""
            tasks.append(Task(
                kind="own", title=f"Training booked: {record.title}",
                detail=f"{record.status}{when}.", url=f"/employee/{person.id}", action="View",
                urgency="soon", icon="graduation", employee_id=person.id,
            ))
    if gaps:
        tasks.append(Task(
            kind="own", title=f"You have {_plural(len(gaps), 'skill')} that need{'s' if len(gaps) == 1 else ''} training",
            detail=f"Most important: {gaps[0].competency_name}. Talk to your supervisor about training.",
            url=f"/employee/{person.id}", action="See my profile",
            urgency="later", icon="target", employee_id=person.id,
        ))
    if not assessed_this_cycle(profile, today):
        tasks.append(Task(
            kind="own", title="Your assessment for this review cycle is still to come",
            detail="Your supervisor will rate your skills. Nothing for you to do yet.",
            url=f"/employee/{person.id}", action="See my profile",
            urgency="info", icon="clipboard", employee_id=person.id,
        ))
    return tasks


def setup_tasks(warnings: Iterable[dict]) -> list[Task]:
    """Plant Setup items an administrator still needs to fix."""
    return [
        Task(
            kind="setup", title="Plant Setup needs attention", detail=str(w["text"]),
            url=f"/admin?tab={w['tab']}", action="Fix in Plant Setup", urgency="soon", icon="settings",
        )
        for w in warnings
    ]


def sort_tasks(tasks: list[Task]) -> list[Task]:
    return sorted(tasks, key=lambda t: (_URGENCY_ORDER.get(t.urgency, 9), t.due or dt.date.max, t.title))


def build(
    *,
    get_profile: Callable[[str], Any],
    team_ids: list[str],
    own_id: str | None,
    setup_warnings: Iterable[dict],
    today: dt.date,
    get_assignments: Callable[[str], list[dict]] = lambda _id: [],
    get_skills: Callable[[str], list[dict]] = lambda _id: [],
) -> dict[str, Any]:
    """Everything the My Tasks page needs for one person."""
    tasks, progress = team_tasks((get_profile(i) for i in team_ids), today, get_assignments)
    for person_id in team_ids:
        skills = get_skills(person_id)
        if not skills:
            continue
        # a full assessment that is already on the list covers the assigned skills too
        if any(t.kind == "assess" and t.employee_id == person_id for t in tasks):
            continue
        profile = get_profile(person_id)
        items = skill_progress(skills, get_assignments(person_id), profile, today)
        tasks += skill_tasks(profile, items, today)
    if own_id:
        tasks += exercise_tasks(get_assignments(own_id), today)
        if own_id not in team_ids:
            try:
                tasks += own_tasks(get_profile(own_id), today)
            except LookupError:
                pass
    tasks += setup_tasks(setup_warnings)
    tasks = sort_tasks(tasks)
    _, cycle_end = quarter_bounds(today)
    return {
        "tasks": tasks,
        "progress": progress,
        "cycle": cycle_name(today),
        "cycle_end": cycle_end,
        "counts": {
            "overdue": sum(1 for t in tasks if t.urgency == "overdue"),
            "soon": sum(1 for t in tasks if t.urgency == "soon"),
            "action": sum(1 for t in tasks if t.urgency != "info"),
        },
    }
