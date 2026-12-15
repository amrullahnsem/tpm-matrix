# Rebuild from the Python system

This Laravel app replaces the FastAPI system in `C:\eflow-tpm-matrix`, stage by stage.
The Python system stays live until every stage matches.

| Stage | What | Status |
|---|---|---|
| 1 | Project, database tables, data import, sign-in (AD + local admin), roles, folder support, layout, login page | Done |
| 2 | Scoring and gap rules, Personnel list, employee profile with spider chart, assessment form, My Tasks | Done |
| 3 | Assign Skills, My Skills, training exercises, OPL library | Done |
| 4 | Plant Setup (departments, positions, people, training setup) and IT / System pages | Done |
| 5 | PDF / Excel reports | Done |
| 6 | Deployment files, switch the live site | Files and guide done (`docs/DEPLOY.md`); the switch itself is done on the server |

## Run locally

    php artisan migrate
    php artisan tpm:import C:\eflow-tpm-matrix\data\tpm_matrix.db --fresh
    php artisan serve --port=8020
    php artisan test

## Differences from the Python system (on purpose)

- The local `admin` account is switched off until `LOCAL_ADMIN_PASSWORD` is set. There is no default password.
- Sessions use Laravel's own session and `APP_KEY`, not the old `SECRET_KEY` cookie.
- The folder (`/tpm-matrix`) comes from `APP_URL`, not `BASE_PATH`.
- The profile page loads the spider chart from `/employee/{id}/chart` (the old `/chart.svg` address still works),
  so a web server rule for `.svg` files cannot swallow it.
- A profile with fewer than 3 skills shows a short message instead of the chart. The Python system fails there.
- A rating for a skill that was later switched off is left out of the profile. The Python system fails there.
- The assessment form checks every rating before it changes anything. The Python system could already have
  removed a skill from the person's list when it then refused a bad rating.
- The task list is worked out fresh on every page. The Python system keeps it for a short time.
- On the OPL library, "Create New OPL Lesson" and "Deactivate" are shown to administrators only. The Python
  system shows them to everyone and then refuses anyone who is not an administrator.
- An OPL without a number or a title is refused with a message.
- A new exercise with a due date that is not a real date is refused before the exercise is created. The Python
  system creates the exercise first and then reports the date.

- IT / System shows the sign-in settings but does not change them, and never shows the local admin password.
  They are set in `.env` on the server. The Python page writes `.env` from the browser and puts the password in the page.
- "Test a login" only checks the username and password. In the Python system it also signs the administrator
  in as the tested account.
- The sample Active Directory list that is written into the Python code (13 demo accounts) is not carried over,
  and neither is the "Active Directory tools" block that depends on it. "Fill in from Active Directory" in the
  Add person box works when a look-up account is set (`LDAP_BIND_USER`, `LDAP_BIND_PASSWORD`); otherwise people are typed in.
- "Synchronize with Active Directory" is gone. In Python it only re-created a fixed list of sample job positions.
- The Training Setup tab lists people, skills and departments in its forms. In the Python page those three lists are empty.
- A course saved for "All departments" stays that way. Python files it under Crusher Maintenance.
- Changing a person who is switched off no longer switches them on again.
- A job position title can be used only once (the table has always required that); the message now says where it is used.
- The Operations Center page (`/deployment`) leads to IT / System. Its server guides were for the Python version;
  the Laravel ones are in `docs/DEPLOY.md`. "Rebuild all reports" is gone (see reports below). "Export MySQL script" is not needed:
  Laravel creates its own tables on MySQL with `php artisan migrate`.
- The database backup download is for SQLite. On MySQL the page says to back up on the database server.
- Reports are made fresh at each download and sent straight to the browser. Nothing is saved in `data/reports`, so
  there is no "Rebuild all reports" button. PDFs are made with dompdf and Excel files with PhpSpreadsheet (Python
  used reportlab and openpyxl). The Excel files hold the same cells as the Python ones; the PDFs hold the same
  tables and spider chart but look slightly different.
- Report file names replace characters Windows does not allow (`\ / : * ? " < > |`) with `-`.
- The department report heading says "strongest first", which is how the list was always sorted (Python said
  "weakest first"). A missing join date shows `-` instead of `None`.
- An unknown employee in a report link gives "not found" instead of a server error.
- The Laravel system has its own database (`tpm_laravel`). The Python data is copied in with
  `php artisan tpm:import` (SQLite file, or `--mysql` for the Python MySQL database) and is never changed.

## Where the rules live

| Python | Laravel |
|---|---|
| `app/scoring.py` | `app/Services/Scoring.php` |
| `app/tasks.py` | `app/Services/TaskRules.php`, `app/Services/TaskBoard.php` |
| `app/radar.py` | `app/Services/Radar.php` |
| `app/repository.py` (profile, assessments) | `app/Services/Matrix.php` |
| `app/repository.py` (assigned skills, exercises, OPL) | `app/Services/Training.php` |
| `app/repository.py` (departments, positions, people, courses, training log) | `app/Services/PlantSetup.php` |
| `app/reports.py`, `app/repository.py` (training needs, progress history) | `app/Services/Reports.php`, `resources/views/reports/pdf.blade.php` |
