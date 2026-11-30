"""FastAPI application: employee dashboard, assessment form, reports, JSON API.

Run with:
    python -m uvicorn app.server:app --reload --port 8000
"""

from __future__ import annotations

import datetime as dt
import os
import platform
import re
from dataclasses import asdict
from pathlib import Path

from fastapi import FastAPI, Form, HTTPException, Request, Cookie
from fastapi.responses import FileResponse, HTMLResponse, JSONResponse, RedirectResponse, Response
from fastapi.templating import Jinja2Templates

from . import reports as report_builder
from . import auth as auth_module
from . import tasks as task_rules
from .radar import render_radar_svg
from .repository import Repository, camelize
from .scoring import RATING_SCALE, calculate_overall

ROOT = Path(__file__).resolve().parent.parent
TEMPLATES_DIR = Path(__file__).resolve().parent / "templates"
OUTPUT_DIR = Path(os.getenv("TPM_REPORTS_DIR", ROOT / "data" / "reports"))
OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

app = FastAPI(
    title="Hume TPM Maintenance Competency Matrix",
    description="Assess, track and visualise Crusher division maintenance competency.",
    version="1.0.0",
)
templates = Jinja2Templates(directory=str(TEMPLATES_DIR))
from app import icons as _icons  # noqa: E402

templates.env.globals["icon"] = _icons.icon
templates.env.globals["tip"] = _icons.tip
templates.env.globals["PLAIN_STATUS"] = _icons.PLAIN_STATUS
templates.env.globals["PLAIN_PRIORITY"] = _icons.PLAIN_PRIORITY
templates.env.globals["SHORT_RATING"] = _icons.SHORT_RATING
repo = Repository()


def _rating_options() -> list[dict[str, object]]:
    return [
        {"value": rating, "label": f"{rating} - {descriptor.label} ({descriptor.percentage}%)"}
        for rating, descriptor in sorted(RATING_SCALE.items(), reverse=True)
    ]


def _get_session_user(request: Request) -> dict | None:
    """Extract and verify the session user from cookie."""
    token = request.cookies.get(auth_module.SESSION_COOKIE_NAME)
    if not token:
        return None
    return auth_module.verify_session_token(token)


# ---------------------------------------------------------------------------
# Roles & access control
#   viewer     - a technician: own profile + OPL library only
#   supervisor - assess staff, see the plant directory, download reports
#   admin      - everything, including Plant Setup and IT / System
# ---------------------------------------------------------------------------

ROLE_RANK = {"viewer": 0, "supervisor": 1, "admin": 2}

PUBLIC_PATHS = {
    "/login", "/logout", "/healthz", "/api/health", "/favicon.ico",
    "/api/auth/login", "/api/auth/logout", "/api/auth/me", "/api/auth/ldap-status",
}
ADMIN_PREFIXES = ("/admin", "/deployment", "/docs", "/redoc", "/openapi.json", "/api/auth/ldap-users")
VIEWER_PREFIXES = ("/opl", "/api/opl", "/me", "/my-skills", "/tasks", "/training", "/api/scoring/rating-scale")

SUPERVISOR_TITLE_WORDS = ("supervisor", "engineer", "executive", "manager", "head", "superintendent", "foreman", "lead")


def _role_of(user: dict | None) -> str:
    if not user:
        return ""
    if auth_module.is_admin_user(user):
        return "admin"
    role = str(user.get("role") or "supervisor")
    return role if role in ROLE_RANK else "supervisor"


templates.env.globals["role_of"] = _role_of


def _supervises(user: dict, employee) -> bool:
    """True when the employee's supervisor field names this user."""
    sup = (employee.supervisor or "").lower()
    if not sup:
        return False
    display = str(user.get("display_name") or "").strip().lower()
    username = str(user.get("username") or "").strip().lower()
    if display and display in sup:
        return True
    if username and (f"({username})" in sup or f"({username.split('.')[0]})" in sup):
        return True
    return False


def _match_employee(user: dict):
    """Find the employee record that belongs to a signed-in user (by e-mail or username)."""
    email = str(user.get("email") or "").strip().lower()
    username = str(user.get("username") or "").strip().lower()
    for emp in repo.list_employees():
        emp_email = (emp.email or "").strip().lower()
        if emp_email and (emp_email == email or emp_email.split("@")[0] == username):
            return emp
    return None


def _finalize_user(user: dict) -> dict:
    """Decide the role at sign-in and link the user to their own employee record.

    Admins stay admins. A user who is tracked in the matrix, supervises nobody and
    has no supervisory job title becomes a *viewer* (own profile + OPL only).
    Everyone else keeps supervisor access.
    """
    user = dict(user)
    try:
        own = _match_employee(user)
        if own:
            user["employee_id"] = own.id
        if not auth_module.is_admin_user(user):
            has_team = any(_supervises(user, e) for e in repo.list_employees())
            title = str(user.get("title") or "").lower()
            senior_title = any(word in title for word in SUPERVISOR_TITLE_WORDS)
            if own and not has_team and not senior_title:
                user["role"] = "viewer"
            else:
                user["role"] = "supervisor"
    except Exception:
        pass  # never block sign-in because the directory lookup failed
    return user


def _safe_next(url: str | None) -> str:
    """Only allow redirects to pages inside this site."""
    url = (url or "/").strip()
    if not url.startswith("/") or url.startswith("//") or "\\" in url or "://" in url:
        return "/"
    return url


def _viewer_may_open(user: dict, path: str) -> bool:
    if path == "/" or path.startswith(VIEWER_PREFIXES):
        return True
    own_id = str(user.get("employee_id") or "")
    if own_id:
        for prefix in (f"/employee/{own_id}", f"/api/employees/{own_id}"):
            if path == prefix or path.startswith(prefix + "/"):
                return True
    return False


@app.middleware("http")
async def require_login(request: Request, call_next):
    path = request.url.path
    user = _get_session_user(request)
    request.state.user = user  # lets every page show the right menu
    if path in PUBLIC_PATHS:
        return await call_next(request)

    is_api = path.startswith("/api/")
    if not user:
        if is_api:
            return JSONResponse({"error": "Please sign in first."}, status_code=401)
        target = path + (f"?{request.url.query}" if request.url.query else "")
        from urllib.parse import quote
        return RedirectResponse(url=f"/login?next={quote(target, safe='/')}", status_code=302)

    role = _role_of(user)
    allowed = True
    if path.startswith(ADMIN_PREFIXES):
        allowed = role == "admin"
    elif role == "viewer":
        allowed = _viewer_may_open(user, path)

    if not allowed:
        if is_api:
            return JSONResponse({"error": "Forbidden: you do not have access to this."}, status_code=403)
        return templates.TemplateResponse(
            request, "forbidden.html", {"session_user": user}, status_code=403,
        )
    return await call_next(request)


# When the site is published under a folder (for example https://host/tpm-matrix/),
# set BASE_PATH=/tpm-matrix. Inside the app every link stays "/tasks"; this is the one
# place that adds the folder to redirects and to the links in each page.
_base = os.getenv("BASE_PATH", "").strip().strip("/")
BASE_PATH = f"/{_base}" if _base else ""
_LINK_RE = re.compile(r"""((?:href|action|src)=["']|fetch\(['"])/(?!/)""")


def _with_base(url: str) -> str:
    if not BASE_PATH or not url.startswith("/") or url.startswith("//"):
        return url
    if url == BASE_PATH or url.startswith((BASE_PATH + "/", BASE_PATH + "?")):
        return url
    return BASE_PATH + url


@app.middleware("http")
async def serve_under_base_path(request: Request, call_next):
    if not BASE_PATH:
        return await call_next(request)
    path = re.sub(r"/{2,}", "/", request.scope["path"])  # some proxies add extra slashes
    request.scope["path"] = path
    if path == BASE_PATH or path.startswith(BASE_PATH + "/"):  # the proxy kept the folder
        request.scope["path"] = path[len(BASE_PATH):] or "/"
        request.scope["raw_path"] = request.scope["path"].encode()
    response = await call_next(request)
    if "location" in response.headers:
        response.headers["location"] = _with_base(response.headers["location"])
    if not response.headers.get("content-type", "").startswith("text/html"):
        return response
    body = b"".join([chunk async for chunk in response.body_iterator])
    html = _LINK_RE.sub(lambda m: m.group(1) + BASE_PATH + "/", body.decode("utf-8"))
    headers = {k: v for k, v in response.headers.items() if k.lower() not in ("content-length", "set-cookie")}
    new = HTMLResponse(html, status_code=response.status_code, headers=headers)
    for key, value in response.raw_headers:
        if key.lower() == b"set-cookie":
            new.raw_headers.append((key, value))
    return new


# ---------------------------------------------------------------------------
# HTML views
# ---------------------------------------------------------------------------

# ---------------------------------------------------------------------------
# My Tasks
# ---------------------------------------------------------------------------

_TASK_CACHE: dict[tuple, tuple[float, dict]] = {}
_TASK_CACHE_SECONDS = 30


def _clear_task_cache() -> None:
    _TASK_CACHE.clear()


def _tasks_for(user: dict | None) -> dict:
    """The signed-in person's pending work (cached briefly, as every page shows the count)."""
    import time

    if not user:
        return {"tasks": [], "progress": {"total": 0, "done": 0}, "counts": {"overdue": 0, "soon": 0, "action": 0},
                "cycle": task_rules.cycle_name(dt.date.today()), "cycle_end": task_rules.quarter_bounds(dt.date.today())[1]}
    key = (id(repo), str(user.get("username", "")).lower(), _role_of(user))
    cached = _TASK_CACHE.get(key)
    if cached and time.monotonic() - cached[0] < _TASK_CACHE_SECONDS:
        return cached[1]

    role = _role_of(user)
    team_ids = [] if role == "viewer" else [e.id for e in repo.list_employees() if _supervises(user, e)]
    warnings: list[dict] = []
    if role == "admin":
        warnings = _setup_checklist(
            repo.list_department_records(), repo.list_position_records(), repo.list_all_employees()
        )["warnings"]
    result = task_rules.build(
        get_profile=repo.get_profile,
        team_ids=team_ids,
        own_id=user.get("employee_id"),
        setup_warnings=warnings,
        today=dt.date.today(),
        get_assignments=repo.list_assignments,
        get_skills=repo.list_skill_assignments,
    )
    _TASK_CACHE[key] = (time.monotonic(), result)
    return result


def _task_count(user: dict | None) -> int:
    try:
        return int(_tasks_for(user)["counts"]["action"])
    except Exception:
        return 0  # the menu badge must never break a page


templates.env.globals["task_count"] = _task_count


@app.get("/tasks", response_class=HTMLResponse)
def my_tasks(request: Request):
    session_user = _get_session_user(request) or {}
    _clear_task_cache()  # opening the page always shows fresh data
    data = _tasks_for(session_user)
    return templates.TemplateResponse(
        request, "tasks.html",
        {**data, "session_user": session_user, "today": dt.date.today()},
    )


REASSESS_AFTER_DAYS = 180
_STATUS_ORDER = {"due": 0, "gap": 1, "partial": 2, "ok": 3}


def _team_row(employee, today: dt.date) -> dict:
    """One row of the personnel list: the person plus a plain-language status."""
    profile = repo.get_profile(employee.id)
    overall = profile.overall
    gap_count = sum(1 for g in profile.gaps if g.status.value == "Gap")
    last_date = None
    if profile.assessments:
        try:
            last_date = dt.date.fromisoformat(str(profile.assessments[0].assessment_date)[:10])
        except ValueError:
            last_date = None

    if overall.assessed_count == 0:
        status, label = "due", "Not assessed yet"
    elif not task_rules.assessed_this_cycle(profile, today):
        status, label = "due", f"Due this cycle ({task_rules.cycle_name(today)})"
    elif gap_count:
        status, label = "gap", f"{gap_count} skill gap{'s' if gap_count != 1 else ''}"
    elif overall.unassessed_count:
        status, label = "partial", f"{overall.unassessed_count} not checked yet"
    else:
        status, label = "ok", "All good"

    return {
        "employee": employee,
        "status": status,
        "status_label": label,
        "percentage": overall.percentage,
        "assessed": overall.assessed_count,
        "total": overall.assessed_count + overall.unassessed_count,
        "gap_count": gap_count,
        "last_date": last_date.isoformat() if last_date else None,
    }


@app.get("/", response_class=HTMLResponse)
def employee_list(request: Request, dept: str | None = None, view: str | None = None):
    session_user = _get_session_user(request) or {}
    role = _role_of(session_user)

    # Technicians go straight to their own profile.
    if role == "viewer" and session_user.get("employee_id"):
        return RedirectResponse(url="/me", status_code=302)

    employees = repo.list_employees(department=dept)
    has_team = any(_supervises(session_user, e) for e in repo.list_employees())
    if view not in ("team", "all"):
        view = "team" if has_team and not dept else "all"
    if view == "team" and has_team:
        employees = [e for e in employees if _supervises(session_user, e)]
    else:
        view = "all"

    today = dt.date.today()
    rows = sorted(
        (_team_row(e, today) for e in employees),
        key=lambda r: (_STATUS_ORDER[r["status"]], r["employee"].employee_number),
    )
    counts = {key: sum(1 for r in rows if r["status"] == key) for key in _STATUS_ORDER}

    return templates.TemplateResponse(
        request, "employees.html",
        {
            "employees": employees,
            "rows": rows,
            "counts": counts,
            "view": view,
            "has_team": has_team,
            "departments": repo.list_departments(),
            "selected_dept": dept or "",
            "today": today.isoformat(),
            "session_user": session_user or None,
        },
    )


@app.get("/me")
def my_profile(request: Request):
    """Shortcut to the signed-in user's own competency profile."""
    session_user = _get_session_user(request) or {}
    own_id = session_user.get("employee_id")
    if not own_id:
        return RedirectResponse(url="/", status_code=302)
    return RedirectResponse(url=f"/employee/{own_id}", status_code=302)


@app.get("/employee/{employee_id}", response_class=HTMLResponse)
def employee_dashboard(request: Request, employee_id: str):
    try:
        profile = repo.get_profile(employee_id)
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")
    return templates.TemplateResponse(
        request, "dashboard.html",
        {
            "profile": profile,
            "employee": profile.employee,
            "today": dt.date.today().isoformat(),
            "session_user": _get_session_user(request),
            "assignments": repo.list_assignments(employee_id),
            "is_own_profile": (_get_session_user(request) or {}).get("employee_id") == employee_id,
            "message": request.query_params.get("msg"),
        },
    )


@app.get("/employee/{employee_id}/chart.svg")
def employee_chart(employee_id: str, size: int = 1000):
    try:
        profile = repo.get_profile(employee_id)
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")
    svg = render_radar_svg(profile.scores, size=size, employee_name=profile.employee.full_name)
    return Response(svg, media_type="image/svg+xml")


def _quarter_cycle(day: dt.date, offset: int = 0) -> str:
    """Name of the review cycle for a date, e.g. '2026 Q4 Periodic Review'."""
    index = day.year * 4 + (day.month - 1) // 3 + offset
    return f"{index // 4} Q{index % 4 + 1} Periodic Review"


def _assess_context(request: Request, profile, **extra) -> dict:
    today = dt.date.today()
    session_user = _get_session_user(request)
    assessor = ""
    if session_user:
        assessor = str(session_user.get("display_name") or session_user.get("username") or "")
    context = {
        "profile": profile,
        "employee": profile.employee,
        "ratings": _rating_options(),
        "rating_scale": [
            {"value": rating, "label": descriptor.label, "percentage": descriptor.percentage}
            for rating, descriptor in sorted(RATING_SCALE.items())
        ],
        "cycles": [_quarter_cycle(today, -1), _quarter_cycle(today), _quarter_cycle(today, 1)],
        "current_cycle": _quarter_cycle(today),
        "assessor_name": assessor or (profile.employee.supervisor or ""),
        "today": today.isoformat(),
        "saved": False,
        "error": None,
        "session_user": session_user,
        "all_competencies": repo.list_competencies(),
        "position_requirements": repo.get_position_requirements(profile.employee.position_id),
    }
    context.update(extra)
    return context


@app.get("/assess/{employee_id}", response_class=HTMLResponse)
def assessment_form(request: Request, employee_id: str):
    try:
        profile = repo.get_profile(employee_id)
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")
    return templates.TemplateResponse(
        request, "assess.html",
        _assess_context(request, profile, saved=request.query_params.get("saved") == "1"),
    )


@app.post("/assess/{employee_id}", response_class=HTMLResponse)
async def submit_assessment(
    request: Request,
    employee_id: str,
):
    try:
        profile = repo.get_profile(employee_id)
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")

    form = await request.form()
    session_user = _get_session_user(request) or {}
    signed_in_name = str(session_user.get("display_name") or session_user.get("username") or "")
    cycle_name = str(form.get("cycle_name", "")).strip() or _quarter_cycle(dt.date.today())
    assessor_name = str(form.get("assessor_name", "")).strip() or signed_in_name or "Supervisor"
    assessment_date = str(form.get("assessment_date", "")).strip() or dt.date.today().isoformat()
    remarks = str(form.get("remarks", "")).strip()

    ratings: dict[str, int] = {}
    for key, value in form.items():
        if key.startswith("rating_"):
            comp_id = key.removeprefix("rating_")
            val_str = str(value).strip()
            if val_str not in ("", "None", "undefined"):
                try:
                    ratings[comp_id] = int(val_str)
                except ValueError:
                    pass

    # Read competencies explicitly removed by user clicking the ✕ button
    removed_raw = str(form.get("removed_competencies", "")).strip()
    removed_competencies = {c.strip() for c in removed_raw.split(",") if c.strip()}
    present_comp_ids = {k.removeprefix("rating_") for k in form if k.startswith("rating_")}

    if not ratings and not removed_competencies:
        return templates.TemplateResponse(
            request, "assess.html",
            _assess_context(request, profile, error="Please rate at least one competency before submitting."),
            status_code=400,
        )

    try:
        repo.ensure_exclusion_tables()
        with repo.connect() as conn:
            with conn:
                if removed_competencies:
                    for cid in removed_competencies:
                        conn.execute(
                            "INSERT OR IGNORE INTO employee_excluded_competencies (employee_id, competency_id) VALUES (?, ?)",
                            (employee_id, cid),
                        )
                        conn.execute(
                            "DELETE FROM employee_current_scores WHERE employee_id = ? AND competency_id = ?",
                            (employee_id, cid),
                        )
                if present_comp_ids:
                    placeholders = ",".join("?" for _ in present_comp_ids)
                    conn.execute(
                        f"DELETE FROM employee_excluded_competencies WHERE employee_id = ? AND competency_id IN ({placeholders})",
                        (employee_id, *present_comp_ids),
                    )

        if ratings:
            repo.record_assessment(
                employee_id=employee_id,
                assessor_name=assessor_name,
                cycle_name=cycle_name,
                assessment_date=assessment_date,
                ratings=ratings,
                remarks=remarks or None,
            )
    except (LookupError, ValueError) as exc:
        err_profile = repo.get_profile(employee_id)
        return templates.TemplateResponse(
            request, "assess.html",
            _assess_context(request, err_profile, error=str(exc)),
            status_code=400,
        )

    _clear_task_cache()
    updated_profile = repo.get_profile(employee_id)
    next_task = next(
        (t for t in _tasks_for(session_user)["tasks"] if t.kind == "assess" and t.employee_id != employee_id),
        None,
    )
    return templates.TemplateResponse(
        request, "assess.html",
        _assess_context(request, updated_profile, saved=True, next_task=next_task),
    )


@app.get("/reports", response_class=HTMLResponse)
def reports_index(request: Request):
    return templates.TemplateResponse(
        request, "reports.html",
        {
            "employees": repo.list_employees(),
            "departments": repo.list_departments(),
            "today": dt.date.today().isoformat(),
            "session_user": _get_session_user(request),
        },
    )


@app.get("/reports/{kind}/download")
def download_report(kind: str, employee: str | None = None, department: str | None = None, fmt: str = "pdf"):
    """Generate (or re-generate) a report on demand and stream it back."""
    if fmt not in ("pdf", "xlsx"):
        raise HTTPException(status_code=400, detail="fmt must be pdf or xlsx")
    wanted = (fmt,)
    try:
        if kind == "individual":
            if not employee:
                raise HTTPException(status_code=400, detail="employee is required")
            artifact = report_builder.individual_competency_report(repo, employee, OUTPUT_DIR, fmt=wanted)
        elif kind == "department":
            if not department:
                raise HTTPException(status_code=400, detail="department is required")
            artifact = report_builder.department_competency_report(repo, department, OUTPUT_DIR, fmt=wanted)
        elif kind == "gap":
            artifact = report_builder.competency_gap_report(repo, OUTPUT_DIR, department=department, fmt=wanted)
        elif kind == "training":
            artifact = report_builder.training_needs_report(repo, OUTPUT_DIR, department=department, fmt=wanted)
        elif kind == "progress":
            if not employee:
                raise HTTPException(status_code=400, detail="employee is required")
            artifact = report_builder.competency_progress_report(repo, employee, OUTPUT_DIR, fmt=wanted)
        else:
            raise HTTPException(status_code=404, detail=f"unknown report '{kind}'")
    except LookupError as exc:
        raise HTTPException(status_code=404, detail=str(exc))

    path = artifact.pdf if fmt == "pdf" else artifact.xlsx
    if path is None or not Path(path).exists():
        raise HTTPException(status_code=500, detail="report generation failed")
    media = "application/pdf" if fmt == "pdf" else "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    return FileResponse(path, media_type=media, filename=Path(path).name)


# ---------------------------------------------------------------------------
# Auth: Login / Logout / LDAP Admin
# ---------------------------------------------------------------------------

@app.get("/login", response_class=HTMLResponse)
def login_page(request: Request, next: str = "/"):
    session_user = _get_session_user(request)
    next = _safe_next(next)
    if session_user:
        return RedirectResponse(url=next, status_code=302)
    return templates.TemplateResponse(
        request, "login.html",
        {"next_url": next, "error": None, "message": None, "session_user": None},
    )


@app.post("/login", response_class=HTMLResponse)
async def login_submit(request: Request):
    form = await request.form()
    username = str(form.get("username", "")).strip()
    password = str(form.get("password", ""))
    next_url = str(form.get("next", "/"))

    user, error = auth_module.authenticate_user_detailed(username, password)
    if not user:
        return templates.TemplateResponse(
            request, "login.html",
            {"next_url": next_url, "error": error, "message": None, "session_user": None},
            status_code=401,
        )

    user = _finalize_user(user)
    token = auth_module.create_session_token(user)
    target = _safe_next(next_url)
    if target == "/":
        target = "/tasks"  # start with what is waiting for this person
    response = RedirectResponse(url=target, status_code=303)
    response.set_cookie(
        key=auth_module.SESSION_COOKIE_NAME,
        value=token,
        max_age=auth_module.SESSION_DURATION_SECONDS,
        httponly=True,
        samesite="lax",
    )
    return response


@app.get("/logout")
def logout():
    response = RedirectResponse(url="/login", status_code=303)
    response.delete_cookie(auth_module.SESSION_COOKIE_NAME)
    return response


@app.get("/admin/ldap", response_class=HTMLResponse)
def admin_ldap_page(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        return RedirectResponse(url="/login?next=/admin/ldap", status_code=302)
    ldap_status = auth_module.check_ldap_connection()
    config = {
        "LDAP_HOST": auth_module.LDAP_HOST,
        "LDAP_PORT": auth_module.LDAP_PORT,
        "LDAP_DOMAIN": auth_module.ROOT_DOMAIN,
        "LDAP_BASE_DN": auth_module.LDAP_BASE_DN,
        "LDAP_USE_SSL": auth_module.LDAP_USE_SSL,
        "LOCAL_ADMIN_USER": auth_module.LOCAL_ADMIN_USER,
        "LOCAL_ADMIN_PASSWORD": auth_module.LOCAL_ADMIN_PASSWORD,
    }
    return templates.TemplateResponse(
        request, "admin_ldap.html",
        {"ldap_status": ldap_status, "config": config, "message": request.query_params.get("msg"), "error": None, "session_user": session_user},
    )


@app.post("/admin/ldap/save")
async def admin_ldap_save(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        return RedirectResponse(url="/login?next=/admin/ldap", status_code=302)
    form = await request.form()
    env_path = ROOT / ".env"
    lines: list[str] = []
    if env_path.exists():
        with open(env_path, "r", encoding="utf-8") as f:
            lines = f.readlines()

    updates = {
        "LDAP_HOST": str(form.get("ldap_host", auth_module.LDAP_HOST)),
        "LDAP_PORT": str(form.get("ldap_port", auth_module.LDAP_PORT)),
        "LDAP_DOMAIN": str(form.get("ldap_domain", auth_module.ROOT_DOMAIN)),
        "LDAP_BASE_DN": str(form.get("ldap_base_dn", auth_module.LDAP_BASE_DN)),
        "LDAP_USE_SSL": "true" if form.get("ldap_use_ssl") else "false",
        "LOCAL_ADMIN_USER": str(form.get("local_admin_user", auth_module.LOCAL_ADMIN_USER)),
        "LOCAL_ADMIN_PASSWORD": str(form.get("local_admin_password", auth_module.LOCAL_ADMIN_PASSWORD)),
    }
    updated_keys: set[str] = set()
    new_lines: list[str] = []
    for line in lines:
        matched = False
        for key in updates:
            if line.startswith(f"{key}=") or line.startswith(f"{key} ="):
                new_lines.append(f"{key}={updates[key]}\n")
                updated_keys.add(key)
                matched = True
                break
        if not matched:
            new_lines.append(line)
    for key, val in updates.items():
        if key not in updated_keys:
            new_lines.append(f"{key}={val}\n")
    with open(env_path, "w", encoding="utf-8") as f:
        f.writelines(new_lines)
    return RedirectResponse(url="/admin/ldap?msg=Configuration+saved+to+.env", status_code=303)


SYSTEM_TABS = {"ldap", "windows", "mysql", "docker", "linux", "actions"}


@app.get("/admin", response_class=HTMLResponse)
@app.get("/admin/employees", response_class=HTMLResponse)
@app.get("/admin/training", response_class=HTMLResponse)
@app.get("/admin/system", response_class=HTMLResponse)
def admin_portal(request: Request, tab: str | None = None):
    session_user = _get_session_user(request)
    if not session_user:
        return RedirectResponse(url=f"/login?next={request.url.path}", status_code=302)
    if not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    active_tab = tab or request.query_params.get("tab")
    if not active_tab:
        if request.url.path == "/admin/training":
            active_tab = "training-setup"
        elif request.url.path == "/admin/system":
            active_tab = "ldap"
        else:
            active_tab = "employee-setup"
    # Plant Setup (people, departments, training) is kept apart from IT / System.
    section = "system" if active_tab in SYSTEM_TABS else "plant"

    sys_info = {
        "os_platform": platform.platform(),
        "python_version": platform.python_version(),
        "pid": os.getpid(),
        "host": os.getenv("HOST", "127.0.0.1"),
        "port": os.getenv("PORT", "8000"),
        "workers": os.getenv("WORKERS", "1"),
        "server_time": dt.datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
    }
    config = {
        "LDAP_HOST": auth_module.LDAP_HOST,
        "LDAP_PORT": auth_module.LDAP_PORT,
        "LDAP_DOMAIN": auth_module.ROOT_DOMAIN,
        "LDAP_BASE_DN": auth_module.LDAP_BASE_DN,
        "LDAP_USE_SSL": auth_module.LDAP_USE_SSL,
        "LOCAL_ADMIN_USER": auth_module.LOCAL_ADMIN_USER,
        "LOCAL_ADMIN_PASSWORD": auth_module.LOCAL_ADMIN_PASSWORD,
    }

    raw_ldap_users = auth_module.fetch_ldap_directory_users()
    db_employees = {e.employee_number: e for e in repo.list_all_employees()}
    db_by_email = {e.email.lower(): e for e in repo.list_all_employees() if e.email}

    setup_users: list[dict[str, Any]] = []
    for u in raw_ldap_users:
        emp = db_employees.get(u.get("employeeNumber")) or db_by_email.get(u.get("mail", "").lower())
        u_dict = dict(u)
        u_dict["is_active"] = bool(emp.is_active) if emp else False
        u_dict["assigned_department"] = emp.department if emp else u.get("department", "")
        u_dict["assigned_position_id"] = emp.position_id if emp else ""
        u_dict["assigned_position_title"] = emp.position_title if emp else u.get("title", "")
        u_dict["years_of_experience"] = emp.years_of_experience if emp else u.get("yearsOfExperience", 3)
        setup_users.append(u_dict)

    repo.ensure_training_tables()
    repo.ensure_opl_tables()
    department_records = repo.list_department_records()
    position_records = repo.list_position_records()
    all_people = repo.list_all_employees()

    return templates.TemplateResponse(
        request, "admin.html",
        {
            "ldap_status": auth_module.check_ldap_connection(),
            "db_info": repo.get_database_stats(),
            "sys_info": sys_info,
            "active_tab": active_tab,
            "section": section,
            "config": config,
            "session_user": session_user,
            "message": request.query_params.get("msg"),
            "error": request.query_params.get("err"),
            "employees": repo.list_all_employees(),
            "departments": repo.list_departments(),
            "plant_departments": repo.list_plant_departments(),
            "positions": repo.list_positions(),
            "department_records": department_records,
            "position_records": position_records,
            "supervisor_options": repo.list_supervisor_options(),
            "checklist": _setup_checklist(department_records, position_records, all_people),
            "today": dt.date.today().isoformat(),
            "training_courses": repo.list_training_courses(active_only=False),
            "training_records": repo.list_training_records(),
            "setup_users": setup_users,
        },
    )


@app.post("/admin/employees/save")
async def admin_save_employee(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    sam_account_name = str(form.get("sam_account_name", "")).strip()
    ldap_user = auth_module.get_ldap_user(sam_account_name)
    if not ldap_user:
        raise HTTPException(
            status_code=400,
            detail=f"User '{sam_account_name}' does not exist in Active Directory (hume.net).",
        )

    emp_data = dict(ldap_user)
    if form.get("department"):
        emp_data["department"] = str(form.get("department")).strip()
    if form.get("position_id"):
        emp_data["position_id"] = str(form.get("position_id")).strip()
    if form.get("supervisor"):
        emp_data["supervisor"] = str(form.get("supervisor")).strip()
    if form.get("years_of_experience"):
        try:
            emp_data["years_of_experience"] = int(form.get("years_of_experience"))
        except ValueError:
            pass
    raw_active = form.get("is_active")
    emp_data["is_active"] = raw_active in (True, 1, "1", "true", "on", "yes")

    repo.configure_employee(emp_data)
    return RedirectResponse(
        url="/admin?tab=employee-setup&msg=Employee+configured+successfully",
        status_code=303,
    )


@app.post("/admin/employees/sync")
async def admin_sync_employees(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")
    repo.ensure_plant_positions()
    return RedirectResponse(
        url="/admin?tab=employee-setup&msg=Employees+synchronized+with+Active+Directory",
        status_code=303,
    )


@app.post("/admin/training/assign")
async def admin_training_assign(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    data = {
        "employee_id": str(form.get("employee_id", "")).strip(),
        "course_id": str(form.get("course_id", "")).strip() or None,
        "title": str(form.get("title", "")).strip(),
        "provider": str(form.get("provider", "")).strip() or None,
        "completion_date": str(form.get("completion_date", "")).strip() or None,
        "status": str(form.get("status", "Scheduled")).strip(),
        "reassessment_cycle": str(form.get("reassessment_cycle", "")).strip() or None,
        "notes": str(form.get("notes", "")).strip() or None,
    }
    repo.assign_training(data)
    redirect_url = _safe_next(str(form.get("redirect_url", "/admin?tab=training-setup")))
    sep = "&" if "?" in redirect_url else "?"
    return RedirectResponse(
        url=f"{redirect_url}{sep}msg=Training+scheduled+successfully",
        status_code=303,
    )


@app.post("/admin/training/record/status")
async def admin_training_record_status(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    record_id = str(form.get("record_id", "")).strip()
    status = str(form.get("status", "")).strip()
    completion_date = str(form.get("completion_date", "")).strip() or None

    repo.update_training_record_status(record_id, status, completion_date)
    redirect_url = _safe_next(str(form.get("redirect_url", "/admin?tab=training-setup")))
    sep = "&" if "?" in redirect_url else "?"
    return RedirectResponse(
        url=f"{redirect_url}{sep}msg=Training+status+updated+successfully",
        status_code=303,
    )


@app.post("/admin/training/course/save")
async def admin_training_course_save(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    data = {
        "id": str(form.get("id", "")).strip() or None,
        "course_code": str(form.get("course_code", "")).strip(),
        "title": str(form.get("title", "")).strip(),
        "competency_id": str(form.get("competency_id", "")).strip() or None,
        "department": str(form.get("department", "")).strip() or "Crusher Maintenance",
        "provider": str(form.get("provider", "")).strip() or None,
        "duration_hours": int(form.get("duration_hours", 8) or 8),
        "is_active": True,
    }
    repo.create_training_course(data)
    return RedirectResponse(url="/admin?tab=training-setup&msg=Course+saved+successfully", status_code=303)


@app.post("/admin/training/course/delete")
async def admin_training_course_delete(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    course_id = str(form.get("course_id", "")).strip()
    repo.delete_training_course(course_id)
    return RedirectResponse(url="/admin?tab=training-setup&msg=Course+deactivated", status_code=303)


# ---------------------------------------------------------------------------
# Plant Setup: departments, job positions, people
# ---------------------------------------------------------------------------

def _setup_redirect(tab: str, msg: str | None = None, err: str | None = None) -> RedirectResponse:
    from urllib.parse import quote

    url = f"/admin?tab={tab}"
    if msg:
        url += f"&msg={quote(msg)}"
    if err:
        url += f"&err={quote(err)}"
    return RedirectResponse(url=url, status_code=303)


def _setup_checklist(departments: list[dict], positions: list[dict], people: list) -> dict:
    """Counts for the top of Plant Setup, plus anything that still needs fixing."""
    active_people = [e for e in people if e.is_active]
    active_departments = {d["name"] for d in departments if d["is_active"]}
    warnings: list[dict] = []
    no_supervisor = [e for e in active_people if not (e.supervisor or "").strip()]
    if no_supervisor:
        warnings.append({
            "tab": "employee-setup",
            "text": f"{len(no_supervisor)} {'person has' if len(no_supervisor) == 1 else 'people have'} no supervisor: "
                    + ", ".join(e.full_name for e in no_supervisor[:3]) + ("..." if len(no_supervisor) > 3 else ""),
        })
    lost = [e for e in active_people if e.department not in active_departments]
    if lost:
        warnings.append({
            "tab": "employee-setup",
            "text": f"{len(lost)} {'person is' if len(lost) == 1 else 'people are'} in a department that is not active: "
                    + ", ".join(e.full_name for e in lost[:3]) + ("..." if len(lost) > 3 else ""),
        })
    blank = [p for p in positions if not p["requirement_count"]]
    if blank:
        warnings.append({
            "tab": "positions",
            "text": f"{len(blank)} job position{'' if len(blank) == 1 else 's'} with no required skill levels: "
                    + ", ".join(p["title"] for p in blank[:3]) + ("..." if len(blank) > 3 else ""),
        })
    return {
        "departments": len(active_departments),
        "positions": len(positions),
        "people": len(active_people),
        "warnings": warnings,
    }


@app.post("/admin/departments/save")
async def admin_department_save(request: Request):
    form = await request.form()
    dept_id = str(form.get("id", "")).strip() or None
    try:
        repo.save_department(dept_id, str(form.get("name", "")), str(form.get("code", "")), str(form.get("head", "")))
    except ValueError as exc:
        return _setup_redirect("departments", err=str(exc))
    return _setup_redirect("departments", msg="Department updated" if dept_id else "Department added")


@app.post("/admin/departments/active")
async def admin_department_active(request: Request):
    form = await request.form()
    active = str(form.get("active", "")) == "1"
    try:
        repo.set_department_active(str(form.get("id", "")).strip(), active)
    except ValueError as exc:
        return _setup_redirect("departments", err=str(exc))
    return _setup_redirect("departments", msg="Department reactivated" if active else "Department deactivated")


@app.post("/admin/positions/save")
async def admin_position_save(request: Request):
    form = await request.form()
    position_id = str(form.get("id", "")).strip() or None
    copy_from = str(form.get("copy_from", "")).strip() or None
    try:
        saved_id = repo.save_position(position_id, str(form.get("title", "")), str(form.get("department", "")), copy_from)
    except ValueError as exc:
        return _setup_redirect("positions", err=str(exc))
    if not position_id and not copy_from:
        # a blank new position needs its required levels next
        return RedirectResponse(url=f"/admin/positions/{saved_id}?msg=Job+position+added.+Now+set+the+required+levels.", status_code=303)
    return _setup_redirect("positions", msg="Job position updated" if position_id else "Job position added")


@app.post("/admin/positions/delete")
async def admin_position_delete(request: Request):
    form = await request.form()
    try:
        repo.delete_position(str(form.get("id", "")).strip())
    except ValueError as exc:
        return _setup_redirect("positions", err=str(exc))
    return _setup_redirect("positions", msg="Job position removed")


@app.get("/admin/positions/{position_id}", response_class=HTMLResponse)
def admin_position_requirements(request: Request, position_id: str):
    position = repo.get_position(position_id)
    if not position:
        raise HTTPException(status_code=404, detail="Job position not found")
    return templates.TemplateResponse(
        request, "setup_position.html",
        {
            "position": position,
            "competencies": repo.list_competencies(),
            "requirements": repo.get_position_requirements(position_id),
            "rating_scale": [
                {"value": rating, "label": descriptor.label, "percentage": descriptor.percentage}
                for rating, descriptor in sorted(RATING_SCALE.items())
            ],
            "section": "plant",
            "session_user": _get_session_user(request),
            "message": request.query_params.get("msg"),
            "error": request.query_params.get("err"),
        },
    )


@app.post("/admin/positions/{position_id}/requirements")
async def admin_position_requirements_save(request: Request, position_id: str):
    form = await request.form()
    levels: dict[str, int | None] = {}
    for key, value in form.items():
        if key.startswith("req_"):
            text = str(value).strip()
            try:
                levels[key.removeprefix("req_")] = int(text) if text != "" else None
            except ValueError:
                from urllib.parse import quote
                return RedirectResponse(url=f"/admin/positions/{position_id}?err={quote('Required levels must be numbers from 0 to 5.')}", status_code=303)
    try:
        repo.set_position_requirements(position_id, levels)
    except ValueError as exc:
        from urllib.parse import quote
        return RedirectResponse(url=f"/admin/positions/{position_id}?err={quote(str(exc))}", status_code=303)
    return _setup_redirect("positions", msg="Required skill levels saved")


@app.get("/admin/people/next-number")
def admin_people_next_number(department: str = ""):
    return {"employeeNumber": repo.suggest_employee_number(department)}


@app.post("/admin/people/save")
async def admin_person_save(request: Request):
    form = await request.form()
    person_id = str(form.get("id", "")).strip() or None
    supervisor = str(form.get("supervisor", "")).strip()
    if supervisor == "__other__":
        supervisor = str(form.get("supervisor_other", "")).strip()
    data = {
        "id": person_id,
        "full_name": form.get("full_name", ""),
        "employee_number": form.get("employee_number", ""),
        "email": form.get("email", ""),
        "department": form.get("department", ""),
        "position_id": form.get("position_id", ""),
        "supervisor": supervisor,
        "join_date": form.get("join_date", ""),
        "years_of_experience": form.get("years_of_experience", "") or 0,
        "is_active": str(form.get("is_active", "1")) in ("1", "true", "on", "yes"),
    }
    try:
        repo.save_person(data)
    except ValueError as exc:
        return _setup_redirect("employee-setup", err=str(exc))
    return _setup_redirect("employee-setup", msg="Person updated" if person_id else "Person added to the matrix")


@app.post("/admin/people/active")
async def admin_person_active(request: Request):
    form = await request.form()
    person_id = str(form.get("id", "")).strip()
    active = str(form.get("active", "")) == "1"
    if not repo.get_employee(person_id):
        return _setup_redirect("employee-setup", err="That person no longer exists.")
    repo.toggle_employee_active(person_id, active)
    return _setup_redirect("employee-setup", msg="Person reactivated" if active else "Person deactivated. Their history is kept.")


# ---------------------------------------------------------------------------
# Training exercises: a supervisor sets one for a skill, the person completes it
# ---------------------------------------------------------------------------

def _people_in_scope(user: dict) -> list:
    """Who this supervisor may assign to: their own team, or everyone if they have none."""
    everyone = repo.list_employees()
    team = [e for e in everyone if _supervises(user, e)]
    return team or everyone


def _exercise_redirect(msg: str | None = None, err: str | None = None, path: str = "/exercises") -> RedirectResponse:
    from urllib.parse import quote

    url = path
    if msg:
        url += ("&" if "?" in url else "?") + f"msg={quote(msg)}"
    if err:
        url += ("&" if "?" in url else "?") + f"err={quote(err)}"
    return RedirectResponse(url=url, status_code=303)


# ---------------------------------------------------------------------------
# Assigned skills: the supervisor picks a department, ticks people and the
# skills they must complete; each person then sees them under My Skills.
# ---------------------------------------------------------------------------

def _skill_items(employee_id: str) -> list[dict]:
    """One person's assigned skills with where each one stands."""
    skills = repo.list_skill_assignments(employee_id)
    if not skills:
        return []
    return task_rules.skill_progress(
        skills, repo.list_assignments(employee_id), repo.get_profile(employee_id), dt.date.today()
    )


@app.get("/skills", response_class=HTMLResponse)
def skills_assign_page(request: Request, dept: str = ""):
    session_user = _get_session_user(request) or {}
    people = _people_in_scope(session_user)
    departments = sorted({e.department for e in people if e.department})
    if dept not in departments:
        dept = departments[0] if len(departments) == 1 else ""
    in_dept = [e for e in people if e.department == dept] if dept else []

    exercise_count: dict[str, int] = {}
    for x in repo.list_exercises():
        exercise_count[x["competency_id"]] = exercise_count.get(x["competency_id"], 0) + 1
    categories: dict[str, list] = {}
    for c in repo.list_competencies():
        categories.setdefault(c.category, []).append(c)

    rows = []
    for person in in_dept:
        items = _skill_items(person.id)
        if items:
            rows.append({"person": person, "items": items, "done": sum(1 for i in items if i["state"] == "passed")})
    assigned_count = {e.id: 0 for e in in_dept}
    for row in rows:
        assigned_count[row["person"].id] = len(row["items"])

    return templates.TemplateResponse(
        request, "skills_assign.html",
        {
            "departments": departments,
            "dept": dept,
            "people": in_dept,
            "assigned_count": assigned_count,
            "categories": categories,
            "exercise_count": exercise_count,
            "rows": rows,
            "default_due": (dt.date.today() + dt.timedelta(days=30)).isoformat(),
            "today": dt.date.today().isoformat(),
            "session_user": session_user,
            "message": request.query_params.get("msg"),
            "error": request.query_params.get("err"),
        },
    )


def _skills_redirect(dept: str, msg: str | None = None, err: str | None = None) -> RedirectResponse:
    from urllib.parse import quote

    url = "/skills"
    if dept:
        url += f"?dept={quote(dept)}"
    return _exercise_redirect(msg=msg, err=err, path=url)


@app.post("/skills/assign")
async def skills_assign(request: Request):
    session_user = _get_session_user(request) or {}
    form = await request.form()
    dept = str(form.get("dept", ""))
    allowed = {e.id for e in _people_in_scope(session_user)}
    chosen = [i for i in form.getlist("employee_ids") if i in allowed]
    try:
        result = repo.assign_skills(
            chosen, [str(c) for c in form.getlist("competency_ids")],
            str(session_user.get("display_name") or session_user.get("username") or ""), str(form.get("due_date", "")),
        )
    except ValueError as exc:
        return _skills_redirect(dept, err=str(exc))
    _clear_task_cache()
    people_word = "person" if len(chosen) == 1 else "people"
    msg = f"{result['created']} skill assignment{'' if result['created'] == 1 else 's'} added for {len(chosen)} {people_word}."
    if result["updated"]:
        msg += f" {result['updated']} already assigned (due date updated)."
    if result["exercises"]:
        msg += f" {result['exercises']} exercise{'' if result['exercises'] == 1 else 's'} sent to My Tasks."
    return _skills_redirect(dept, msg=msg)


@app.post("/skills/remove")
async def skills_remove(request: Request):
    session_user = _get_session_user(request) or {}
    form = await request.form()
    dept = str(form.get("dept", ""))
    allowed = {e.id for e in _people_in_scope(session_user)}
    assignment_id = str(form.get("id", ""))
    owner = next((s["employee_id"] for s in repo.list_skill_assignments() if s["id"] == assignment_id), None)
    if owner is None or owner not in allowed:
        return _skills_redirect(dept, err="That assigned skill was not found.")
    repo.remove_skill_assignment(assignment_id)
    _clear_task_cache()
    return _skills_redirect(dept, msg="Skill removed from that person.")


@app.get("/my-skills", response_class=HTMLResponse)
def my_skills(request: Request):
    session_user = _get_session_user(request) or {}
    employee_id = session_user.get("employee_id")
    employee = repo.get_employee(employee_id) if employee_id else None
    items = _skill_items(employee_id) if employee else []
    return templates.TemplateResponse(
        request, "my_skills.html",
        {
            "employee": employee,
            "items": items,
            "done": sum(1 for i in items if i["state"] == "passed"),
            "todo": sum(1 for i in items if i["state"] == "todo"),
            "session_user": session_user,
        },
    )


@app.get("/exercises", response_class=HTMLResponse)
def exercises_home(request: Request):
    session_user = _get_session_user(request) or {}
    people = _people_in_scope(session_user)
    ids = {e.id for e in people}
    return templates.TemplateResponse(
        request, "exercises.html",
        {
            "exercises": repo.list_exercises(active_only=False),
            "assignments": [a for a in repo.list_assignments() if a["employee_id"] in ids],
            "people": people,
            "today": dt.date.today().isoformat(),
            "session_user": session_user,
            "message": request.query_params.get("msg"),
            "error": request.query_params.get("err"),
        },
    )


@app.get("/exercises/new", response_class=HTMLResponse)
def exercise_new(request: Request, competency: str = "", employee: str = ""):
    session_user = _get_session_user(request) or {}
    people = _people_in_scope(session_user)
    gap_map = {
        e.id: [g.competency_id for g in repo.get_profile(e.id).gaps if g.status.value == "Gap"]
        for e in people
    }
    return templates.TemplateResponse(
        request, "exercise_form.html",
        {
            "competencies": repo.list_competencies(),
            "people": people,
            "gap_map": gap_map,
            "selected_competency": competency,
            "selected_employee": employee,
            "default_due": (dt.date.today() + dt.timedelta(days=14)).isoformat(),
            "today": dt.date.today().isoformat(),
            "session_user": session_user,
            "error": request.query_params.get("err"),
        },
    )


@app.post("/exercises/save")
async def exercise_save(request: Request):
    session_user = _get_session_user(request) or {}
    form = await request.form()
    questions = []
    for n in range(1, 41):
        q = {
            "question": str(form.get(f"q{n}_text", "")).strip(),
            "a": str(form.get(f"q{n}_a", "")).strip(), "b": str(form.get(f"q{n}_b", "")).strip(),
            "c": str(form.get(f"q{n}_c", "")).strip(), "d": str(form.get(f"q{n}_d", "")).strip(),
            "correct": str(form.get(f"q{n}_correct", "")).strip(),
        }
        if q["question"] or q["a"] or q["b"]:
            questions.append(q)
    data = {
        "title": form.get("title", ""), "kind": form.get("kind", ""), "competency_id": form.get("competency_id", ""),
        "instructions": form.get("instructions", ""), "pass_mark": form.get("pass_mark", "") or 80,
        "created_by": session_user.get("display_name") or session_user.get("username"),
    }
    allowed = {e.id for e in _people_in_scope(session_user)}
    chosen = [i for i in form.getlist("employee_ids") if i in allowed]
    try:
        exercise_id = repo.save_exercise(data, questions)
        assigned = repo.assign_exercise(exercise_id, chosen, data["created_by"] or "", str(form.get("due_date", ""))) if chosen else 0
    except ValueError as exc:
        return _exercise_redirect(err=str(exc), path=f"/exercises/new?competency={data['competency_id']}")
    _clear_task_cache()
    people_text = f" and given to {assigned} {'person' if assigned == 1 else 'people'}" if assigned else ". Nobody has been given it yet"
    return _exercise_redirect(msg=f"Exercise created{people_text}.")


@app.post("/exercises/assign")
async def exercise_assign(request: Request):
    session_user = _get_session_user(request) or {}
    form = await request.form()
    allowed = {e.id for e in _people_in_scope(session_user)}
    chosen = [i for i in form.getlist("employee_ids") if i in allowed]
    if not chosen:
        return _exercise_redirect(err="Please tick at least one person.")
    try:
        assigned = repo.assign_exercise(
            str(form.get("exercise_id", "")), chosen,
            str(session_user.get("display_name") or session_user.get("username") or ""), str(form.get("due_date", "")),
        )
    except ValueError as exc:
        return _exercise_redirect(err=str(exc))
    _clear_task_cache()
    if not assigned:
        return _exercise_redirect(msg="Nothing to do: those people already have this exercise open.")
    return _exercise_redirect(msg=f"Exercise given to {assigned} {'person' if assigned == 1 else 'people'}.")


@app.post("/exercises/active")
async def exercise_active(request: Request):
    form = await request.form()
    active = str(form.get("active", "")) == "1"
    repo.set_exercise_active(str(form.get("id", "")), active)
    return _exercise_redirect(msg="Exercise is available again." if active else "Exercise retired. People who already have it can still finish it.")


def _training_context(request: Request, assignment: dict, **extra) -> dict:
    session_user = _get_session_user(request) or {}
    context = {
        "assignment": assignment,
        "exercise": repo.get_exercise(assignment["exercise_id"]),
        "is_owner": session_user.get("employee_id") == assignment["employee_id"],
        "session_user": session_user,
        "error": None,
        "review": None,
        "just_submitted": False,
    }
    context.update(extra)
    return context


def _load_assignment_for(request: Request, assignment_id: str) -> dict:
    assignment = repo.get_assignment(assignment_id)
    if not assignment:
        raise HTTPException(status_code=404, detail="Exercise not found")
    session_user = _get_session_user(request) or {}
    is_owner = session_user.get("employee_id") == assignment["employee_id"]
    if not is_owner and _role_of(session_user) == "viewer":
        raise HTTPException(status_code=403, detail="Forbidden: this exercise belongs to someone else")
    return assignment


@app.get("/training/{assignment_id}", response_class=HTMLResponse)
def training_open(request: Request, assignment_id: str):
    assignment = _load_assignment_for(request, assignment_id)
    return templates.TemplateResponse(request, "training_do.html", _training_context(request, assignment))


@app.post("/training/{assignment_id}/submit", response_class=HTMLResponse)
async def training_submit(request: Request, assignment_id: str):
    assignment = _load_assignment_for(request, assignment_id)
    session_user = _get_session_user(request) or {}
    if session_user.get("employee_id") != assignment["employee_id"]:
        raise HTTPException(status_code=403, detail="Forbidden: only the person it was given to can complete this exercise")
    form = await request.form()
    answers = {key.removeprefix("answer_"): str(value) for key, value in form.items() if key.startswith("answer_")}
    try:
        result = repo.submit_assignment(assignment_id, answers, confirmed=str(form.get("confirmed", "")) == "1")
    except ValueError as exc:
        return templates.TemplateResponse(
            request, "training_do.html",
            _training_context(request, assignment, error=str(exc), answers=answers), status_code=400,
        )
    _clear_task_cache()
    return templates.TemplateResponse(
        request, "training_do.html",
        _training_context(request, result, review=result.get("review"), just_submitted=True),
    )


# ---------------------------------------------------------------------------
# One Point Lessons (OPL) & Visual SOPs
# ---------------------------------------------------------------------------

@app.get("/opl", response_class=HTMLResponse)
def opl_portal(request: Request, dept: str | None = None):
    repo.ensure_opl_tables()
    all_opls = repo.list_opl_lessons(active_only=True)
    opls = [o for o in all_opls if not dept or (hasattr(o, "department") and o.department == dept) or (isinstance(o, dict) and o.get("department") == dept)]
    return templates.TemplateResponse(
        request, "opl.html",
        {
            "all_opls": all_opls,
            "opls": opls,
            "selected_dept": dept or "",
            "departments": repo.list_departments(),
            "competencies": repo.list_competencies(),
            "session_user": _get_session_user(request),
            "message": request.query_params.get("msg"),
            "error": None,
        },
    )


@app.get("/opl/{lesson_id}", response_class=HTMLResponse)
def opl_sheet_view(request: Request, lesson_id: str):
    repo.ensure_opl_tables()
    lesson = repo.get_opl_lesson(lesson_id)
    if not lesson:
        raise HTTPException(status_code=404, detail=f"One Point Lesson '{lesson_id}' not found")
    return templates.TemplateResponse(
        request, "opl_detail.html",
        {
            "opl": lesson,
            "session_user": _get_session_user(request),
        },
    )


@app.post("/admin/opl/save")
async def admin_opl_save(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    data = {
        "id": str(form.get("id", "")).strip() or None,
        "opl_number": str(form.get("opl_number", "")).strip(),
        "title": str(form.get("title", "")).strip(),
        "opl_type": str(form.get("opl_type", "Basic Knowledge")).strip(),
        "competency_id": str(form.get("competency_id", "")).strip() or None,
        "department": str(form.get("department", "")).strip() or "Crusher Maintenance",
        "equipment_name": str(form.get("equipment_name", "")).strip(),
        "author_name": str(form.get("author_name", "")).strip() or "EHS Lead",
        "summary_points": str(form.get("summary_points", "")).strip(),
        "safety_precautions": str(form.get("safety_precautions", "")).strip(),
        "icon": str(form.get("icon", "📋")).strip() or "📋",
        "is_active": True,
    }
    repo.create_or_update_opl_lesson(data)
    redirect_url = _safe_next(str(form.get("redirect_url", "/opl")))
    sep = "&" if "?" in redirect_url else "?"
    return RedirectResponse(
        url=f"{redirect_url}{sep}msg=One+Point+Lesson+saved+successfully",
        status_code=303,
    )


@app.post("/admin/opl/delete")
async def admin_opl_delete(request: Request):
    session_user = _get_session_user(request)
    if not session_user or not auth_module.is_admin_user(session_user):
        raise HTTPException(status_code=403, detail="Forbidden: Admin access required")

    form = await request.form()
    opl_id = str(form.get("opl_id", "")).strip()
    repo.delete_opl_lesson(opl_id)
    return RedirectResponse(url="/opl?msg=One+Point+Lesson+deactivated", status_code=303)


# ---------------------------------------------------------------------------
# Deployment & Operations Center
# ---------------------------------------------------------------------------

@app.get("/deployment", response_class=HTMLResponse)
def deployment_dashboard(request: Request):
    sys_info = {
        "os_platform": platform.platform(),
        "python_version": platform.python_version(),
        "pid": os.getpid(),
        "host": os.getenv("HOST", "127.0.0.1"),
        "port": os.getenv("PORT", "8000"),
        "workers": os.getenv("WORKERS", "1"),
        "server_time": dt.datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
    }

    db_info = repo.get_database_stats()

    report_files = [f for f in OUTPUT_DIR.glob("*.*") if f.is_file() and not f.name.startswith(".")] if OUTPUT_DIR.exists() else []
    reports_info = {
        "path": str(OUTPUT_DIR),
        "files_count": len(report_files),
    }

    message = request.query_params.get("msg")

    return templates.TemplateResponse(
        request, "deployment.html",
        {
            "sys_info": sys_info,
            "db_info": db_info,
            "reports_info": reports_info,
            "message": message,
        },
    )


@app.get("/deployment/backup/db")
def download_database_backup():
    if not repo.db_path.exists():
        raise HTTPException(status_code=404, detail="Database file not found")
    timestamp = dt.datetime.now().strftime("%Y%m%d_%H%M%S")
    filename = f"tpm_matrix_backup_{timestamp}.db"
    return FileResponse(
        repo.db_path,
        media_type="application/x-sqlite3",
        filename=filename,
    )


@app.get("/deployment/download/mysql-script")
def download_mysql_script():
    mysql_file = ROOT / "sql" / "mysql_schema.sql"
    if not mysql_file.exists():
        try:
            from seed.export_to_mysql import export
            export()
        except Exception as exc:
            raise HTTPException(status_code=500, detail=f"Failed to generate MySQL script: {exc}")
    return FileResponse(
        mysql_file,
        media_type="application/sql",
        filename="mysql_schema.sql",
    )


@app.post("/deployment/actions/reports")
def action_regenerate_reports():
    try:
        report_builder.individual_competency_report(repo, "emp-101", OUTPUT_DIR)
        report_builder.department_competency_report(repo, "Crusher Maintenance", OUTPUT_DIR)
        report_builder.competency_gap_report(repo, OUTPUT_DIR, department="Crusher Maintenance")
        report_builder.training_needs_report(repo, OUTPUT_DIR, department="Crusher Maintenance")
        report_builder.competency_progress_report(repo, "emp-101", OUTPUT_DIR)
    except Exception as exc:
        raise HTTPException(status_code=500, detail=f"Report regeneration failed: {exc}")
    return RedirectResponse(url="/deployment?msg=All+reports+regenerated+successfully", status_code=303)


@app.post("/deployment/actions/migrate")
def action_apply_migrations():
    try:
        from seed.migrate import main as run_migrations
        run_migrations()
    except Exception as exc:
        raise HTTPException(status_code=500, detail=f"Migration failed: {exc}")
    return RedirectResponse(url="/deployment?msg=Migrations+applied+successfully", status_code=303)


# ---------------------------------------------------------------------------
# JSON API — Auth
# ---------------------------------------------------------------------------

@app.get("/api/auth/ldap-status")
def api_ldap_status():
    return auth_module.check_ldap_connection()


@app.post("/api/auth/login")
async def api_auth_login(request: Request):
    payload = await request.json()
    username = payload.get("username", "")
    password = payload.get("password", "")
    user, error = auth_module.authenticate_user_detailed(username, password)
    if not user:
        return JSONResponse({"status": "error", "error": error}, status_code=401)
    user = _finalize_user(user)
    token = auth_module.create_session_token(user)
    response = JSONResponse({"status": "ok", "user": user})
    response.set_cookie(
        key=auth_module.SESSION_COOKIE_NAME,
        value=token,
        max_age=auth_module.SESSION_DURATION_SECONDS,
        httponly=True,
        samesite="lax",
    )
    return response


@app.get("/api/auth/me")
def api_auth_me(request: Request):
    user = _get_session_user(request)
    if not user:
        return {"authenticated": False, "user": None}
    return {"authenticated": True, "user": user}


@app.post("/api/auth/logout")
def api_auth_logout():
    response = JSONResponse({"status": "logged_out"})
    response.delete_cookie(auth_module.SESSION_COOKIE_NAME)
    return response


@app.get("/api/auth/ldap-users")
def api_ldap_users(q: str = ""):
    return {"users": auth_module.fetch_ldap_directory_users(q)}


@app.get("/api/training/courses")
def api_training_courses():
    repo.ensure_training_tables()
    return {"courses": [c.to_dict() if hasattr(c, "to_dict") else dict(c) for c in repo.list_training_courses(active_only=False)]}


@app.get("/api/training/records")
def api_training_records(employee_id: str | None = None):
    repo.ensure_training_tables()
    return {"records": [r.to_dict() if hasattr(r, "to_dict") else dict(r) for r in repo.list_training_records(employee_id=employee_id)]}


@app.get("/api/opl")
def api_opl_list():
    repo.ensure_opl_tables()
    return {"opls": [o.to_dict() if hasattr(o, "to_dict") else dict(o) for o in repo.list_opl_lessons(active_only=True)]}


@app.get("/api/opl/{lesson_id}")
def api_opl_detail(lesson_id: str):
    repo.ensure_opl_tables()
    lesson = repo.get_opl_lesson(lesson_id)
    if not lesson:
        raise HTTPException(status_code=404, detail=f"One Point Lesson '{lesson_id}' not found")
    return {"opl": lesson.to_dict()}


# ---------------------------------------------------------------------------
# JSON API
# ---------------------------------------------------------------------------

@app.get("/api/employees")
def api_employees(department: str | None = None):
    return {"employees": [e.to_dict() for e in repo.list_employees(department=department)]}


@app.get("/api/employees/{employee_id}")
def api_employee(employee_id: str):
    try:
        return repo.get_profile(employee_id).to_dict()
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")


@app.get("/api/employees/{employee_id}/gaps")
def api_employee_gaps(employee_id: str, actionable_only: bool = False):
    try:
        gaps = repo.get_profile(employee_id).gaps
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")
    if actionable_only:
        gaps = [g for g in gaps if g.is_actionable]
    return {"gaps": [g.to_dict() for g in gaps]}


@app.get("/api/competencies")
def api_competencies():
    return {"competencies": [c.to_dict() for c in repo.list_competencies()]}


@app.get("/api/positions")
def api_positions():
    return {"positions": repo.list_positions()}


@app.get("/api/departments")
def api_departments():
    summaries = [
        camelize(asdict(repo.department_summary(department)))
        for department in repo.list_departments()
    ]
    return {"departments": summaries}


@app.get("/api/scoring/rating-scale")
def api_rating_scale():
    return {
        "scale": [
            {"rating": r, "percentage": d.percentage, "label": d.label}
            for r, d in sorted(RATING_SCALE.items(), reverse=True)
        ]
    }


@app.post("/api/scoring/preview")
async def api_score_preview(request: Request):
    """Live overall-competency preview for the assessment form.

    The browser posts the current form state and the *server* runs the same
    scoring engine used at submission time, so the number a supervisor sees
    before saving can never disagree with the number stored afterwards.
    """
    payload = await request.json()
    ratings = payload.get("ratings", {})
    required = payload.get("required", {})
    if not isinstance(ratings, dict) or not isinstance(required, dict):
        return JSONResponse({"error": "ratings and required must be objects"}, status_code=400)

    # The axis set must be the union of both maps: a competency that carries a
    # requirement but has not been rated yet has to appear in the denominator
    # and be counted as unassessed. Keying off `ratings` alone would report
    # 100% coverage before the supervisor has rated anything.
    keys = list(dict.fromkeys([*required, *ratings]))
    series: list[int | None] = []
    mask: list[bool] = []
    for key in keys:
        mask.append(bool(required.get(key, 0)))
        value = ratings.get(key)
        series.append(None if value in (None, "", "unassessed") else int(value))

    result = calculate_overall(series, required_only=mask)
    return {
        "overallPercentage": result.percentage,
        "totalRating": result.total_rating,
        "maxPossibleRating": result.max_possible_rating,
        "assessedCount": result.assessed_count,
        "unassessedCount": result.unassessed_count,
        "coveragePercentage": round(result.coverage_percentage, 2),
    }


@app.post("/api/assessments")
async def api_create_assessment(request: Request):
    payload = await request.json()
    try:
        assessment = repo.record_assessment(
            employee_id=payload["employeeId"],
            assessor_name=payload["assessorName"],
            cycle_name=payload["cycleName"],
            assessment_date=payload.get("assessmentDate"),
            ratings={k: int(v) for k, v in payload["ratings"].items()},
            remarks=payload.get("remarks"),
        )
    except KeyError as exc:
        return JSONResponse({"error": f"missing field {exc}"}, status_code=400)
    except (LookupError, ValueError) as exc:
        return JSONResponse({"error": str(exc)}, status_code=400)
    _clear_task_cache()
    return {"assessment": assessment.to_dict()}


@app.get("/api/assessments/{assessment_id}")
def api_get_assessment(assessment_id: str):
    try:
        assessment = repo.get_assessment(assessment_id)
        scores = repo.get_assessment_scores(assessment_id)
        return {
            "assessment": assessment.to_dict(),
            "scores": [camelize(s) for s in scores],
        }
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Assessment {assessment_id} not found")


@app.get("/api/employees/{employee_id}/assessments")
def api_employee_assessments(employee_id: str):
    try:
        repo.get_profile(employee_id)
    except LookupError:
        raise HTTPException(status_code=404, detail=f"Employee {employee_id} not found")
    history = repo.progress_history(employee_id)
    return {
        "employeeId": employee_id,
        "assessments": history,
    }


# ---------------------------------------------------------------------------
# Health check endpoints
# ---------------------------------------------------------------------------

@app.get("/healthz", tags=["System"])
@app.get("/api/health", tags=["System"])
def health_check():
    """Liveness and readiness probe for Docker / Kubernetes / load balancers."""
    db_status = "connected"
    try:
        with repo.connect() as conn:
            conn.execute("SELECT 1")
    except Exception:
        db_status = "disconnected"

    status_code = 200 if db_status == "connected" else 503
    status = "ok" if db_status == "connected" else "degraded"
    return JSONResponse(
        {
            "status": status,
            "app": "eflow-tpm-matrix",
            "version": app.version,
            "database": db_status,
        },
        status_code=status_code,
    )

