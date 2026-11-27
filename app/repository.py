"""Database access for the TPM Competency Matrix.

All SQL lives here. It returns plain dataclasses / dicts and hands the
computation to :mod:`app.scoring`, so the scoring rules stay testable
without a database.
"""

from __future__ import annotations

import datetime as dt
import decimal
import os
import queue
import re
import sqlite3
import threading
import time
import uuid
from contextlib import contextmanager
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any, Iterator, Sequence

from .scoring import (
    CompetencyScore,
    GapResult,
    OverallResult,
    analyse_gaps,
    calculate_overall,
    rating_to_percentage,
    summarise_department,
    DepartmentSummary,
)

ROOT = Path(__file__).resolve().parent.parent
DB_PATH = Path(os.getenv("TPM_DATABASE_PATH", str(ROOT / "data" / "tpm_matrix.db")))

# Database engine configuration (sqlite or mysql)
DB_ENGINE = os.getenv("DB_ENGINE", "sqlite").lower()
MYSQL_HOST = os.getenv("MYSQL_HOST", "127.0.0.1")
MYSQL_PORT = int(os.getenv("MYSQL_PORT", "3306"))
MYSQL_USER = os.getenv("MYSQL_USER", "root")
MYSQL_PASSWORD = os.getenv("MYSQL_PASSWORD", "")
MYSQL_DATABASE = os.getenv("MYSQL_DATABASE", "tpm_matrix")


def _normalize_val(val: Any) -> Any:
    if isinstance(val, decimal.Decimal):
        return float(val)
    if isinstance(val, (dt.date, dt.datetime)):
        return val.isoformat()
    return val


class DatabaseRow(dict):
    """Dictionary-like row that supports both column names and integer indexing."""

    def __init__(self, mapping: dict[str, Any], values_tuple: tuple[Any, ...] | None = None):
        normalized = {k: _normalize_val(v) for k, v in mapping.items()}
        super().__init__(normalized)
        if values_tuple is not None:
            self._values = tuple(_normalize_val(v) for v in values_tuple)
        else:
            self._values = tuple(normalized.values())

    def __getitem__(self, key: Any) -> Any:
        if isinstance(key, int):
            return self._values[key]
        return super().__getitem__(key)


class MySQLCursorWrapper:
    def __init__(self, cursor: Any):
        self._cursor = cursor

    def fetchone(self) -> DatabaseRow | None:
        row = self._cursor.fetchone()
        if row is None:
            return None
        col_names = [d[0] for d in self._cursor.description]
        return DatabaseRow(dict(zip(col_names, row)), tuple(row))

    def fetchall(self) -> list[DatabaseRow]:
        rows = self._cursor.fetchall()
        if not rows:
            return []
        col_names = [d[0] for d in self._cursor.description]
        return [DatabaseRow(dict(zip(col_names, r)), tuple(r)) for r in rows]

    def __iter__(self) -> Iterator[DatabaseRow]:
        return iter(self.fetchall())


class MySQLConnectionWrapper:
    def __init__(self, conn: Any):
        self._conn = conn

    def _adapt_sql(self, sql: str) -> str:
        # Safely replace ? placeholder with %s only outside quoted string literals
        pattern = r"('(?:''|[^'])*')|(\"(?:\"\"|[^\"])*\")|(\?)"
        sql = re.sub(pattern, lambda m: "%s" if m.group(3) else m.group(0), sql)
        # Handle SQLite upsert syntax by converting to MySQL ON DUPLICATE KEY UPDATE
        if "ON CONFLICT" in sql:
            sql = re.sub(
                r"ON\s+CONFLICT\s*\([^)]+\)\s+DO\s+UPDATE\s+SET\s+rating\s*=\s*excluded\.rating,\s*percentage\s*=\s*excluded\.percentage,\s*assessment_id\s*=\s*excluded\.assessment_id,\s*updated_at\s*=\s*CURRENT_TIMESTAMP",
                "ON DUPLICATE KEY UPDATE rating = VALUES(rating), percentage = VALUES(percentage), assessment_id = VALUES(assessment_id), updated_at = CURRENT_TIMESTAMP",
                sql,
                flags=re.IGNORECASE,
            )
        return sql

    def execute(self, sql: str, params: Sequence[Any] | None = None) -> MySQLCursorWrapper:
        sql = self._adapt_sql(sql)
        cur = self._conn.cursor()
        cur.execute(sql, params or ())
        return MySQLCursorWrapper(cur)

    def executemany(self, sql: str, seq_of_params: Sequence[Sequence[Any]]) -> MySQLCursorWrapper:
        sql = self._adapt_sql(sql)
        cur = self._conn.cursor()
        cur.executemany(sql, seq_of_params)
        return MySQLCursorWrapper(cur)

    def commit(self) -> None:
        self._conn.commit()

    def rollback(self) -> None:
        self._conn.rollback()

    def close(self) -> None:
        if self._conn:
            self._conn.close()

    def __enter__(self) -> MySQLConnectionWrapper:
        return self

    def __exit__(self, exc_type: Any, exc_val: Any, exc_tb: Any) -> None:
        if exc_type is not None:
            self._conn.rollback()
        else:
            self._conn.commit()


class MySQLConnectionPool:
    """Thread-safe connection pool for PyMySQL connections."""

    def __init__(self, config: dict[str, Any], max_connections: int = 10, timeout: float = 30.0):
        self._config = config
        self._max_connections = max_connections
        self._timeout = timeout
        self._pool: queue.Queue[Any] = queue.Queue(maxsize=max_connections)
        self._created = 0
        self._lock = threading.Lock()

    def get_connection(self) -> Any:
        import pymysql
        while not self._pool.empty():
            try:
                conn = self._pool.get_nowait()
                try:
                    conn.ping(reconnect=True)
                    return conn
                except Exception:
                    try:
                        conn.close()
                    except Exception:
                        pass
                    with self._lock:
                        self._created -= 1
            except queue.Empty:
                break

        with self._lock:
            if self._created < self._max_connections:
                conn = pymysql.connect(**self._config)
                self._created += 1
                return conn

        try:
            conn = self._pool.get(block=True, timeout=self._timeout)
            try:
                conn.ping(reconnect=True)
                return conn
            except Exception:
                try:
                    conn.close()
                except Exception:
                    pass
                with self._lock:
                    self._created -= 1
                conn = pymysql.connect(**self._config)
                with self._lock:
                    self._created += 1
                return conn
        except queue.Empty:
            raise TimeoutError("MySQL connection pool exhausted")

    def return_connection(self, conn: Any) -> None:
        try:
            conn.rollback()
        except Exception:
            pass
        try:
            self._pool.put_nowait(conn)
        except queue.Full:
            try:
                conn.close()
            except Exception:
                pass
            with self._lock:
                self._created -= 1

    def close_all(self) -> None:
        while not self._pool.empty():
            try:
                conn = self._pool.get_nowait()
                conn.close()
            except Exception:
                pass
        with self._lock:
            self._created = 0



def camelize(data: dict[str, object]) -> dict[str, object]:
    """Convert snake_case keys to camelCase for the JSON API.

    Applied to every serialised response so the browser never has to deal
    with a mix of ``overall_percentage`` and ``overallPercentage``.
    """
    result: dict[str, object] = {}
    for key, value in data.items():
        head, *rest = key.split("_")
        result[head + "".join(word.title() for word in rest)] = value
    return result


@dataclass(frozen=True, slots=True)
class Employee:
    id: str
    employee_number: str
    full_name: str
    email: str | None
    department: str
    position_id: str
    position_title: str
    supervisor: str | None
    join_date: str | None
    years_of_experience: int | None
    is_active: int = 1

    def to_dict(self) -> dict[str, object]:
        return camelize(asdict(self))


@dataclass(frozen=True, slots=True)
class Competency:
    id: str
    code: str
    name: str
    category: str
    description: str | None
    sort_order: int

    def to_dict(self) -> dict[str, object]:
        return camelize(asdict(self))


@dataclass(frozen=True, slots=True)
class Assessment:
    id: str
    employee_id: str
    cycle_name: str
    assessment_date: str
    assessor_name: str
    total_rating: int
    max_possible_rating: int
    overall_percentage: float
    remarks: str | None

    def to_dict(self) -> dict[str, object]:
        return camelize(asdict(self))


@dataclass(frozen=True, slots=True)
class TrainingRecord:
    id: str
    employee_id: str
    title: str
    provider: str | None
    completion_date: str
    status: str
    reassessment_cycle: str | None

    def to_dict(self) -> dict[str, object]:
        return camelize(asdict(self))


@dataclass(frozen=True, slots=True)
class TrainingCourse:
    id: str
    course_code: str
    title: str
    competency_id: str | None
    department: str | None
    provider: str | None
    duration_hours: int = 8
    is_active: int = 1
    competency_name: str | None = None

    def to_dict(self) -> dict[str, object]:
        return camelize(asdict(self))


@dataclass(frozen=True, slots=True)
class OnePointLesson:
    id: str
    opl_number: str
    title: str
    opl_type: str
    competency_id: str | None
    department: str | None
    equipment_name: str | None
    author_name: str | None
    summary_points: str
    safety_precautions: str | None = None
    icon: str = "📋"
    is_active: int = 1
    created_at: str | None = None
    competency_name: str | None = None

    def to_dict(self) -> dict[str, object]:
        return camelize(asdict(self))


@dataclass(slots=True)
class EmployeeProfile:
    """Everything the employee dashboard needs, precomputed."""

    employee: Employee
    scores: list[CompetencyScore]
    gaps: list[GapResult]
    overall: OverallResult
    assessments: list[Assessment]
    training: list[TrainingRecord]

    @property
    def action_items(self) -> list[GapResult]:
        return [gap for gap in self.gaps if gap.is_actionable]

    def to_dict(self) -> dict[str, object]:
        return {
            "employee": self.employee.to_dict(),
            "overall": {
                "percentage": self.overall.percentage,
                "totalRating": self.overall.total_rating,
                "maxPossibleRating": self.overall.max_possible_rating,
                "assessedCount": self.overall.assessed_count,
                "unassessedCount": self.overall.unassessed_count,
                "coveragePercentage": round(self.overall.coverage_percentage, 2),
                "isComplete": self.overall.is_complete,
            },
            "scores": [
                {
                    "competencyId": score.competency_id,
                    "competencyName": score.competency_name,
                    "category": score.category,
                    "requiredScore": score.required_score,
                    "ratingScore": score.rating_score,
                    "currentPercentage": score.current_percentage,
                    "requiredPercentage": score.required_percentage,
                    "shortfall": score.shortfall,
                }
                for score in self.scores
            ],
            "gaps": [gap.to_dict() for gap in self.gaps],
            "assessments": [camelize(asdict(a)) for a in self.assessments],
            "training": [camelize(asdict(t)) for t in self.training],
        }


# Canonical maintenance divisions for Hume Cement Sdn Bhd (Gopeng Plant)
#: Company department list with the short code used in employee numbers.
COMPANY_DEPARTMENT_CODES: dict[str, str] = {
    "SITE SERVICE": "SSV",
    "ELECTRICAL": "ELE",
    "PRODUCTION PLANT SERVICES": "PPS",
    "MECHANICAL METHOD": "MME",
    "PRODUCTION CEMENT MILL": "PCM",
    "MECHANICAL EXECUTION": "MEX",
    "IT": "IT",
    "PRODUCTION PYRO": "PPY",
    "HUMAN RESOURCES": "HR",
    "LOGISTICS": "LOG",
    "HEALTH SAFETY ENVIRONMENT": "HSE",
    "QUALITY ASSURANCE / CONTROL": "QAC",
    "PRODUCTION PACKING PLANT": "PPP",
    "STORE": "STO",
    "PROCESS": "PRC",
    "PROJECT": "PRJ",
    "QUARRY": "QRY",
    "FINANCE": "FIN",
    "HOM": "HOM",
    "PROCUREMENT": "PCR",
    "AUTOMATION": "AUT",
    "ADMIN": "ADM",
    "PRODUCTION": "PRD",
    "MGMT SYSTEM": "MGS",
    "PROJECT WHR": "WHR",
    "SALES": "SAL",
}

#: Departments offered in Plant Setup on a fresh install.
GOPENG_PLANT_DEPARTMENTS: list[str] = list(COMPANY_DEPARTMENT_CODES)


class Repository:
    """Data-access facade over MySQL or SQLite database."""

    def __init__(
        self,
        db_path: Path | str = DB_PATH,
        engine: str | None = None,
        mysql_config: dict[str, Any] | None = None,
    ) -> None:
        self.engine = (engine or DB_ENGINE).lower()
        self.db_path = Path(db_path)
        self.mysql_config = mysql_config or {
            "host": MYSQL_HOST,
            "port": MYSQL_PORT,
            "user": MYSQL_USER,
            "password": MYSQL_PASSWORD,
            "database": MYSQL_DATABASE,
            "charset": "utf8mb4",
            "autocommit": False,
        }
        self._mysql_pool: MySQLConnectionPool | None = None

    def _get_mysql_pool(self) -> MySQLConnectionPool:
        if self._mysql_pool is None:
            self._mysql_pool = MySQLConnectionPool(self.mysql_config)
        return self._mysql_pool

    @contextmanager
    def connect(self) -> Iterator[Any]:
        if self.engine == "mysql":
            pool = self._get_mysql_pool()
            raw_conn = pool.get_connection()
            wrapped = MySQLConnectionWrapper(raw_conn)
            try:
                yield wrapped
            finally:
                pool.return_connection(raw_conn)
        else:
            conn = sqlite3.connect(self.db_path, timeout=10.0)
            conn.row_factory = sqlite3.Row
            conn.execute("PRAGMA foreign_keys = ON")
            conn.execute("PRAGMA journal_mode = WAL")
            conn.execute("PRAGMA busy_timeout = 5000")
            try:
                yield conn
            finally:
                conn.close()

    def get_database_stats(self) -> dict[str, object]:
        with self.connect() as conn:
            emp_count = conn.execute("SELECT count(*) FROM employees").fetchone()[0]
            comp_count = conn.execute("SELECT count(*) FROM competencies").fetchone()[0]
            pos_count = conn.execute("SELECT count(*) FROM positions").fetchone()[0]
            req_count = conn.execute("SELECT count(*) FROM position_requirements").fetchone()[0]
            assess_count = conn.execute("SELECT count(*) FROM assessments").fetchone()[0]

            if self.engine == "mysql":
                tables_sql = "SELECT count(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
                tables_count = conn.execute(tables_sql).fetchone()[0]
                db_name = self.mysql_config.get("database", "tpm_matrix")
                host = self.mysql_config.get("host", "127.0.0.1")
                port = self.mysql_config.get("port", 3306)
                location = f"{host}:{port} ({db_name})"
                filename = f"MySQL: {db_name}"
                size_formatted = "Managed on Server"
            else:
                tables_sql = "SELECT count(*) FROM sqlite_master WHERE type='table'"
                tables_count = conn.execute(tables_sql).fetchone()[0]
                location = str(self.db_path)
                filename = self.db_path.name
                db_size = self.db_path.stat().st_size if self.db_path.exists() else 0
                if db_size > 1024 * 1024:
                    size_formatted = f"{db_size / (1024 * 1024):.2f} MB"
                else:
                    size_formatted = f"{db_size / 1024:.1f} KB"

        return {
            "engine": self.engine,
            "engine_display": "MySQL 8.0" if self.engine == "mysql" else "SQLite 3",
            "path": location,
            "filename": filename,
            "size_formatted": size_formatted,
            "tables_count": tables_count,
            "employees_count": emp_count,
            "competencies_count": comp_count,
            "positions_count": pos_count,
            "requirements_count": req_count,
            "assessments_count": assess_count,
        }


    # -- reference data -------------------------------------------------

    def list_competencies(self, active_only: bool = True) -> list[Competency]:
        sql = "SELECT * FROM competencies"
        if active_only:
            sql += " WHERE is_active = 1"
        sql += " ORDER BY sort_order, id"
        with self.connect() as conn:
            return [Competency(**_row_to_competency(r)) for r in conn.execute(sql)]

    def list_employees(self, department: str | None = None) -> list[Employee]:
        sql = """
            SELECT e.*, p.title AS position_title
            FROM employees e
            JOIN positions p ON p.id = e.position_id
            WHERE e.is_active = 1
        """
        params: list[object] = []
        if department:
            sql += " AND e.department = ?"
            params.append(department)
        sql += " ORDER BY e.employee_number"
        with self.connect() as conn:
            return [_row_to_employee(r) for r in conn.execute(sql, params)]

    def get_employee(self, employee_id: str) -> Employee | None:
        with self.connect() as conn:
            row = conn.execute(
                """
                SELECT e.*, p.title AS position_title
                FROM employees e JOIN positions p ON p.id = e.position_id
                WHERE e.id = ?
                """,
                (employee_id,),
            ).fetchone()
        return _row_to_employee(row) if row else None

    def list_positions(self) -> list[dict[str, object]]:
        with self.connect() as conn:
            return [dict(r) for r in conn.execute("SELECT * FROM positions ORDER BY id")]

    def get_position_requirements(self, position_id: str) -> dict[str, int]:
        with self.connect() as conn:
            return {
                r["competency_id"]: r["required_rating"]
                for r in conn.execute(
                    "SELECT competency_id, required_rating FROM position_requirements WHERE position_id = ?",
                    (position_id,),
                )
            }

    def ensure_exclusion_tables(self) -> None:
        with self.connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS employee_excluded_competencies (
                    employee_id    VARCHAR(64) NOT NULL,
                    competency_id  VARCHAR(64) NOT NULL,
                    created_at     TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (employee_id, competency_id)
                )
                """
            )
            conn.commit()

    def list_departments(self) -> list[str]:
        with self.connect() as conn:
            return [
                r[0]
                for r in conn.execute(
                    "SELECT DISTINCT department FROM employees WHERE is_active = 1 AND department IS NOT NULL AND department != '' ORDER BY department"
                )
                if r[0]
            ]

    def list_configured_departments(self) -> list[str]:
        """Return distinct departments currently configured with active personnel."""
        return self.list_departments()

    def list_plant_departments(self) -> list[str]:
        """Names of every active department set up in Plant Setup."""
        self.ensure_setup_tables()
        with self.connect() as conn:
            return [r[0] for r in conn.execute("SELECT name FROM departments WHERE is_active = 1 ORDER BY name")]

    def list_all_employees(self, department: str | None = None) -> list[Employee]:
        """List all employees in the database, including active and inactive."""
        sql = """
            SELECT e.*, p.title AS position_title
            FROM employees e
            JOIN positions p ON p.id = e.position_id
        """
        params: list[object] = []
        if department:
            sql += " WHERE e.department = ?"
            params.append(department)
        sql += " ORDER BY e.employee_number"
        with self.connect() as conn:
            return [_row_to_employee(r) for r in conn.execute(sql, params)]

    def ensure_plant_positions(self) -> None:
        """Ensure canonical positions exist for all Gopeng plant departments."""
        plant_positions = [
            ("pos-1", "Senior Mechanical Technician - Crusher", "Crusher Maintenance"),
            ("pos-2", "Mechanical Maintenance Technician", "Crusher Maintenance"),
            ("pos-3", "Crusher Operator & Inspector", "Operations & TPM"),
            ("pos-4", "Electrical & Automation Specialist", "Crusher Maintenance"),
            ("pos-raw-1", "Mechanical Technician - Raw Mill & Pyro", "Raw Mill & Pyro-Processing Maintenance"),
            ("pos-coa-1", "Mechanical Technician - Coal Mill", "Coal Mill Maintenance"),
            ("pos-cem-1", "Grinding Mill Mechanical Technician", "Cement Mill & Grinding Maintenance"),
            ("pos-pac-1", "Packing Plant Maintenance Technician", "Packing Plant & Logistics Maintenance"),
            ("pos-ele-1", "Electrical & Instrumentation Specialist", "Electrical & Instrumentation (E&I)"),
            ("pos-rel-1", "Condition Monitoring & Reliability Specialist", "Central Reliability & Condition Monitoring"),
            ("pos-tpm-1", "Autonomous Maintenance (TPM) Facilitator", "Operations & Autonomous Maintenance (TPM)"),
        ]
        with self.connect() as conn:
            for pid, title, dept in plant_positions:
                existing = conn.execute("SELECT id FROM positions WHERE id = ?", (pid,)).fetchone()
                if not existing:
                    conn.execute(
                        "INSERT INTO positions (id, title, department) VALUES (?, ?, ?)",
                        (pid, title, dept),
                    )
                    # Copy 23 standard position requirements from pos-2
                    requirements = conn.execute(
                        "SELECT competency_id, required_rating FROM position_requirements WHERE position_id = 'pos-2'"
                    ).fetchall()
                    for comp_id, req_rating in requirements:
                        conn.execute(
                            "INSERT OR IGNORE INTO position_requirements (position_id, competency_id, required_rating) VALUES (?, ?, ?)",
                            (pid, comp_id, req_rating),
                        )
            conn.commit()

    def configure_employee(self, emp_data: dict[str, Any]) -> str:
        """Upsert employee setup sourced from LDAP directory."""
        wanted_position = emp_data.get("position_id") or "pos-2"
        with self.connect() as conn:
            position_exists = conn.execute("SELECT id FROM positions WHERE id = ?", (wanted_position,)).fetchone()
        if not position_exists:
            self.ensure_plant_positions()
        emp_id = emp_data.get("id") or f"emp-{emp_data.get('sAMAccountName', emp_data.get('employee_number', 'new')).lower().replace('/', '-')}"
        dept = emp_data.get("department") or "Crusher Maintenance"
        pos_id = emp_data.get("position_id") or "pos-2"
        supervisor = emp_data.get("supervisor") or "Abdul Aziz Bin Abdullah (aziz)"
        years = int(emp_data.get("years_of_experience") or 3)
        raw_active = emp_data.get("is_active", True)
        is_active = 1 if raw_active in (True, 1, "1", "true", "on", "yes") else 0
        full_name = emp_data.get("full_name") or emp_data.get("displayName") or emp_data.get("sAMAccountName", "Unknown")
        email = emp_data.get("email") or emp_data.get("mail")
        emp_num = emp_data.get("employee_number") or emp_data.get("employeeNumber") or f"EMP/{emp_id.upper()[:7]}"

        with self.connect() as conn:
            existing = conn.execute(
                "SELECT id FROM employees WHERE id = ? OR employee_number = ? OR (email = ? AND email IS NOT NULL)",
                (emp_id, emp_num, email),
            ).fetchone()

            if existing:
                real_id = existing[0]
                conn.execute(
                    """
                    UPDATE employees
                    SET department = ?,
                        position_id = ?,
                        supervisor = ?,
                        years_of_experience = ?,
                        is_active = ?,
                        full_name = ?,
                        email = ?
                    WHERE id = ?
                    """,
                    (dept, pos_id, supervisor, years, is_active, full_name, email, real_id),
                )
                conn.commit()
                return real_id
            else:
                conn.execute(
                    """
                    INSERT INTO employees (id, employee_number, full_name, email, department, position_id, supervisor, years_of_experience, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    """,
                    (emp_id, emp_num, full_name, email, dept, pos_id, supervisor, years, is_active),
                )
                conn.commit()
                return emp_id

    def toggle_employee_active(self, employee_id: str, is_active: bool) -> None:
        """Enable or disable an employee in the TPM Competency Matrix."""
        with self.connect() as conn:
            conn.execute(
                "UPDATE employees SET is_active = ? WHERE id = ?",
                (1 if is_active else 0, employee_id),
            )
            conn.commit()

    # -- matrix ---------------------------------------------------------

    def build_matrix(
        self, employee_id: str, conn: Any = None
    ) -> tuple[list[CompetencyScore], OverallResult, list[GapResult]]:
        """Assemble the full requirement-vs-rating matrix for one employee.

        The axis set is the union of every competency carrying a requirement
        for the employee's position, plus any competency the employee has
        actually been assessed on. That way a newly introduced competency
        shows up as UNASSESSED instead of silently vanishing.
        """
        if conn is not None:
            return self._build_matrix_with(employee_id, conn)
        with self.connect() as owned:
            return self._build_matrix_with(employee_id, owned)

    def _build_matrix_with(
        self, employee_id: str, conn: Any
    ) -> tuple[list[CompetencyScore], OverallResult, list[GapResult]]:

        employee = conn.execute(
            """
            SELECT e.*, p.title AS position_title
            FROM employees e JOIN positions p ON p.id = e.position_id
            WHERE e.id = ?
            """,
            (employee_id,),
        ).fetchone()
        if employee is None:
            raise LookupError(f"employee {employee_id!r} not found")

        requirements = {
            r["competency_id"]: r["required_rating"]
            for r in conn.execute(
                "SELECT competency_id, required_rating FROM position_requirements WHERE position_id = ?",
                (employee["position_id"],),
            )
        }
        ratings = {
            r["competency_id"]: r["rating"]
            for r in conn.execute(
                "SELECT competency_id, rating FROM employee_current_scores WHERE employee_id = ?",
                (employee_id,),
            )
        }

        competencies = {
            r["id"]: r
            for r in conn.execute("SELECT * FROM competencies WHERE is_active = 1")
        }

        # Deterministic axis order: sort_order, then id. The union keeps a
        # competency visible if it is either required or already assessed,
        # excluding competencies explicitly removed for this employee.
        excluded_ids: set[str] = set()
        try:
            excluded_ids = {
                r[0]
                for r in conn.execute(
                    "SELECT competency_id FROM employee_excluded_competencies WHERE employee_id = ?",
                    (employee_id,),
                )
            }
        except Exception:
            pass

        axis_ids = (set(requirements) | set(ratings)) - excluded_ids
        ordered = sorted(axis_ids, key=lambda cid: (competencies[cid]["sort_order"], cid))

        scores: list[CompetencyScore] = []
        for competency_id in ordered:
            meta = competencies[competency_id]
            scores.append(
                CompetencyScore(
                    competency_id=competency_id,
                    competency_name=meta["name"],
                    category=meta["category"],
                    # No requirement for this position => 0, so it never
                    # registers as a gap.
                    required_score=requirements.get(competency_id, 0),
                    rating_score=ratings.get(competency_id),
                )
            )

        overall = calculate_overall(
            [s.rating_score for s in scores],
            required_only=[s.required_score > 0 for s in scores],
        )
        return scores, overall, analyse_gaps(scores)

    def get_profile(self, employee_id: str) -> EmployeeProfile:
        with self.connect() as conn:
            row = conn.execute(
                """
                SELECT e.*, p.title AS position_title
                FROM employees e JOIN positions p ON p.id = e.position_id
                WHERE e.id = ?
                """,
                (employee_id,),
            ).fetchone()
            if row is None:
                raise LookupError(f"employee {employee_id!r} not found")

            scores, overall, gaps = self._build_matrix_with(employee_id, conn)

            assessments = [
                Assessment(**dict(r))
                for r in conn.execute(
                    """
                    SELECT id, employee_id, cycle_name, assessment_date, assessor_name,
                           total_rating, max_possible_rating, overall_percentage, remarks
                    FROM assessments WHERE employee_id = ?
                    ORDER BY assessment_date DESC
                    """,
                    (employee_id,),
                )
            ]

            training = [
                TrainingRecord(**dict(r))
                for r in conn.execute(
                    """
                    SELECT id, employee_id, title, provider, completion_date,
                           status, reassessment_cycle
                    FROM training_records WHERE employee_id = ?
                    ORDER BY completion_date DESC
                    """,
                    (employee_id,),
                )
            ]

        return EmployeeProfile(
            employee=_row_to_employee(row),
            scores=scores,
            gaps=gaps,
            overall=overall,
            assessments=assessments,
            training=training,
        )

    # -- writes ---------------------------------------------------------

    def record_assessment(
        self,
        *,
        employee_id: str,
        assessor_name: str,
        cycle_name: str,
        assessment_date: str | None,
        ratings: dict[str, int],
        remarks: str | None = None,
    ) -> Assessment:
        """Persist an assessment and refresh the employee's current scores.

        Writes assessment + assessment_scores + employee_current_scores in a
        single transaction, recomputing the denormalised totals from the
        scores actually supplied so they can never drift.
        """
        from .scoring import validate_rating

        if not ratings:
            raise ValueError("an assessment must contain at least one competency rating")
        for competency_id, rating in ratings.items():
            validate_rating(rating)

        assessment_date = assessment_date or dt.date.today().isoformat()

        with self.connect() as conn:
            if conn.execute("SELECT 1 FROM employees WHERE id = ?", (employee_id,)).fetchone() is None:
                raise LookupError(f"employee {employee_id!r} not found")

            known = {
                r[0] for r in conn.execute("SELECT id FROM competencies WHERE is_active = 1")
            }
            unknown = set(ratings) - known
            if unknown:
                raise ValueError(f"unknown or inactive competencies: {sorted(unknown)}")

            total = sum(ratings.values())
            maximum = len(ratings) * 5
            percentage = round(total / maximum * 100, 2) if maximum else 0.0
            assessment_id = f"ass-{uuid.uuid4().hex[:12]}"

            with conn:
                conn.execute(
                    """
                    INSERT INTO assessments
                        (id, employee_id, cycle_name, assessment_date, assessor_name,
                         total_rating, max_possible_rating, overall_percentage, remarks)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    """,
                    (
                        assessment_id,
                        employee_id,
                        cycle_name,
                        assessment_date,
                        assessor_name,
                        total,
                        maximum,
                        percentage,
                        remarks,
                    ),
                )
                conn.executemany(
                    """
                    INSERT INTO assessment_scores (assessment_id, competency_id, rating, percentage)
                    VALUES (?, ?, ?, ?)
                    """,
                    [
                        (assessment_id, cid, rating, rating_to_percentage(rating))
                        for cid, rating in ratings.items()
                    ],
                )
                conn.executemany(
                    """
                    INSERT INTO employee_current_scores
                        (employee_id, competency_id, rating, percentage, assessment_id, updated_at)
                    VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                    ON CONFLICT(employee_id, competency_id) DO UPDATE SET
                        rating = excluded.rating,
                        percentage = excluded.percentage,
                        assessment_id = excluded.assessment_id,
                        updated_at = CURRENT_TIMESTAMP
                    """,
                    [
                        (employee_id, cid, rating, rating_to_percentage(rating), assessment_id)
                        for cid, rating in ratings.items()
                    ],
                )

        return self.get_assessment(assessment_id)

    def get_assessment(self, assessment_id: str) -> Assessment:
        with self.connect() as conn:
            row = conn.execute(
                """
                SELECT id, employee_id, cycle_name, assessment_date, assessor_name,
                       total_rating, max_possible_rating, overall_percentage, remarks
                FROM assessments WHERE id = ?
                """,
                (assessment_id,),
            ).fetchone()
        if row is None:
            raise LookupError(f"assessment {assessment_id!r} not found")
        return Assessment(**dict(row))

    def get_assessment_scores(self, assessment_id: str) -> list[dict[str, object]]:
        with self.connect() as conn:
            return [
                dict(r)
                for r in conn.execute(
                    """
                    SELECT s.competency_id, c.code, c.name, c.category,
                           s.rating, s.percentage
                    FROM assessment_scores s
                    JOIN competencies c ON c.id = s.competency_id
                    WHERE s.assessment_id = ?
                    ORDER BY c.sort_order
                    """,
                    (assessment_id,),
                )
            ]

    # -- reporting aggregates -------------------------------------------

    def department_summary(self, department: str) -> DepartmentSummary:
        employees = self.list_employees(department=department)
        overalls: list[OverallResult] = []
        all_gaps: list[GapResult] = []
        for employee in employees:
            _, overall, gaps = self.build_matrix(employee.id)
            overalls.append(overall)
            all_gaps.extend(gaps)
        return summarise_department(department, overalls, all_gaps)

    def training_needs(self, department: str | None = None) -> list[dict[str, object]]:
        """One row per employee/competency gap, most urgent first."""
        rows: list[dict[str, object]] = []
        for employee in self.list_employees(department=department):
            _, _, gaps = self.build_matrix(employee.id)
            for gap in gaps:
                if not gap.is_actionable:
                    continue
                rows.append(
                    {
                        "employeeId": employee.id,
                        "employeeNumber": employee.employee_number,
                        "employeeName": employee.full_name,
                        "department": employee.department,
                        "positionTitle": employee.position_title,
                        "supervisor": employee.supervisor,
                        **gap.to_dict(),
                    }
                )
        rows.sort(key=lambda r: (str(r["priority"]), -int(r["shortfall"])))
        return rows

    def progress_history(self, employee_id: str) -> list[dict[str, object]]:
        """Overall % per assessment over time, for the progress report.

        Note: the two assessments already in the database predate the app and
        have no assessment_scores rows, so this can only chart the overall
        percentage for them - not per-competency movement.
        """
        with self.connect() as conn:
            rows = list(
                conn.execute(
                    """
                    SELECT id, cycle_name, assessment_date, assessor_name, total_rating,
                           max_possible_rating, overall_percentage,
                           (SELECT COUNT(*) FROM assessment_scores s
                             WHERE s.assessment_id = assessments.id) AS detail_rows
                    FROM assessments WHERE employee_id = ?
                    ORDER BY assessment_date
                    """,
                    (employee_id,),
                )
            )
        history: list[dict[str, object]] = []
        previous: float | None = None
        for index, row in enumerate(rows):
            percentage = float(row["overall_percentage"])
            history.append(
                {
                    "assessmentId": row["id"],
                    "cycleName": row["cycle_name"],
                    "assessmentDate": row["assessment_date"],
                    "assessorName": row["assessor_name"],
                    "totalRating": row["total_rating"],
                    "maxPossibleRating": row["max_possible_rating"],
                    "overallPercentage": percentage,
                    "deltaPercentage": None if previous is None else round(percentage - previous, 2),
                    "hasPerCompetencyDetail": row["detail_rows"] > 0,
                    "isFirst": index == 0,
                }
            )
            previous = percentage
        return history

    # -- training setup & management ------------------------------------

    # -- plant setup: departments, job positions, people -------------------

    def ensure_setup_tables(self) -> None:
        """Create the departments table and fill it once from existing data."""
        with self.connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS departments (
                    id          VARCHAR(64) PRIMARY KEY,
                    name        VARCHAR(190) NOT NULL UNIQUE,
                    code        VARCHAR(12),
                    head        VARCHAR(190),
                    is_active   INTEGER NOT NULL DEFAULT 1,
                    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )
                """
            )
            if not conn.execute("SELECT COUNT(*) FROM departments").fetchone()[0]:
                names: list[str] = []
                for sql in (
                    "SELECT DISTINCT department FROM employees WHERE department IS NOT NULL AND department != ''",
                    "SELECT DISTINCT department FROM positions WHERE department IS NOT NULL AND department != ''",
                ):
                    names.extend(r[0] for r in conn.execute(sql))
                names.extend(GOPENG_PLANT_DEPARTMENTS)
                used_ids: set[str] = set()
                for name in dict.fromkeys(n.strip() for n in names if n and n.strip()):
                    dept_id = _unique_id("dept", name, used_ids)
                    conn.execute(
                        "INSERT INTO departments (id, name, code, is_active) VALUES (?, ?, ?, 1)",
                        (dept_id, name, _department_code(name)),
                    )
            conn.commit()

    def list_department_records(self) -> list[dict[str, Any]]:
        """Every department with how many people and job positions it holds."""
        self.ensure_setup_tables()
        with self.connect() as conn:
            departments = [
                {"id": r[0], "name": r[1], "code": r[2] or "", "head": r[3] or "", "is_active": int(r[4] or 0)}
                for r in conn.execute("SELECT id, name, code, head, is_active FROM departments ORDER BY is_active DESC, name")
            ]
            people = {
                r[0]: r[1]
                for r in conn.execute("SELECT department, COUNT(*) FROM employees WHERE is_active = 1 GROUP BY department")
            }
            positions = {r[0]: r[1] for r in conn.execute("SELECT department, COUNT(*) FROM positions GROUP BY department")}
        for dept in departments:
            dept["people_count"] = int(people.get(dept["name"], 0))
            dept["position_count"] = int(positions.get(dept["name"], 0))
        return departments

    def save_department(self, dept_id: str | None, name: str, code: str = "", head: str = "") -> str:
        """Add a department, or rename/update one. Renaming follows through to people and positions."""
        self.ensure_setup_tables()
        name = " ".join((name or "").split())
        code = (code or "").strip().upper()[:12] or _department_code(name)
        head = (head or "").strip()
        if not name:
            raise ValueError("Please enter a department name.")
        with self.connect() as conn:
            rows = [(r[0], r[1]) for r in conn.execute("SELECT id, name FROM departments")]
            for other_id, other_name in rows:
                if other_name.lower() == name.lower() and other_id != dept_id:
                    raise ValueError(f"A department called '{other_name}' already exists.")
            current = next((r for r in rows if r[0] == dept_id), None) if dept_id else None
            if current:
                old_name = current[1]
                conn.execute("UPDATE departments SET name = ?, code = ?, head = ? WHERE id = ?", (name, code, head, dept_id))
                if old_name != name:
                    conn.execute("UPDATE employees SET department = ? WHERE department = ?", (name, old_name))
                    conn.execute("UPDATE positions SET department = ? WHERE department = ?", (name, old_name))
                    for table in ("training_courses", "opl_lessons"):
                        try:
                            conn.execute(f"UPDATE {table} SET department = ? WHERE department = ?", (name, old_name))
                        except Exception:
                            pass  # optional table not created yet
                conn.commit()
                return str(dept_id)
            new_id = _unique_id("dept", name, {r[0] for r in rows})
            conn.execute(
                "INSERT INTO departments (id, name, code, head, is_active) VALUES (?, ?, ?, ?, 1)",
                (new_id, name, code, head),
            )
            conn.commit()
            return new_id

    def set_department_active(self, dept_id: str, active: bool) -> None:
        self.ensure_setup_tables()
        with self.connect() as conn:
            row = conn.execute("SELECT name FROM departments WHERE id = ?", (dept_id,)).fetchone()
            if not row:
                raise ValueError("That department no longer exists.")
            if not active:
                people = conn.execute(
                    "SELECT COUNT(*) FROM employees WHERE department = ? AND is_active = 1", (row[0],)
                ).fetchone()[0]
                if people:
                    raise ValueError(
                        f"'{row[0]}' still has {people} active "
                        f"{'person' if people == 1 else 'people'}. Move them to another department first."
                    )
            conn.execute("UPDATE departments SET is_active = ? WHERE id = ?", (1 if active else 0, dept_id))
            conn.commit()

    def list_position_records(self) -> list[dict[str, Any]]:
        """Every job position with its head-count and how many skills have a required level."""
        with self.connect() as conn:
            positions = [
                {"id": r[0], "title": r[1], "department": r[2] or ""}
                for r in conn.execute("SELECT id, title, department FROM positions ORDER BY department, title")
            ]
            people = {r[0]: r[1] for r in conn.execute("SELECT position_id, COUNT(*) FROM employees WHERE is_active = 1 GROUP BY position_id")}
            everyone = {r[0]: r[1] for r in conn.execute("SELECT position_id, COUNT(*) FROM employees GROUP BY position_id")}
            required = {r[0]: r[1] for r in conn.execute("SELECT position_id, COUNT(*) FROM position_requirements GROUP BY position_id")}
        for pos in positions:
            pos["people_count"] = int(people.get(pos["id"], 0))
            pos["in_use"] = bool(everyone.get(pos["id"], 0))
            pos["requirement_count"] = int(required.get(pos["id"], 0))
        return positions

    def get_position(self, position_id: str) -> dict[str, Any] | None:
        with self.connect() as conn:
            row = conn.execute("SELECT id, title, department FROM positions WHERE id = ?", (position_id,)).fetchone()
        return {"id": row[0], "title": row[1], "department": row[2] or ""} if row else None

    def save_position(self, position_id: str | None, title: str, department: str, copy_from: str | None = None) -> str:
        """Add a job position (optionally copying required levels from another), or update one."""
        self.ensure_setup_tables()
        title = " ".join((title or "").split())
        department = (department or "").strip()
        if not title:
            raise ValueError("Please enter a job position title.")
        with self.connect() as conn:
            if not conn.execute("SELECT id FROM departments WHERE name = ?", (department,)).fetchone():
                raise ValueError("Please choose a department from the list.")
            rows = [(r[0], r[1], r[2] or "") for r in conn.execute("SELECT id, title, department FROM positions")]
            for other_id, other_title, other_dept in rows:
                if other_title.lower() == title.lower() and other_dept == department and other_id != position_id:
                    raise ValueError(f"'{other_title}' already exists in {department}.")
            if position_id and any(r[0] == position_id for r in rows):
                conn.execute("UPDATE positions SET title = ?, department = ? WHERE id = ?", (title, department, position_id))
                conn.commit()
                return position_id
            new_id = _unique_id("pos", title, {r[0] for r in rows})
            conn.execute("INSERT INTO positions (id, title, department) VALUES (?, ?, ?)", (new_id, title, department))
            if copy_from:
                source = conn.execute(
                    "SELECT competency_id, required_rating FROM position_requirements WHERE position_id = ?", (copy_from,)
                ).fetchall()
                for comp_id, level in source:
                    conn.execute(
                        "INSERT INTO position_requirements (position_id, competency_id, required_rating) VALUES (?, ?, ?)",
                        (new_id, comp_id, level),
                    )
            conn.commit()
            return new_id

    def set_position_requirements(self, position_id: str, levels: dict[str, int | None]) -> None:
        """Replace the required level (0-5) per skill. ``None`` means the skill is not required."""
        for comp_id, level in levels.items():
            if level is not None and not 0 <= int(level) <= 5:
                raise ValueError(f"Required level for {comp_id} must be between 0 and 5.")
        with self.connect() as conn:
            if not conn.execute("SELECT id FROM positions WHERE id = ?", (position_id,)).fetchone():
                raise ValueError("That job position no longer exists.")
            known = {r[0] for r in conn.execute("SELECT id FROM competencies")}
            for comp_id, level in levels.items():
                if comp_id not in known:
                    raise ValueError(f"Unknown skill {comp_id!r}.")
                conn.execute(
                    "DELETE FROM position_requirements WHERE position_id = ? AND competency_id = ?", (position_id, comp_id)
                )
                if level is not None:
                    conn.execute(
                        "INSERT INTO position_requirements (position_id, competency_id, required_rating) VALUES (?, ?, ?)",
                        (position_id, comp_id, int(level)),
                    )
            conn.commit()

    def delete_position(self, position_id: str) -> None:
        with self.connect() as conn:
            used = conn.execute("SELECT COUNT(*) FROM employees WHERE position_id = ?", (position_id,)).fetchone()[0]
            if used:
                raise ValueError(
                    f"This job position is assigned to {used} {'person' if used == 1 else 'people'}. "
                    "Move them to another position first."
                )
            conn.execute("DELETE FROM position_requirements WHERE position_id = ?", (position_id,))
            conn.execute("DELETE FROM positions WHERE id = ?", (position_id,))
            conn.commit()

    def suggest_employee_number(self, department: str) -> str:
        """Next free number in the department's series, e.g. EMP/CRU/0106."""
        self.ensure_setup_tables()
        with self.connect() as conn:
            row = conn.execute("SELECT code FROM departments WHERE name = ?", (department,)).fetchone()
            code = (row[0] if row and row[0] else _department_code(department)) or "GEN"
            prefix = f"EMP/{code}/"
            highest = 0
            for (number,) in conn.execute("SELECT employee_number FROM employees WHERE employee_number LIKE ?", (prefix + "%",)):
                tail = str(number)[len(prefix):]
                if tail.isdigit():
                    highest = max(highest, int(tail))
        return f"{prefix}{highest + 1:04d}"

    def list_supervisor_options(self) -> list[str]:
        """Names that can be picked as someone's supervisor."""
        with self.connect() as conn:
            current = [r[0] for r in conn.execute("SELECT DISTINCT supervisor FROM employees WHERE supervisor IS NOT NULL AND supervisor != ''")]
            people = [r[0] for r in conn.execute("SELECT full_name FROM employees WHERE is_active = 1 ORDER BY full_name")]
        covered = " | ".join(current).lower()
        extra = [name for name in people if name.lower() not in covered]
        return sorted(dict.fromkeys([*current, *extra]), key=str.lower)

    def save_person(self, data: dict[str, Any]) -> str:
        """Add a person to the matrix by hand, or update one. No Active Directory account needed."""
        self.ensure_setup_tables()
        person_id = (data.get("id") or "").strip() or None
        full_name = " ".join(str(data.get("full_name") or "").split())
        department = str(data.get("department") or "").strip()
        position_id = str(data.get("position_id") or "").strip()
        email = str(data.get("email") or "").strip().lower() or None
        supervisor = " ".join(str(data.get("supervisor") or "").split()) or None
        join_date = str(data.get("join_date") or "").strip() or None
        employee_number = str(data.get("employee_number") or "").strip().upper()
        raw_active = data.get("is_active", True)
        is_active = 1 if raw_active in (True, 1, "1", "true", "on", "yes") else 0
        try:
            years = int(data.get("years_of_experience") or 0)
        except (TypeError, ValueError):
            raise ValueError("Years of experience must be a whole number.")
        if not full_name:
            raise ValueError("Please enter the person's full name.")
        if not 0 <= years <= 60:
            raise ValueError("Years of experience must be between 0 and 60.")
        if join_date:
            try:
                dt.date.fromisoformat(join_date)
            except ValueError:
                raise ValueError("Date joined is not a valid date.")

        with self.connect() as conn:
            if not conn.execute("SELECT id FROM departments WHERE name = ? AND is_active = 1", (department,)).fetchone():
                raise ValueError("Please choose a department from the list.")
            if not conn.execute("SELECT id FROM positions WHERE id = ?", (position_id,)).fetchone():
                raise ValueError("Please choose a job position from the list.")
        if not employee_number:
            employee_number = self.suggest_employee_number(department)

        with self.connect() as conn:
            clash = conn.execute("SELECT id, full_name FROM employees WHERE employee_number = ?", (employee_number,)).fetchone()
            if clash and clash[0] != person_id:
                raise ValueError(f"Employee number {employee_number} is already used by {clash[1]}.")
            if email:
                clash = conn.execute("SELECT id, full_name FROM employees WHERE email = ?", (email,)).fetchone()
                if clash and clash[0] != person_id:
                    raise ValueError(f"The e-mail {email} is already used by {clash[1]}.")

            if person_id and conn.execute("SELECT id FROM employees WHERE id = ?", (person_id,)).fetchone():
                conn.execute(
                    """
                    UPDATE employees
                    SET employee_number = ?, full_name = ?, email = ?, department = ?, position_id = ?,
                        supervisor = ?, join_date = ?, years_of_experience = ?, is_active = ?
                    WHERE id = ?
                    """,
                    (employee_number, full_name, email, department, position_id, supervisor, join_date, years, is_active, person_id),
                )
                conn.commit()
                return person_id

            existing_ids = {r[0] for r in conn.execute("SELECT id FROM employees")}
            new_id = _unique_id("emp", employee_number.removeprefix("EMP/"), existing_ids)
            conn.execute(
                """
                INSERT INTO employees (id, employee_number, full_name, email, department, position_id,
                                       supervisor, join_date, years_of_experience, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                """,
                (new_id, employee_number, full_name, email, department, position_id, supervisor, join_date, years, is_active),
            )
            conn.commit()
            return new_id

    # -- training exercises ---------------------------------------------------

    def ensure_exercise_tables(self) -> None:
        with self.connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS exercises (
                    id             VARCHAR(64) PRIMARY KEY,
                    title          VARCHAR(190) NOT NULL,
                    competency_id  VARCHAR(64) NOT NULL,
                    kind           VARCHAR(16) NOT NULL,
                    instructions   TEXT,
                    pass_mark      INTEGER NOT NULL DEFAULT 80,
                    created_by     VARCHAR(190),
                    is_active      INTEGER NOT NULL DEFAULT 1,
                    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )
                """
            )
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS exercise_questions (
                    id           VARCHAR(64) PRIMARY KEY,
                    exercise_id  VARCHAR(64) NOT NULL,
                    position     INTEGER NOT NULL,
                    question     TEXT NOT NULL,
                    option_a     TEXT NOT NULL,
                    option_b     TEXT NOT NULL,
                    option_c     TEXT,
                    option_d     TEXT,
                    correct      VARCHAR(1) NOT NULL
                )
                """
            )
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS exercise_assignments (
                    id            VARCHAR(64) PRIMARY KEY,
                    exercise_id   VARCHAR(64) NOT NULL,
                    employee_id   VARCHAR(64) NOT NULL,
                    assigned_by   VARCHAR(190),
                    due_date      VARCHAR(10),
                    status        VARCHAR(16) NOT NULL DEFAULT 'assigned',
                    score         INTEGER,
                    attempts      INTEGER NOT NULL DEFAULT 0,
                    completed_at  VARCHAR(10),
                    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )
                """
            )
            conn.commit()

    def save_exercise(self, data: dict[str, Any], questions: list[dict[str, Any]] | None = None) -> str:
        """Create a training exercise for one skill. ``kind`` is 'read' or 'quiz'."""
        self.ensure_exercise_tables()
        title = " ".join(str(data.get("title") or "").split())
        kind = str(data.get("kind") or "").strip().lower()
        competency_id = str(data.get("competency_id") or "").strip()
        instructions = str(data.get("instructions") or "").strip()
        questions = questions or []
        if not title:
            raise ValueError("Please give the exercise a title.")
        if kind not in ("read", "quiz"):
            raise ValueError("Please choose the type of exercise.")
        try:
            pass_mark = int(data.get("pass_mark") or 80)
        except (TypeError, ValueError):
            raise ValueError("The pass mark must be a number.")
        if not 1 <= pass_mark <= 100:
            raise ValueError("The pass mark must be between 1 and 100.")
        if kind == "read" and not instructions:
            raise ValueError("Please write what the person should read or do.")
        clean: list[tuple[str, str, str, str | None, str | None, str]] = []
        if kind == "quiz":
            for number, q in enumerate(questions, start=1):
                text = str(q.get("question") or "").strip()
                options = {k: str(q.get(k) or "").strip() for k in ("a", "b", "c", "d")}
                correct = str(q.get("correct") or "").strip().lower()
                if not text:
                    raise ValueError(f"Question {number} has no text.")
                if not options["a"] or not options["b"]:
                    raise ValueError(f"Question {number} needs at least answers A and B.")
                if correct not in options or not options[correct]:
                    raise ValueError(f"Question {number}: please mark which answer is correct.")
                clean.append((text, options["a"], options["b"], options["c"] or None, options["d"] or None, correct))
            if not clean:
                raise ValueError("A quiz needs at least one question.")

        with self.connect() as conn:
            if not conn.execute("SELECT id FROM competencies WHERE id = ?", (competency_id,)).fetchone():
                raise ValueError("Please choose the skill this exercise is for.")
            exercise_id = f"ex-{uuid.uuid4().hex[:12]}"
            conn.execute(
                """
                INSERT INTO exercises (id, title, competency_id, kind, instructions, pass_mark, created_by, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                """,
                (exercise_id, title, competency_id, kind, instructions, pass_mark, data.get("created_by")),
            )
            for position, (text, a, b, c, d, correct) in enumerate(clean, start=1):
                conn.execute(
                    """
                    INSERT INTO exercise_questions (id, exercise_id, position, question, option_a, option_b, option_c, option_d, correct)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    """,
                    (f"q-{uuid.uuid4().hex[:12]}", exercise_id, position, text, a, b, c, d, correct),
                )
            conn.commit()
        return exercise_id

    def list_exercises(self, active_only: bool = True) -> list[dict[str, Any]]:
        self.ensure_exercise_tables()
        sql = """
            SELECT x.id, x.title, x.competency_id, c.name, x.kind, x.pass_mark, x.created_by, x.is_active
            FROM exercises x JOIN competencies c ON c.id = x.competency_id
        """
        if active_only:
            sql += " WHERE x.is_active = 1"
        sql += " ORDER BY c.name, x.title"
        with self.connect() as conn:
            rows = [
                {"id": r[0], "title": r[1], "competency_id": r[2], "competency_name": r[3], "kind": r[4],
                 "pass_mark": r[5], "created_by": r[6] or "", "is_active": int(r[7] or 0)}
                for r in conn.execute(sql)
            ]
            questions = {r[0]: r[1] for r in conn.execute("SELECT exercise_id, COUNT(*) FROM exercise_questions GROUP BY exercise_id")}
            assigned = {r[0]: r[1] for r in conn.execute("SELECT exercise_id, COUNT(*) FROM exercise_assignments GROUP BY exercise_id")}
            passed = {
                r[0]: r[1]
                for r in conn.execute("SELECT exercise_id, COUNT(*) FROM exercise_assignments WHERE status = 'passed' GROUP BY exercise_id")
            }
        for row in rows:
            row["question_count"] = int(questions.get(row["id"], 0))
            row["assigned_count"] = int(assigned.get(row["id"], 0))
            row["passed_count"] = int(passed.get(row["id"], 0))
        return rows

    def get_exercise(self, exercise_id: str) -> dict[str, Any] | None:
        self.ensure_exercise_tables()
        with self.connect() as conn:
            r = conn.execute(
                """
                SELECT x.id, x.title, x.competency_id, c.name, x.kind, x.instructions, x.pass_mark, x.created_by, x.is_active
                FROM exercises x JOIN competencies c ON c.id = x.competency_id WHERE x.id = ?
                """,
                (exercise_id,),
            ).fetchone()
            if not r:
                return None
            questions = [
                {"id": q[0], "position": q[1], "question": q[2], "correct": q[7],
                 "options": [(letter, text) for letter, text in zip("abcd", (q[3], q[4], q[5], q[6])) if text]}
                for q in conn.execute(
                    """
                    SELECT id, position, question, option_a, option_b, option_c, option_d, correct
                    FROM exercise_questions WHERE exercise_id = ? ORDER BY position
                    """,
                    (exercise_id,),
                )
            ]
        return {"id": r[0], "title": r[1], "competency_id": r[2], "competency_name": r[3], "kind": r[4],
                "instructions": r[5] or "", "pass_mark": r[6], "created_by": r[7] or "", "is_active": int(r[8] or 0),
                "questions": questions}

    def set_exercise_active(self, exercise_id: str, active: bool) -> None:
        self.ensure_exercise_tables()
        with self.connect() as conn:
            conn.execute("UPDATE exercises SET is_active = ? WHERE id = ?", (1 if active else 0, exercise_id))
            conn.commit()

    def assign_exercise(self, exercise_id: str, employee_ids: list[str], assigned_by: str, due_date: str | None) -> int:
        """Give an exercise to people. Anyone who already has it open is skipped."""
        self.ensure_exercise_tables()
        due_date = (due_date or "").strip() or None
        if due_date:
            try:
                dt.date.fromisoformat(due_date)
            except ValueError:
                raise ValueError("The due date is not a valid date.")
        created = 0
        with self.connect() as conn:
            if not conn.execute("SELECT id FROM exercises WHERE id = ? AND is_active = 1", (exercise_id,)).fetchone():
                raise ValueError("That exercise is no longer available.")
            for employee_id in dict.fromkeys(employee_ids):
                if not conn.execute("SELECT id FROM employees WHERE id = ? AND is_active = 1", (employee_id,)).fetchone():
                    continue
                open_one = conn.execute(
                    "SELECT id FROM exercise_assignments WHERE exercise_id = ? AND employee_id = ? AND status != 'passed'",
                    (exercise_id, employee_id),
                ).fetchone()
                if open_one:
                    continue
                conn.execute(
                    """
                    INSERT INTO exercise_assignments (id, exercise_id, employee_id, assigned_by, due_date, status, attempts)
                    VALUES (?, ?, ?, ?, ?, 'assigned', 0)
                    """,
                    (f"asg-{uuid.uuid4().hex[:12]}", exercise_id, employee_id, assigned_by, due_date),
                )
                created += 1
            conn.commit()
        return created

    _ASSIGNMENT_SQL = """
        SELECT a.id, a.exercise_id, a.employee_id, e.full_name, a.assigned_by, a.due_date, a.status, a.score,
               a.attempts, a.completed_at, x.title, x.kind, x.pass_mark, x.competency_id, c.name
        FROM exercise_assignments a
        JOIN exercises x ON x.id = a.exercise_id
        JOIN competencies c ON c.id = x.competency_id
        JOIN employees e ON e.id = a.employee_id
    """

    @staticmethod
    def _assignment_row(r: Any) -> dict[str, Any]:
        return {
            "id": r[0], "exercise_id": r[1], "employee_id": r[2], "employee_name": r[3], "assigned_by": r[4] or "",
            "due_date": r[5], "status": r[6], "score": r[7], "attempts": int(r[8] or 0), "completed_at": r[9],
            "title": r[10], "kind": r[11], "pass_mark": r[12], "competency_id": r[13], "competency_name": r[14],
        }

    def list_assignments(self, employee_id: str | None = None) -> list[dict[str, Any]]:
        """Exercise assignments, newest first. Pass ``employee_id`` for one person."""
        self.ensure_exercise_tables()
        sql = self._ASSIGNMENT_SQL
        params: list[Any] = []
        if employee_id:
            sql += " WHERE a.employee_id = ?"
            params.append(employee_id)
        sql += " ORDER BY a.created_at DESC, a.id"
        with self.connect() as conn:
            return [self._assignment_row(r) for r in conn.execute(sql, params)]

    def get_assignment(self, assignment_id: str) -> dict[str, Any] | None:
        self.ensure_exercise_tables()
        with self.connect() as conn:
            r = conn.execute(self._ASSIGNMENT_SQL + " WHERE a.id = ?", (assignment_id,)).fetchone()
        return self._assignment_row(r) if r else None

    def submit_assignment(self, assignment_id: str, answers: dict[str, str] | None = None, confirmed: bool = False) -> dict[str, Any]:
        """Record one attempt. Returns the updated assignment plus what was answered correctly."""
        assignment = self.get_assignment(assignment_id)
        if not assignment:
            raise ValueError("That exercise is no longer assigned.")
        if assignment["status"] == "passed":
            raise ValueError("This exercise is already completed.")
        exercise = self.get_exercise(assignment["exercise_id"])
        answers = {k: str(v).strip().lower() for k, v in (answers or {}).items()}
        review: list[dict[str, Any]] = []
        if assignment["kind"] == "read":
            if not confirmed:
                raise ValueError("Please tick the box to confirm you have read and understood it.")
            score, passed = 100, True
        else:
            questions = exercise["questions"]
            missing = [q["position"] for q in questions if not answers.get(q["id"])]
            if missing:
                raise ValueError("Please answer every question. Not answered: " + ", ".join(str(n) for n in missing) + ".")
            right = 0
            for q in questions:
                ok = answers[q["id"]] == q["correct"]
                right += ok
                review.append({"position": q["position"], "question": q["question"], "correct": bool(ok)})
            score = round(100 * right / len(questions))
            passed = score >= int(assignment["pass_mark"])

        today = dt.date.today().isoformat()
        with self.connect() as conn:
            conn.execute(
                "UPDATE exercise_assignments SET status = ?, score = ?, attempts = attempts + 1, completed_at = ? WHERE id = ?",
                ("passed" if passed else "failed", score, today if passed else None, assignment_id),
            )
            if passed:
                # show it in the person's Training History
                result = "Read and confirmed" if assignment["kind"] == "read" else f"Quiz passed, {score}%"
                conn.execute(
                    """
                    INSERT INTO training_records (id, employee_id, title, provider, completion_date, status, reassessment_cycle)
                    VALUES (?, ?, ?, ?, ?, 'Completed', ?)
                    """,
                    (f"trn-rec-{uuid.uuid4().hex[:12]}", assignment["employee_id"],
                     f"{assignment['title']} ({assignment['competency_name']})", f"Exercise: {result}", today,
                     f"{dt.date.today().year} Q{(dt.date.today().month - 1) // 3 + 1} Review"),
                )
            conn.commit()
        updated = self.get_assignment(assignment_id) or assignment
        updated["review"] = review
        return updated

    # ------------------------------------------------------------ assigned skills
    def ensure_skill_tables(self) -> None:
        with self.connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS skill_assignments (
                    id             VARCHAR(64) PRIMARY KEY,
                    employee_id    VARCHAR(64) NOT NULL,
                    competency_id  VARCHAR(64) NOT NULL,
                    assigned_by    VARCHAR(190),
                    due_date       VARCHAR(10),
                    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )
                """
            )
            conn.commit()

    def assign_skills(
        self, employee_ids: list[str], competency_ids: list[str], assigned_by: str, due_date: str | None
    ) -> dict[str, int]:
        """Tell people which skills they must complete.

        A skill a person already has assigned only gets its due date updated. Every
        active exercise for an assigned skill is handed to the person as well, so
        they have something to do straight away.
        """
        self.ensure_skill_tables()
        self.ensure_exercise_tables()
        due_date = (due_date or "").strip() or None
        if due_date:
            try:
                dt.date.fromisoformat(due_date)
            except ValueError:
                raise ValueError("The due date is not a valid date.")
        employee_ids = list(dict.fromkeys(employee_ids))
        competency_ids = list(dict.fromkeys(competency_ids))
        if not employee_ids:
            raise ValueError("Please tick at least one person.")
        if not competency_ids:
            raise ValueError("Please tick at least one skill.")

        created = updated = 0
        with self.connect() as conn:
            people = [
                i for i in employee_ids
                if conn.execute("SELECT id FROM employees WHERE id = ? AND is_active = 1", (i,)).fetchone()
            ]
            skills = [
                c for c in competency_ids
                if conn.execute("SELECT id FROM competencies WHERE id = ?", (c,)).fetchone()
            ]
            for employee_id in people:
                for competency_id in skills:
                    existing = conn.execute(
                        "SELECT id FROM skill_assignments WHERE employee_id = ? AND competency_id = ?",
                        (employee_id, competency_id),
                    ).fetchone()
                    if existing:
                        conn.execute(
                            "UPDATE skill_assignments SET due_date = ?, assigned_by = ? WHERE id = ?",
                            (due_date, assigned_by, existing[0]),
                        )
                        updated += 1
                    else:
                        conn.execute(
                            "INSERT INTO skill_assignments (id, employee_id, competency_id, assigned_by, due_date) VALUES (?, ?, ?, ?, ?)",
                            (f"skl-{uuid.uuid4().hex[:12]}", employee_id, competency_id, assigned_by, due_date),
                        )
                        created += 1
            exercise_ids = [
                r[0] for c in skills
                for r in conn.execute("SELECT id FROM exercises WHERE competency_id = ? AND is_active = 1", (c,)).fetchall()
            ]
            # do not hand an exercise out again to someone who already passed it
            passed = {
                (r[0], r[1])
                for r in conn.execute("SELECT exercise_id, employee_id FROM exercise_assignments WHERE status = 'passed'")
            }
            conn.commit()
        exercises = 0
        for exercise_id in exercise_ids:
            todo = [i for i in people if (exercise_id, i) not in passed]
            if todo:
                exercises += self.assign_exercise(exercise_id, todo, assigned_by, due_date)
        return {"created": created, "updated": updated, "exercises": exercises}

    def list_skill_assignments(self, employee_id: str | None = None) -> list[dict[str, Any]]:
        """Assigned skills, by person then skill. Pass ``employee_id`` for one person."""
        self.ensure_skill_tables()
        sql = """
            SELECT s.id, s.employee_id, e.full_name, e.department, s.competency_id, c.name, c.category,
                   s.assigned_by, s.due_date
            FROM skill_assignments s
            JOIN employees e ON e.id = s.employee_id
            JOIN competencies c ON c.id = s.competency_id
            WHERE e.is_active = 1
        """
        params: list[Any] = []
        if employee_id:
            sql += " AND s.employee_id = ?"
            params.append(employee_id)
        sql += " ORDER BY e.full_name, c.sort_order, c.name"
        with self.connect() as conn:
            return [
                {"id": r[0], "employee_id": r[1], "employee_name": r[2], "department": r[3], "competency_id": r[4],
                 "competency_name": r[5], "category": r[6], "assigned_by": r[7] or "", "due_date": r[8]}
                for r in conn.execute(sql, params)
            ]

    def remove_skill_assignment(self, assignment_id: str) -> str | None:
        """Take an assigned skill off a person. Returns the person's id, or None if it was not found."""
        self.ensure_skill_tables()
        with self.connect() as conn:
            row = conn.execute("SELECT employee_id FROM skill_assignments WHERE id = ?", (assignment_id,)).fetchone()
            if not row:
                return None
            conn.execute("DELETE FROM skill_assignments WHERE id = ?", (assignment_id,))
            conn.commit()
        return row[0]

    def ensure_training_tables(self) -> None:
        """Ensure training_courses table exists and seed canonical Gopeng Plant modules."""
        default_courses = [
            ("trn-am-01", "TRN-AM-01", "Autonomous Maintenance (TPM Pillar 1) & CIL Practices", "comp-1", "Operations & Autonomous Maintenance (TPM)", "Malaysia TPM Institute", 16),
            ("trn-pm-02", "TRN-PM-02", "Planned Maintenance Scheduling & Preventive Work Orders", "comp-2", "Crusher Maintenance", "Internal EFLOW Maintenance Academy", 16),
            ("trn-lub-04", "TRN-LUB-04", "Industrial Lubrication & Contamination Control", "comp-4", "Crusher Maintenance", "Castrol Technical Services", 8),
            ("trn-rca-08", "TRN-RCA-08", "Root Cause Analysis (5-Why & Fishbone) for Plant Breakdowns", "comp-8", "Central Reliability & Condition Monitoring", "Reliability Center Asia", 12),
            ("trn-loto-07", "TRN-LOTO-07", "Crusher Shutdown SOP & Lock-Out Tag-Out (LOTO) Safety", "comp-107", "Crusher Maintenance", "Hume Plant EHS Division", 8),
            ("trn-clit-04", "TRN-CLIT-04", "Cleaning, Lubrication, Inspection & Tightening (CLIT)", "comp-104", "Crusher Maintenance", "Internal EFLOW Maintenance Academy", 8),
            ("trn-conv-06", "TRN-CONV-06", "Conveyor Belt Alignment, Splicing & Skirt Maintenance", "comp-106", "Crusher Maintenance", "Continental Belting Malaysia", 16),
            ("trn-mcc-13", "TRN-MCC-13", "Electrical MCC & Motor Condition Monitoring", "comp-113", "Electrical & Instrumentation (E&I)", "Schneider / Siemens Malaysia", 24),
            ("trn-wear-05", "TRN-WEAR-05", "Crusher & Mill Wear Part Inspection & Replacement", "comp-105", "Crusher Maintenance", "FLSmidth Technical Support", 16),
            ("trn-vib-03", "TRN-VIB-03", "Visual Check: Vibration Analysis, Acoustics & Oil Leaks", "comp-103", "Central Reliability & Condition Monitoring", "SKF Reliability Systems", 16),
            ("trn-def-08", "TRN-DEF-08", "Defect Tagging (Red/Blue Tags) & Notification Workflow", "comp-108", "Operations & Autonomous Maintenance (TPM)", "Malaysia TPM Institute", 8),
            ("trn-gap-12", "TRN-GAP-12", "Dynamic Crusher Gap Measurement & Hydroset Calibration", "comp-112", "Crusher Maintenance", "Metso Outotec Service", 12),
            ("trn-raw-01", "TRN-RAW-01", "Vertical Roller Mill (VRM) Hydraulic Drive Maintenance", "comp-2", "Raw Mill & Pyro-Processing Maintenance", "FLSmidth Cement Division", 24),
            ("trn-pyr-01", "TRN-PYR-01", "Kiln Shell Temperature Scanning & Refractory Inspection", "comp-3", "Raw Mill & Pyro-Processing Maintenance", "Hume Cement Reliability Engineering", 16),
        ]
        with self.connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS training_courses (
                    id              TEXT PRIMARY KEY,
                    course_code     TEXT NOT NULL UNIQUE,
                    title           TEXT NOT NULL,
                    competency_id   TEXT,
                    department      TEXT,
                    provider        TEXT,
                    duration_hours  INTEGER DEFAULT 8,
                    is_active       INTEGER NOT NULL DEFAULT 1,
                    created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """
            )
            for cid, code, title, comp_id, dept, prov, hrs in default_courses:
                existing = conn.execute("SELECT id FROM training_courses WHERE id = ? OR course_code = ?", (cid, code)).fetchone()
                if not existing:
                    conn.execute(
                        """
                        INSERT INTO training_courses (id, course_code, title, competency_id, department, provider, duration_hours, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                        """,
                        (cid, code, title, comp_id, dept, prov, hrs),
                    )
            conn.commit()

    def list_training_courses(self, active_only: bool = True, department: str | None = None) -> list[TrainingCourse]:
        """Return training courses from catalog joined with competency name."""
        self.ensure_training_tables()
        sql = """
            SELECT tc.*, c.name AS competency_name
            FROM training_courses tc
            LEFT JOIN competencies c ON c.id = tc.competency_id
            WHERE 1=1
        """
        params: list[object] = []
        if active_only:
            sql += " AND tc.is_active = 1"
        if department:
            sql += " AND (tc.department = ? OR tc.department IS NULL OR tc.department = '')"
            params.append(department)
        sql += " ORDER BY tc.course_code"
        with self.connect() as conn:
            return [
                TrainingCourse(
                    id=r["id"],
                    course_code=r["course_code"],
                    title=r["title"],
                    competency_id=r["competency_id"],
                    department=r["department"],
                    provider=r["provider"],
                    duration_hours=r["duration_hours"] or 8,
                    is_active=r["is_active"] if "is_active" in r.keys() else 1,
                    competency_name=r["competency_name"],
                )
                for r in conn.execute(sql, params)
            ]

    def create_training_course(self, course_data: dict[str, Any]) -> str:
        """Create or update a training course module in the catalog."""
        self.ensure_training_tables()
        course_id = course_data.get("id") or f"trn-{str(course_data['course_code']).lower().replace(' ', '-')}"
        code = str(course_data["course_code"]).strip().upper()
        title = str(course_data["title"]).strip()
        comp_id = course_data.get("competency_id")
        dept = course_data.get("department")
        prov = course_data.get("provider")
        hours = int(course_data.get("duration_hours") or 8)
        is_active = 1 if course_data.get("is_active", True) in (True, 1, "1", "true") else 0

        with self.connect() as conn:
            existing = conn.execute("SELECT id FROM training_courses WHERE id = ? OR course_code = ?", (course_id, code)).fetchone()
            if existing:
                real_id = existing[0]
                conn.execute(
                    """
                    UPDATE training_courses
                    SET title = ?, competency_id = ?, department = ?, provider = ?, duration_hours = ?, is_active = ?
                    WHERE id = ?
                    """,
                    (title, comp_id, dept, prov, hours, is_active, real_id),
                )
                conn.commit()
                return real_id
            else:
                conn.execute(
                    """
                    INSERT INTO training_courses (id, course_code, title, competency_id, department, provider, duration_hours, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    """,
                    (course_id, code, title, comp_id, dept, prov, hours, is_active),
                )
                conn.commit()
                return course_id

    def delete_training_course(self, course_id: str) -> None:
        """Deactivate or delete a training course module."""
        self.ensure_training_tables()
        with self.connect() as conn:
            conn.execute("UPDATE training_courses SET is_active = 0 WHERE id = ?", (course_id,))
            conn.commit()

    def list_all_training_records(self, employee_id: str | None = None, department: str | None = None) -> list[dict[str, Any]]:
        """List training records joined with employee and department info."""
        sql = """
            SELECT tr.*, e.full_name AS employee_name, e.employee_number, e.department
            FROM training_records tr
            JOIN employees e ON e.id = tr.employee_id
            WHERE 1=1
        """
        params: list[object] = []
        if employee_id:
            sql += " AND tr.employee_id = ?"
            params.append(employee_id)
        if department:
            sql += " AND e.department = ?"
            params.append(department)
        sql += " ORDER BY tr.completion_date DESC, tr.created_at DESC"
        with self.connect() as conn:
            return [dict(r) for r in conn.execute(sql, params)]

    def assign_training(self, record_data: dict[str, Any]) -> str:
        """Assign or schedule a training course for an employee."""
        rec_id = record_data.get("id") or f"trn-rec-{int(time.time() * 1000)}"
        emp_id = record_data["employee_id"]
        title = record_data["title"]
        prov = record_data.get("provider")
        comp_date = record_data.get("completion_date") or dt.date.today().isoformat()
        status = record_data.get("status") or "Scheduled"
        reassess = record_data.get("reassessment_cycle") or f"{dt.date.today().year} Q{((dt.date.today().month-1)//3)+1} Review"

        with self.connect() as conn:
            conn.execute(
                """
                INSERT INTO training_records (id, employee_id, title, provider, completion_date, status, reassessment_cycle)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                """,
                (rec_id, emp_id, title, prov, comp_date, status, reassess),
            )
            conn.commit()
        return rec_id

    def update_training_status(self, record_id: str, status: str, completion_date: str | None = None) -> None:
        """Update progress status of a scheduled training record."""
        with self.connect() as conn:
            if completion_date:
                conn.execute(
                    "UPDATE training_records SET status = ?, completion_date = ? WHERE id = ?",
                    (status, completion_date, record_id),
                )
            else:
                conn.execute(
                    "UPDATE training_records SET status = ? WHERE id = ?",
                    (status, record_id),
                )
            conn.commit()

    list_training_records = list_all_training_records
    update_training_record_status = update_training_status

    # -- one point lessons (OPL) & visual SOPs ---------------------------

    def ensure_opl_tables(self) -> None:
        """Ensure opl_lessons table exists and seed canonical Gopeng Plant modules."""
        default_opls = [
            (
                "opl-m-001", "OPL-M-001",
                "Primary Gyratory Crusher Dynamic Gap & Hydroset Calibration",
                "Basic Knowledge", "comp-112", "Crusher Maintenance",
                "Primary Gyratory Crusher 01-CR-01", "Tan Sri Ir. Ahmad (Lead Mechanical)",
                "1. Isolate primary crusher and verify zero hydraulic pressure on gauge.\n2. Use calibrated lead bar or ultrasonic sensor across concave liners.\n3. Adjust hydroset cylinder pressure to factory baseline (28-32 bar).\n4. Record Closed Side Setting (CSS) in daily shift logbook.",
                "Mandatory Lock-Out Tag-Out (LOTO) key in supervisor lockbox. Verify zero rotation and pressure dump before bowl inspection.",
                "🔧", 1
            ),
            (
                "opl-s-002", "OPL-S-002",
                "Rotary Kiln Shell Inspection & Safe Lock-Out Tag-Out (LOTO) SOP",
                "Trouble Case", "comp-107", "Raw Mill & Pyro-Processing Maintenance",
                "Rotary Kiln #1 (Gopeng Works)", "Hume Plant EHS Team",
                "1. Always obtain electrical and mechanical permits before entering kiln tire zone.\n2. Verify visual gap on 3.3kV main drive breaker.\n3. Apply personal padlock and danger tag on MCC panel.\n4. Test start button locally to verify zero energy state prior to inspection.",
                "High temperature hazard (>250°C shell temp). Wear heat-resistant PPE and continuous gas detector in preheater vicinity.",
                "🛡️", 1
            ),
            (
                "opl-e-003", "OPL-E-003",
                "Motor Control Center (MCC) Thermal Scanning & Breaker Diagnostics",
                "Basic Knowledge", "comp-113", "Electrical & Instrumentation (E&I)",
                "Main Substation 3.3kV / 415V MCC", "M. Farid (Senior E&I Engineer)",
                "1. Inspect incoming cable lugs and busbar joints with calibrated FLIR thermal camera.\n2. Check temperature delta between phases; alert if delta > 15°C.\n3. Verify breaker trip mechanism and spring-charge indicators.\n4. Clean air intake filters and inspect silica gel desiccants.",
                "Arc flash hazard Category 3. Wear minimum 25 cal/cm² arc flash face shield, Nomex suit, and 10kV rated insulating gloves.",
                "⚡", 1
            ),
            (
                "opl-l-004", "OPL-L-004",
                "Industrial Lubrication: Grease Contamination Control & Bearing Care",
                "Improvement Case", "comp-4", "Crusher Maintenance",
                "Secondary Cone Crusher & Sizers", "Zainal Abidin (Lubrication Specialist)",
                "1. Wipe grease nipples clean before attaching grease gun coupler.\n2. Use dedicated color-coded grease guns (Blue = Complex Lithium, Red = Polyurea High Temp).\n3. Pump slowly (maximum 3-4 strokes per bearing cycle) to prevent blowing labyrinth seals.\n4. Inspect purge grease for metal particles or discoloration.",
                "Slip hazard from spilled grease. Keep absorbent pads on hand and clean immediately.",
                "🛢️", 1
            ),
            (
                "opl-c-005", "OPL-C-005",
                "Conveyor Belt Tracking, Skirt Rubber & Mechanical Splicing Check",
                "Basic Knowledge", "comp-106", "Crusher Maintenance",
                "Main Overland Clinker Belt CV-04", "Suresh Kumar (Mechanical Tech)",
                "1. Check belt wander at head, tail, and return pulleys.\n2. Inspect skirt rubber clearance: maintain 2-3mm gap to avoid belt carcass scoring.\n3. Examine fastener splices for pull-out, cracking, or rusted rivets.\n4. Test emergency pull-cord switches along both sides of conveyor walkway.",
                "Rotating nip point danger. Never adjust tracking idlers while conveyor is running unless using approved external ratchet bracket.",
                "🔄", 1
            ),
            (
                "opl-v-006", "OPL-V-006",
                "VRM Roller Journal Hydraulic Oil Sampling & Acoustics Inspection",
                "Trouble Case", "comp-103", "Central Reliability & Condition Monitoring",
                "Vertical Roller Mill (VRM) #1 Raw Mill", "Wong Kah Wai (Reliability Analyst)",
                "1. Take oil sample from mid-stream sampling port during normal mill operating temperature.\n2. Use particle counter bottle (ISO 4406 clean).\n3. Listen for abnormal cage rattle using acoustic stethoscope on roller bearings #1, #2, #3.\n4. Compare accelerometer overall RMS vibration against 4.5 mm/s baseline limit.",
                "Hydraulic pressure up to 160 bar. Depressurize accumulator circuit before opening any test point cap.",
                "🔍", 1
            ),
            (
                "opl-t-007", "OPL-T-007",
                "Autonomous Maintenance: 5S Red/Blue Tag Defect Tagging Standard",
                "Improvement Case", "comp-108", "Operations & Autonomous Maintenance (TPM)",
                "Plant-Wide (Gopeng Works Cement Plant)", "Malaysia TPM Institute / Hume TPM Secretariat",
                "1. Identify equipment abnormality (Fuguai): oil leak, excessive vibration, loose bolts, frayed wiring.\n2. If fixable by plant operator without tools within 10 min -> Issue BLUE TAG.\n3. If requiring certified technician, parts, or shutdown -> Issue RED TAG.\n4. Fill tag number, date, location, attach securely, and notify area shift supervisor.",
                "Do not reach into moving machinery to attach tags. Use tag wire extension and step back from hazard zone.",
                "🏷️", 1
            ),
        ]
        with self.connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS opl_lessons (
                    id                  TEXT PRIMARY KEY,
                    opl_number          TEXT NOT NULL UNIQUE,
                    title               TEXT NOT NULL,
                    opl_type            TEXT NOT NULL,
                    competency_id       TEXT,
                    department          TEXT,
                    equipment_name      TEXT,
                    author_name         TEXT,
                    summary_points      TEXT NOT NULL,
                    safety_precautions  TEXT,
                    icon                TEXT DEFAULT '📋',
                    is_active           INTEGER NOT NULL DEFAULT 1,
                    created_at          TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """
            )
            for row in default_opls:
                oid, num, title, otype, cid, dept, equip, auth, pts, safe, ico, act = row
                existing = conn.execute("SELECT id FROM opl_lessons WHERE id = ? OR opl_number = ?", (oid, num)).fetchone()
                if not existing:
                    conn.execute(
                        """
                        INSERT INTO opl_lessons (id, opl_number, title, opl_type, competency_id, department, equipment_name, author_name, summary_points, safety_precautions, icon, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        """,
                        (oid, num, title, otype, cid, dept, equip, auth, pts, safe, ico, act),
                    )
            conn.commit()

    def list_opl_lessons(self, active_only: bool = True, department: str | None = None, competency_id: str | None = None) -> list[OnePointLesson]:
        """Return One Point Lessons catalog joined with competency name."""
        self.ensure_opl_tables()
        sql = """
            SELECT opl.*, c.name AS competency_name
            FROM opl_lessons opl
            LEFT JOIN competencies c ON c.id = opl.competency_id
            WHERE 1=1
        """
        params: list[object] = []
        if active_only:
            sql += " AND opl.is_active = 1"
        if department:
            sql += " AND (opl.department = ? OR opl.department IS NULL OR opl.department = '')"
            params.append(department)
        if competency_id:
            sql += " AND opl.competency_id = ?"
            params.append(competency_id)
        sql += " ORDER BY opl.opl_number"
        with self.connect() as conn:
            return [
                OnePointLesson(
                    id=r["id"],
                    opl_number=r["opl_number"],
                    title=r["title"],
                    opl_type=r["opl_type"],
                    competency_id=r["competency_id"],
                    department=r["department"],
                    equipment_name=r["equipment_name"],
                    author_name=r["author_name"],
                    summary_points=r["summary_points"],
                    safety_precautions=r["safety_precautions"],
                    icon=r["icon"] or "📋",
                    is_active=r["is_active"] if "is_active" in r.keys() else 1,
                    created_at=str(r["created_at"]) if "created_at" in r.keys() else None,
                    competency_name=r["competency_name"],
                )
                for r in conn.execute(sql, params)
            ]

    def get_opl_lesson(self, opl_id: str) -> OnePointLesson | None:
        """Fetch single One Point Lesson by ID or OPL number."""
        self.ensure_opl_tables()
        sql = """
            SELECT opl.*, c.name AS competency_name
            FROM opl_lessons opl
            LEFT JOIN competencies c ON c.id = opl.competency_id
            WHERE opl.id = ? OR opl.opl_number = ?
        """
        with self.connect() as conn:
            r = conn.execute(sql, (opl_id, opl_id.upper())).fetchone()
            if not r:
                return None
            return OnePointLesson(
                id=r["id"],
                opl_number=r["opl_number"],
                title=r["title"],
                opl_type=r["opl_type"],
                competency_id=r["competency_id"],
                department=r["department"],
                equipment_name=r["equipment_name"],
                author_name=r["author_name"],
                summary_points=r["summary_points"],
                safety_precautions=r["safety_precautions"],
                icon=r["icon"] or "📋",
                is_active=r["is_active"] if "is_active" in r.keys() else 1,
                created_at=str(r["created_at"]) if "created_at" in r.keys() else None,
                competency_name=r["competency_name"],
            )

    def create_or_update_opl_lesson(self, data: dict[str, Any]) -> str:
        """Create or update a One Point Lesson."""
        self.ensure_opl_tables()
        opl_id = data.get("id") or f"opl-{str(data['opl_number']).lower().replace(' ', '-')}"
        number = str(data["opl_number"]).strip().upper()
        title = str(data["title"]).strip()
        opl_type = data.get("opl_type") or "Basic Knowledge"
        comp_id = data.get("competency_id")
        dept = data.get("department")
        equip = data.get("equipment_name")
        author = data.get("author_name") or "Hume Maintenance Supervisor"
        points = str(data.get("summary_points") or "").strip()
        safety = data.get("safety_precautions")
        icon = data.get("icon") or "📋"
        is_active = 1 if data.get("is_active", True) in (True, 1, "1", "true") else 0

        with self.connect() as conn:
            existing = conn.execute("SELECT id FROM opl_lessons WHERE id = ? OR opl_number = ?", (opl_id, number)).fetchone()
            if existing:
                real_id = existing[0]
                conn.execute(
                    """
                    UPDATE opl_lessons
                    SET title = ?, opl_type = ?, competency_id = ?, department = ?, equipment_name = ?,
                        author_name = ?, summary_points = ?, safety_precautions = ?, icon = ?, is_active = ?
                    WHERE id = ?
                    """,
                    (title, opl_type, comp_id, dept, equip, author, points, safety, icon, is_active, real_id),
                )
                conn.commit()
                return real_id
            else:
                conn.execute(
                    """
                    INSERT INTO opl_lessons (id, opl_number, title, opl_type, competency_id, department, equipment_name, author_name, summary_points, safety_precautions, icon, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    """,
                    (opl_id, number, title, opl_type, comp_id, dept, equip, author, points, safety, icon, is_active),
                )
                conn.commit()
                return opl_id

    def delete_opl_lesson(self, opl_id: str) -> None:
        """Deactivate an OPL lesson."""
        self.ensure_opl_tables()
        with self.connect() as conn:
            conn.execute("UPDATE opl_lessons SET is_active = 0 WHERE id = ?", (opl_id,))
            conn.commit()


# ---------------------------------------------------------------------------
# row adapters
# ---------------------------------------------------------------------------

def _row_to_competency(row: Any) -> dict[str, object]:
    return {
        "id": row["id"],
        "code": row["code"],
        "name": row["name"],
        "category": row["category"],
        "description": row["description"],
        "sort_order": row["sort_order"],
    }


def _row_to_employee(row: Any) -> Employee:
    is_act = 1
    try:
        if "is_active" in row.keys() and row["is_active"] is not None:
            is_act = int(row["is_active"])
    except Exception:
        pass
    return Employee(
        id=row["id"],
        employee_number=row["employee_number"],
        full_name=row["full_name"],
        email=row["email"],
        department=row["department"],
        position_id=row["position_id"],
        position_title=row["position_title"],
        supervisor=row["supervisor"],
        join_date=str(row["join_date"]) if row["join_date"] is not None else None,
        years_of_experience=row["years_of_experience"],
        is_active=is_act,
    )


_DEPARTMENT_CODES = {
    "crusher": "CRU", "raw mill": "RAW", "coal": "COA", "cement mill": "CEM", "packing": "PAC",
    "electrical": "ELE", "reliability": "REL", "autonomous": "TPM", "operations": "OPS",
}


def _department_code(name: str) -> str:
    """Short code used in employee numbers, e.g. 'Crusher Maintenance' -> 'CRU'."""
    exact = COMPANY_DEPARTMENT_CODES.get((name or "").strip().upper())
    if exact:
        return exact
    lowered = (name or "").lower()
    for key, code in _DEPARTMENT_CODES.items():
        if key in lowered:
            return code
    letters = re.sub(r"[^A-Za-z0-9]", "", name or "").upper()
    return letters[:3] or "GEN"


def _unique_id(prefix: str, label: str, taken: set[str]) -> str:
    """A readable id such as 'dept-crusher-maintenance' that is not already in use."""
    slug = re.sub(r"[^a-z0-9]+", "-", (label or "").lower()).strip("-")[:40] or "new"
    candidate = f"{prefix}-{slug}"
    counter = 2
    while candidate in taken:
        candidate = f"{prefix}-{slug}-{counter}"
        counter += 1
    taken.add(candidate)
    return candidate
