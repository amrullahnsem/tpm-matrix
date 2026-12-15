<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Plant Setup: departments, job positions, people, the course catalog and the training log.
 * Anything the administrator can put right is reported as an InvalidArgumentException.
 */
class PlantSetup
{
    /** Hume department names and the short code used in employee numbers. */
    public const COMPANY_CODES = [
        'SITE SERVICE' => 'SSV', 'ELECTRICAL' => 'ELE', 'PRODUCTION PLANT SERVICES' => 'PPS', 'MECHANICAL METHOD' => 'MME',
        'PRODUCTION CEMENT MILL' => 'PCM', 'MECHANICAL EXECUTION' => 'MEX', 'IT' => 'IT', 'PRODUCTION PYRO' => 'PPY',
        'HUMAN RESOURCES' => 'HR', 'LOGISTICS' => 'LOG', 'HEALTH SAFETY ENVIRONMENT' => 'HSE', 'QUALITY ASSURANCE / CONTROL' => 'QAC',
        'PRODUCTION PACKING PLANT' => 'PPP', 'STORE' => 'STO', 'PROCESS' => 'PRC', 'PROJECT' => 'PRJ', 'QUARRY' => 'QRY',
        'FINANCE' => 'FIN', 'HOM' => 'HOM', 'PROCUREMENT' => 'PCR', 'AUTOMATION' => 'AUT', 'ADMIN' => 'ADM', 'PRODUCTION' => 'PRD',
        'MGMT SYSTEM' => 'MGS', 'PROJECT WHR' => 'WHR', 'SALES' => 'SAL',
    ];

    protected const KEYWORD_CODES = [
        'crusher' => 'CRU', 'raw mill' => 'RAW', 'coal' => 'COA', 'cement mill' => 'CEM', 'packing' => 'PAC',
        'electrical' => 'ELE', 'reliability' => 'REL', 'autonomous' => 'TPM', 'operations' => 'OPS',
    ];

    public const TRAINING_STATUSES = ['Scheduled', 'In Progress', 'Completed'];

    public function __construct(protected Matrix $matrix) {}

    // ------------------------------------------------------------------ helpers

    /** Short code for a department, e.g. "Crusher Maintenance" gives "CRU". */
    public static function departmentCode(string $name): string
    {
        $exact = self::COMPANY_CODES[strtoupper(trim($name))] ?? null;
        if ($exact) {
            return $exact;
        }
        $lowered = strtolower($name);
        foreach (self::KEYWORD_CODES as $word => $code) {
            if (str_contains($lowered, $word)) {
                return $code;
            }
        }

        return substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name)), 0, 3) ?: 'GEN';
    }

    /** A readable id such as "dept-crusher-maintenance" that is not in use yet. */
    public static function uniqueId(string $prefix, string $label, array $taken): string
    {
        $slug = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($label)), '-'), 0, 40) ?: 'new';
        $candidate = "$prefix-$slug";
        for ($n = 2; in_array($candidate, $taken, true); $n++) {
            $candidate = "$prefix-$slug-$n";
        }

        return $candidate;
    }

    protected static function tidy(mixed $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $text));
    }

    protected static function isDate(string $text): bool
    {
        return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    protected static function people(int $count): string
    {
        return $count === 1 ? 'person' : 'people';
    }

    // ------------------------------------------------------------------ departments

    /** Every department, with how many active people and job positions it holds. */
    public function departmentRecords(): array
    {
        $people = DB::table('employees')->where('is_active', 1)->groupBy('department')->selectRaw('department, COUNT(*) as n')->pluck('n', 'department');
        $positions = DB::table('positions')->groupBy('department')->selectRaw('department, COUNT(*) as n')->pluck('n', 'department');

        return DB::table('departments')->orderByDesc('is_active')->orderBy('name')->get()->map(fn ($d) => (object) [
            'id' => $d->id, 'name' => $d->name, 'code' => (string) $d->code, 'head' => (string) $d->head, 'is_active' => (int) $d->is_active,
            'people_count' => (int) ($people[$d->name] ?? 0), 'position_count' => (int) ($positions[$d->name] ?? 0),
        ])->all();
    }

    /** Names of the departments in use. */
    public function plantDepartments(): array
    {
        return DB::table('departments')->where('is_active', 1)->orderBy('name')->pluck('name')->all();
    }

    /** Add a department, or change one. A new name follows through to people, positions, courses and lessons. */
    public function saveDepartment(?string $id, string $name, string $code = '', string $head = ''): string
    {
        $name = self::tidy($name);
        if ($name === '') {
            throw new InvalidArgumentException('Please enter a department name.');
        }
        $code = substr(strtoupper(trim($code)), 0, 12) ?: self::departmentCode($name);
        $head = trim($head);

        $rows = DB::table('departments')->get(['id', 'name']);
        foreach ($rows as $other) {
            if (mb_strtolower($other->name) === mb_strtolower($name) && $other->id !== $id) {
                throw new InvalidArgumentException("A department called '{$other->name}' already exists.");
            }
        }
        $current = $id ? $rows->firstWhere('id', $id) : null;
        if (! $current) {
            $newId = self::uniqueId('dept', $name, $rows->pluck('id')->all());
            DB::table('departments')->insert(['id' => $newId, 'name' => $name, 'code' => $code, 'head' => $head, 'is_active' => 1]);

            return $newId;
        }

        DB::transaction(function () use ($id, $name, $code, $head, $current) {
            DB::table('departments')->where('id', $id)->update(['name' => $name, 'code' => $code, 'head' => $head]);
            if ($current->name !== $name) {
                foreach (['employees', 'positions', 'training_courses', 'opl_lessons'] as $table) {
                    DB::table($table)->where('department', $current->name)->update(['department' => $name]);
                }
            }
        });
        $this->matrix->forget();

        return (string) $id;
    }

    public function setDepartmentActive(string $id, bool $active): void
    {
        $name = DB::table('departments')->where('id', $id)->value('name');
        if ($name === null) {
            throw new InvalidArgumentException('That department no longer exists.');
        }
        if (! $active) {
            $people = DB::table('employees')->where('department', $name)->where('is_active', 1)->count();
            if ($people) {
                throw new InvalidArgumentException("'$name' still has $people active ".self::people($people).'. Move them to another department first.');
            }
        }
        DB::table('departments')->where('id', $id)->update(['is_active' => $active ? 1 : 0]);
    }

    // ------------------------------------------------------------------ job positions

    /** Every job position, with its head-count and how many skills have a required level. */
    public function positionRecords(): array
    {
        $count = fn ($query) => $query->groupBy('position_id')->selectRaw('position_id, COUNT(*) as n')->pluck('n', 'position_id');
        $active = $count(DB::table('employees')->where('is_active', 1));
        $everyone = $count(DB::table('employees'));
        $required = $count(DB::table('position_requirements'));

        return DB::table('positions')->orderBy('department')->orderBy('title')->get()->map(fn ($p) => (object) [
            'id' => $p->id, 'title' => $p->title, 'department' => (string) $p->department,
            'people_count' => (int) ($active[$p->id] ?? 0), 'in_use' => (bool) ($everyone[$p->id] ?? 0),
            'requirement_count' => (int) ($required[$p->id] ?? 0),
        ])->all();
    }

    public function position(string $id): ?object
    {
        $row = DB::table('positions')->where('id', $id)->first(['id', 'title', 'department']);

        return $row ? (object) ['id' => $row->id, 'title' => $row->title, 'department' => (string) $row->department] : null;
    }

    /** Add a job position (the required levels can be copied from another one), or change one. */
    public function savePosition(?string $id, string $title, string $department, ?string $copyFrom = null): string
    {
        $title = self::tidy($title);
        $department = trim($department);
        if ($title === '') {
            throw new InvalidArgumentException('Please enter a job position title.');
        }
        if (! DB::table('departments')->where('name', $department)->exists()) {
            throw new InvalidArgumentException('Please choose a department from the list.');
        }
        $rows = DB::table('positions')->get(['id', 'title', 'department']);
        foreach ($rows as $other) {
            if (mb_strtolower($other->title) === mb_strtolower($title) && $other->id !== $id) {
                // the table allows a title only once, whatever the department
                throw new InvalidArgumentException("'{$other->title}' already exists in ".($other->department ?: 'another department').'.');
            }
        }
        try {
            if ($id && $rows->contains('id', $id)) {
                DB::table('positions')->where('id', $id)->update(['title' => $title, 'department' => $department]);
                $this->matrix->forget();

                return $id;
            }
            $newId = self::uniqueId('pos', $title, $rows->pluck('id')->all());
            DB::transaction(function () use ($newId, $title, $department, $copyFrom) {
                DB::table('positions')->insert(['id' => $newId, 'title' => $title, 'department' => $department]);
                if ($copyFrom) {
                    foreach (DB::table('position_requirements')->where('position_id', $copyFrom)->get() as $r) {
                        DB::table('position_requirements')->insert(['position_id' => $newId, 'competency_id' => $r->competency_id, 'required_rating' => $r->required_rating]);
                    }
                }
            });
        } catch (QueryException) {
            throw new InvalidArgumentException("'$title' could not be saved because a job position with that title already exists.");
        }

        return $newId;
    }

    /** Set the required level (0 to 5) per skill. null means the skill is not required. */
    public function setPositionRequirements(string $positionId, array $levels): void
    {
        foreach ($levels as $skill => $level) {
            if ($level !== null && ($level < 0 || $level > 5)) {
                throw new InvalidArgumentException("Required level for $skill must be between 0 and 5.");
            }
        }
        if (! DB::table('positions')->where('id', $positionId)->exists()) {
            throw new InvalidArgumentException('That job position no longer exists.');
        }
        $known = DB::table('competencies')->pluck('id')->all();
        foreach (array_keys($levels) as $skill) {
            if (! in_array((string) $skill, $known, true)) {
                throw new InvalidArgumentException("Unknown skill '$skill'.");
            }
        }
        DB::transaction(function () use ($positionId, $levels) {
            foreach ($levels as $skill => $level) {
                DB::table('position_requirements')->where('position_id', $positionId)->where('competency_id', (string) $skill)->delete();
                if ($level !== null) {
                    DB::table('position_requirements')->insert(['position_id' => $positionId, 'competency_id' => (string) $skill, 'required_rating' => (int) $level]);
                }
            }
        });
        $this->matrix->forget();
    }

    public function deletePosition(string $id): void
    {
        $used = DB::table('employees')->where('position_id', $id)->count();
        if ($used) {
            throw new InvalidArgumentException("This job position is assigned to $used ".self::people($used).'. Move them to another position first.');
        }
        DB::transaction(function () use ($id) {
            DB::table('position_requirements')->where('position_id', $id)->delete();
            DB::table('positions')->where('id', $id)->delete();
        });
    }

    // ------------------------------------------------------------------ people

    /** Next free number in the department's series, e.g. EMP/CRU/0106. */
    public function suggestEmployeeNumber(string $department): string
    {
        $code = DB::table('departments')->where('name', $department)->value('code') ?: self::departmentCode($department);
        $prefix = "EMP/$code/";
        $highest = 0;
        foreach (DB::table('employees')->where('employee_number', 'like', $prefix.'%')->pluck('employee_number') as $number) {
            $tail = substr((string) $number, strlen($prefix));
            if ($tail !== '' && ctype_digit($tail)) {
                $highest = max($highest, (int) $tail);
            }
        }

        return $prefix.sprintf('%04d', $highest + 1);
    }

    /** Names that can be picked as someone's supervisor. */
    public function supervisorOptions(): array
    {
        $current = DB::table('employees')->whereNotNull('supervisor')->where('supervisor', '!=', '')->distinct()->pluck('supervisor')->all();
        $covered = mb_strtolower(implode(' | ', $current));
        $names = $current;
        foreach (DB::table('employees')->where('is_active', 1)->orderBy('full_name')->pluck('full_name') as $name) {
            if (! str_contains($covered, mb_strtolower($name))) {
                $names[] = $name;
            }
        }
        $names = array_values(array_unique($names));
        usort($names, fn ($a, $b) => strcmp(mb_strtolower($a), mb_strtolower($b)));

        return $names;
    }

    /** Add a person by hand, or change one. No Active Directory account is needed. */
    public function savePerson(array $data): string
    {
        $id = trim((string) ($data['id'] ?? '')) ?: null;
        $name = self::tidy($data['full_name'] ?? '');
        $department = trim((string) ($data['department'] ?? ''));
        $positionId = trim((string) ($data['position_id'] ?? ''));
        $email = mb_strtolower(trim((string) ($data['email'] ?? ''))) ?: null;
        $supervisor = self::tidy($data['supervisor'] ?? '') ?: null;
        $joined = trim((string) ($data['join_date'] ?? '')) ?: null;
        $number = strtoupper(trim((string) ($data['employee_number'] ?? '')));
        $active = ! empty($data['is_active']) ? 1 : 0;
        $years = trim((string) ($data['years_of_experience'] ?? '')) ?: '0';

        if (! preg_match('/^-?\d+$/', $years)) {
            throw new InvalidArgumentException('Years of experience must be a whole number.');
        }
        if ($name === '') {
            throw new InvalidArgumentException("Please enter the person's full name.");
        }
        if ((int) $years < 0 || (int) $years > 60) {
            throw new InvalidArgumentException('Years of experience must be between 0 and 60.');
        }
        if ($joined && ! self::isDate($joined)) {
            throw new InvalidArgumentException('Date joined is not a valid date.');
        }
        if (! DB::table('departments')->where('name', $department)->where('is_active', 1)->exists()) {
            throw new InvalidArgumentException('Please choose a department from the list.');
        }
        if (! DB::table('positions')->where('id', $positionId)->exists()) {
            throw new InvalidArgumentException('Please choose a job position from the list.');
        }
        if ($number === '') {
            $number = $this->suggestEmployeeNumber($department);
        }
        $clash = DB::table('employees')->where('employee_number', $number)->first(['id', 'full_name']);
        if ($clash && $clash->id !== $id) {
            throw new InvalidArgumentException("Employee number $number is already used by {$clash->full_name}.");
        }
        if ($email) {
            $clash = DB::table('employees')->where('email', $email)->first(['id', 'full_name']);
            if ($clash && $clash->id !== $id) {
                throw new InvalidArgumentException("The e-mail $email is already used by {$clash->full_name}.");
            }
        }

        $row = ['employee_number' => $number, 'full_name' => $name, 'email' => $email, 'department' => $department, 'position_id' => $positionId,
            'supervisor' => $supervisor, 'join_date' => $joined, 'years_of_experience' => (int) $years, 'is_active' => $active];
        $this->matrix->forget();
        if ($id && DB::table('employees')->where('id', $id)->exists()) {
            DB::table('employees')->where('id', $id)->update($row);

            return $id;
        }
        $newId = self::uniqueId('emp', preg_replace('#^EMP/#', '', $number), DB::table('employees')->pluck('id')->all());
        DB::table('employees')->insert(['id' => $newId] + $row);

        return $newId;
    }

    /** Switch a person off (they left or moved) or on again. Their history is kept. */
    public function setPersonActive(string $id, bool $active): void
    {
        if (! DB::table('employees')->where('id', $id)->update(['is_active' => $active ? 1 : 0])
            && ! DB::table('employees')->where('id', $id)->exists()) {
            throw new InvalidArgumentException('That person no longer exists.');
        }
        $this->matrix->forget();
    }

    // ------------------------------------------------------------------ training setup

    public function courses(bool $activeOnly = false): array
    {
        return DB::table('training_courses as tc')->leftJoin('competencies as c', 'c.id', '=', 'tc.competency_id')
            ->when($activeOnly, fn ($q) => $q->where('tc.is_active', 1))
            ->orderBy('tc.course_code')->get(['tc.*', 'c.name as competency_name'])
            ->each(fn ($c) => $c->duration_hours = (int) ($c->duration_hours ?: 8))->all();
    }

    /** Add a course to the catalog, or change the one with the same code. */
    public function saveCourse(array $data): string
    {
        $code = strtoupper(trim((string) ($data['course_code'] ?? '')));
        $title = trim((string) ($data['title'] ?? ''));
        if ($code === '' || $title === '') {
            throw new InvalidArgumentException('A course needs a code and a title.');
        }
        $hours = (int) ($data['duration_hours'] ?? 8);
        if ($hours < 1 || $hours > 1000) {
            throw new InvalidArgumentException('The course duration must be at least 1 hour.');
        }
        $id = trim((string) ($data['id'] ?? '')) ?: 'trn-'.str_replace(' ', '-', strtolower($code));
        $row = ['title' => $title, 'competency_id' => ($data['competency_id'] ?? null) ?: null, 'department' => ($data['department'] ?? null) ?: null,
            'provider' => ($data['provider'] ?? null) ?: null, 'duration_hours' => $hours, 'is_active' => 1];

        $existing = DB::table('training_courses')->where('id', $id)->orWhere('course_code', $code)->value('id');
        if ($existing) {
            DB::table('training_courses')->where('id', $existing)->update($row);

            return $existing;
        }
        DB::table('training_courses')->insert(['id' => $id, 'course_code' => $code] + $row);

        return $id;
    }

    public function deactivateCourse(string $id): void
    {
        DB::table('training_courses')->where('id', $id)->update(['is_active' => 0]);
    }

    /** The training log, newest first, with each person's name and department. */
    public function trainingRecords(): array
    {
        return DB::table('training_records as tr')->join('employees as e', 'e.id', '=', 'tr.employee_id')
            ->orderByDesc('tr.completion_date')->orderByDesc('tr.created_at')
            ->get(['tr.*', 'e.full_name as employee_name', 'e.employee_number', 'e.department'])->all();
    }

    /** Schedule a course for a person, or record one already done. */
    public function assignTraining(array $data): string
    {
        $today = now();
        $employee = trim((string) ($data['employee_id'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        $date = trim((string) ($data['completion_date'] ?? '')) ?: $today->toDateString();
        $status = trim((string) ($data['status'] ?? '')) ?: 'Scheduled';
        if (! DB::table('employees')->where('id', $employee)->exists()) {
            throw new InvalidArgumentException('Please choose a person.');
        }
        if ($title === '') {
            throw new InvalidArgumentException('Please enter the course title.');
        }
        if (! self::isDate($date)) {
            throw new InvalidArgumentException('The target date is not a valid date.');
        }
        if (! in_array($status, self::TRAINING_STATUSES, true)) {
            throw new InvalidArgumentException('Please choose a status from the list.');
        }
        $id = 'trn-rec-'.(int) (microtime(true) * 1000);
        while (DB::table('training_records')->where('id', $id)->exists()) {
            $id .= '1';
        }
        DB::table('training_records')->insert([
            'id' => $id, 'employee_id' => $employee, 'title' => $title, 'provider' => trim((string) ($data['provider'] ?? '')) ?: null,
            'completion_date' => $date, 'status' => $status,
            'reassessment_cycle' => trim((string) ($data['reassessment_cycle'] ?? '')) ?: $today->year.' Q'.$today->quarter.' Review',
        ]);
        $this->matrix->forget();

        return $id;
    }

    public function updateTrainingStatus(string $recordId, string $status, ?string $date = null): void
    {
        if (! in_array($status, self::TRAINING_STATUSES, true)) {
            throw new InvalidArgumentException('Please choose a status from the list.');
        }
        if ($date !== null && $date !== '' && ! self::isDate($date)) {
            throw new InvalidArgumentException('The date is not a valid date.');
        }
        $changed = DB::table('training_records')->where('id', $recordId)->update(array_filter(['status' => $status, 'completion_date' => $date ?: null]));
        if (! $changed && ! DB::table('training_records')->where('id', $recordId)->exists()) {
            throw new InvalidArgumentException('That training record no longer exists.');
        }
        $this->matrix->forget();
    }

    // ------------------------------------------------------------------ overview

    /** Counts for the top of Plant Setup, plus anything that still needs fixing. */
    public function checklist(): object
    {
        return (object) [
            'departments' => DB::table('departments')->where('is_active', 1)->count(),
            'positions' => DB::table('positions')->count(),
            'people' => DB::table('employees')->where('is_active', 1)->count(),
            'warnings' => $this->matrix->setupWarnings(),
        ];
    }

    /** What the IT / System page shows about the database. */
    public function databaseStats(): object
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $name = (string) $connection->getDatabaseName();
        $stats = ['engine' => $driver, 'engine_display' => ['sqlite' => 'SQLite 3', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'][$driver] ?? ucfirst($driver),
            'file' => null, 'filename' => $name, 'path' => $name, 'size_formatted' => 'Managed on the database server'];
        if ($driver === 'sqlite') {
            $size = is_file($name) ? filesize($name) : 0;
            $stats = ['file' => is_file($name) ? $name : null, 'filename' => basename($name),
                'size_formatted' => $size > 1048576 ? sprintf('%.2f MB', $size / 1048576) : sprintf('%.1f KB', $size / 1024)] + $stats;
        } else {
            $stats['path'] = $connection->getConfig('host').':'.$connection->getConfig('port')." ($name)";
            $stats['filename'] = $stats['engine_display'].': '.$name;
        }
        foreach (['employees', 'competencies', 'positions', 'assessments'] as $table) {
            $stats[$table.'_count'] = DB::table($table)->count();
        }

        return (object) $stats;
    }
}
