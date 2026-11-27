"""MySQL database migration and initialization runner.

Connects to MySQL / MariaDB and ensures:
1. Target database exists.
2. Tables, indexes, and initial Crusher division matrix requirements are created.
3. Reports record counts.
"""

from __future__ import annotations

import os
import re
from pathlib import Path

import pymysql

ROOT = Path(__file__).resolve().parent.parent
MYSQL_SCHEMA_SQL = ROOT / "sql" / "mysql_schema.sql"


def get_mysql_config() -> dict[str, object]:
    return {
        "host": os.getenv("MYSQL_HOST", "127.0.0.1"),
        "port": int(os.getenv("MYSQL_PORT", "3306")),
        "user": os.getenv("MYSQL_USER", "root"),
        "password": os.getenv("MYSQL_PASSWORD", ""),
        "database": os.getenv("MYSQL_DATABASE", "tpm_matrix"),
        "charset": "utf8mb4",
        "autocommit": True,
    }


def ensure_database_exists(config: dict[str, object]) -> None:
    """Connect to server without database selected to create database if not present."""
    server_cfg = dict(config)
    db_name = str(server_cfg.pop("database", "tpm_matrix"))
    conn = pymysql.connect(**server_cfg)
    try:
        with conn.cursor() as cur:
            cur.execute(
                f"CREATE DATABASE IF NOT EXISTS `{db_name}` "
                f"DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci"
            )
    finally:
        conn.close()


def run_mysql_migration() -> None:
    config = get_mysql_config()
    print(f"Connecting to MySQL at {config['host']}:{config['port']} (database: {config['database']})...")
    ensure_database_exists(config)

    conn = pymysql.connect(**config)
    try:
        with conn.cursor() as cur:
            # Check existing tables
            cur.execute("SHOW TABLES")
            tables = {row[0] for row in cur.fetchall()}

            if "competencies" not in tables or "employees" not in tables:
                print("Fresh MySQL database detected. Executing sql/mysql_schema.sql...")
                cur.execute("SET FOREIGN_KEY_CHECKS = 0")
                sql_content = MYSQL_SCHEMA_SQL.read_text(encoding="utf-8")
                # Remove SQL comments and execute statements
                statements = [
                    stmt.strip()
                    for stmt in re.split(r";\s*\n", sql_content)
                    if stmt.strip() and not stmt.strip().startswith("--")
                ]
                for stmt in statements:
                    # Skip internal re-enabling until after all inserts finish
                    if "SET FOREIGN_KEY_CHECKS = 1" in stmt:
                        continue
                    cur.execute(stmt)
                cur.execute("SET FOREIGN_KEY_CHECKS = 1")
                print("MySQL schema and initial data loaded successfully.")

            else:
                print("MySQL tables already present. Checking for schema updates...")
                # Idempotent checks for newly added columns if running on an older version
                cur.execute("SHOW COLUMNS FROM employees LIKE 'years_of_experience'")
                if not cur.fetchone():
                    cur.execute("ALTER TABLE employees ADD COLUMN years_of_experience INT")
                    print("  Added employees.years_of_experience")

                cur.execute("SHOW COLUMNS FROM competencies LIKE 'sort_order'")
                if not cur.fetchone():
                    cur.execute("ALTER TABLE competencies ADD COLUMN sort_order INT NOT NULL DEFAULT 100")
                    print("  Added competencies.sort_order")

                cur.execute("SHOW COLUMNS FROM employee_current_scores LIKE 'assessment_id'")
                if not cur.fetchone():
                    cur.execute("ALTER TABLE employee_current_scores ADD COLUMN assessment_id VARCHAR(64)")
                    print("  Added employee_current_scores.assessment_id")

            # Report table record counts
            print("\nMySQL Database Status:")
            for table in (
                "positions",
                "competencies",
                "employees",
                "position_requirements",
                "employee_current_scores",
                "assessments",
                "assessment_scores",
                "training_records",
            ):
                cur.execute(f"SELECT COUNT(*) FROM `{table}`")
                count = cur.fetchone()[0]
                print(f"  {table:26} {count}")
    finally:
        conn.close()


if __name__ == "__main__":
    run_mysql_migration()
