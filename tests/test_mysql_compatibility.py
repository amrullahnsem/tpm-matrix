"""Unit tests for MySQL compatibility layer and database abstractions."""

import pytest
from app.repository import DatabaseRow, MySQLConnectionWrapper, Repository


def test_database_row_access():
    row = DatabaseRow({"id": "emp-101", "name": "Mohd Ali", "score": 85.5}, ("emp-101", "Mohd Ali", 85.5))
    # String key access
    assert row["id"] == "emp-101"
    assert row["name"] == "Mohd Ali"
    assert row["score"] == 85.5

    # Integer index access
    assert row[0] == "emp-101"
    assert row[1] == "Mohd Ali"
    assert row[2] == 85.5

    # Dict casting
    d = dict(row)
    assert d == {"id": "emp-101", "name": "Mohd Ali", "score": 85.5}


def test_sql_adaptation_for_mysql():
    wrapper = MySQLConnectionWrapper(conn=None)
    # ? -> %s
    assert wrapper._adapt_sql("SELECT * FROM employees WHERE id = ?") == "SELECT * FROM employees WHERE id = %s"
    assert wrapper._adapt_sql("INSERT INTO t VALUES (?, ?, ?)") == "INSERT INTO t VALUES (%s, %s, %s)"

    # Ensure ? inside quoted string literals is NOT converted
    safe_sql = wrapper._adapt_sql("SELECT 'What?' AS question, ? AS param")
    assert "What?" in safe_sql
    assert safe_sql == "SELECT 'What?' AS question, %s AS param"

    # ON CONFLICT -> ON DUPLICATE KEY UPDATE
    sqlite_upsert = """
    INSERT INTO employee_current_scores
        (employee_id, competency_id, rating, percentage, assessment_id, updated_at)
    VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
    ON CONFLICT(employee_id, competency_id) DO UPDATE SET
        rating = excluded.rating,
        percentage = excluded.percentage,
        assessment_id = excluded.assessment_id,
        updated_at = CURRENT_TIMESTAMP
    """
    mysql_adapted = wrapper._adapt_sql(sqlite_upsert)
    assert "%s" in mysql_adapted
    assert "ON DUPLICATE KEY UPDATE" in mysql_adapted
    assert "VALUES(rating)" in mysql_adapted
    assert "ON CONFLICT" not in mysql_adapted


def test_repository_stats_keys():
    repo = Repository()
    stats = repo.get_database_stats()
    assert "engine" in stats
    assert "engine_display" in stats
    assert "path" in stats
    assert "size_formatted" in stats
    assert "tables_count" in stats
    assert "employees_count" in stats
    assert stats["employees_count"] >= 5
    assert stats["competencies_count"] >= 23
