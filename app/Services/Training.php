<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Assigned skills, training exercises and One Point Lessons.
 * A problem the person can fix (missing title, bad date...) is an InvalidArgumentException
 * whose message is shown to them as it is.
 */
class Training
{
    public function __construct(protected Access $access, protected Matrix $matrix) {}

    public static function newId(string $prefix): string
    {
        return $prefix.'-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
    }

    /** '' and null are "no date"; anything else must be a real YYYY-MM-DD date. */
    public static function cleanDate(?string $date): ?string
    {
        $date = trim((string) $date);
        if ($date === '') {
            return null;
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('The due date is not a valid date.');
        }

        return $date;
    }

    /** Who this supervisor may assign to: their own team, or everyone if they have none. */
    public function peopleInScope(array $user): Collection
    {
        $everyone = $this->matrix->employees();
        $team = $everyone->filter(fn ($e) => $this->access->supervises($user, $e))->values();

        return $team->isNotEmpty() ? $team : $everyone;
    }

    // ------------------------------------------------------------------ assigned skills

    /** One person's assigned skills with where each one stands. */
    public function skillItems(string $employeeId): array
    {
        $skills = $this->matrix->skillAssignments($employeeId);
        $profile = $skills ? $this->matrix->profile($employeeId) : null;
        if (! $profile) {
            return [];
        }

        return TaskRules::skillProgress($skills, $this->matrix->assignments($employeeId), $profile, \Carbon\CarbonImmutable::today());
    }

    /**
     * Tell people which skills they must complete. A skill a person already has only gets
     * its due date updated. Every active exercise for an assigned skill is handed to the
     * person as well, so they have something to do straight away.
     *
     * @return array{created:int, updated:int, exercises:int}
     */
    public function assignSkills(array $employeeIds, array $competencyIds, string $assignedBy, ?string $dueDate): array
    {
        $dueDate = self::cleanDate($dueDate);
        $employeeIds = array_values(array_unique(array_map('strval', $employeeIds)));
        $competencyIds = array_values(array_unique(array_map('strval', $competencyIds)));
        if (! $employeeIds) {
            throw new InvalidArgumentException('Please tick at least one person.');
        }
        if (! $competencyIds) {
            throw new InvalidArgumentException('Please tick at least one skill.');
        }

        $known = DB::table('employees')->where('is_active', 1)->whereIn('id', $employeeIds)->pluck('id')->all();
        $people = array_values(array_filter($employeeIds, fn ($id) => in_array($id, $known, true)));
        $known = DB::table('competencies')->whereIn('id', $competencyIds)->pluck('id')->all();
        $skills = array_values(array_filter($competencyIds, fn ($id) => in_array($id, $known, true)));

        $created = $updated = 0;
        DB::transaction(function () use ($people, $skills, $assignedBy, $dueDate, &$created, &$updated) {
            foreach ($people as $employeeId) {
                foreach ($skills as $competencyId) {
                    $existing = DB::table('skill_assignments')->where('employee_id', $employeeId)->where('competency_id', $competencyId)->value('id');
                    if ($existing) {
                        DB::table('skill_assignments')->where('id', $existing)->update(['due_date' => $dueDate, 'assigned_by' => $assignedBy]);
                        $updated++;
                    } else {
                        DB::table('skill_assignments')->insert(['id' => self::newId('skl'), 'employee_id' => $employeeId,
                            'competency_id' => $competencyId, 'assigned_by' => $assignedBy, 'due_date' => $dueDate]);
                        $created++;
                    }
                }
            }
        });

        // do not hand an exercise out again to someone who already passed it
        $passed = DB::table('exercise_assignments')->where('status', 'passed')->get(['exercise_id', 'employee_id'])
            ->map(fn ($r) => $r->exercise_id.'|'.$r->employee_id)->all();
        $exercises = 0;
        foreach ($skills as $competencyId) {
            foreach (DB::table('exercises')->where('competency_id', $competencyId)->where('is_active', 1)->pluck('id') as $exerciseId) {
                $todo = array_values(array_filter($people, fn ($id) => ! in_array($exerciseId.'|'.$id, $passed, true)));
                if ($todo) {
                    $exercises += $this->assignExercise($exerciseId, $todo, $assignedBy, $dueDate);
                }
            }
        }
        $this->matrix->forget();

        return ['created' => $created, 'updated' => $updated, 'exercises' => $exercises];
    }

    /** Take an assigned skill off a person. Returns the person's id, or null if it was not found. */
    public function removeSkillAssignment(string $id): ?string
    {
        $owner = DB::table('skill_assignments')->where('id', $id)->value('employee_id');
        if ($owner !== null) {
            DB::table('skill_assignments')->where('id', $id)->delete();
        }

        return $owner;
    }

    // ------------------------------------------------------------------ exercises

    /** Exercises with how many questions they have and how many people got and passed them. */
    public function exercises(bool $activeOnly = true): array
    {
        $rows = DB::table('exercises as x')->join('competencies as c', 'c.id', '=', 'x.competency_id')
            ->when($activeOnly, fn ($q) => $q->where('x.is_active', 1))
            ->orderBy('c.name')->orderBy('x.title')
            ->get(['x.id', 'x.title', 'x.competency_id', 'c.name as competency_name', 'x.kind', 'x.pass_mark', 'x.created_by', 'x.is_active'])
            ->all();
        $count = fn (string $table, ?string $status = null) => DB::table($table)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->selectRaw('exercise_id, count(*) as n')->groupBy('exercise_id')->pluck('n', 'exercise_id');
        $questions = $count('exercise_questions');
        $assigned = $count('exercise_assignments');
        $passed = $count('exercise_assignments', 'passed');
        foreach ($rows as $row) {
            $row->created_by = (string) $row->created_by;
            $row->is_active = (int) $row->is_active;
            $row->question_count = (int) ($questions[$row->id] ?? 0);
            $row->assigned_count = (int) ($assigned[$row->id] ?? 0);
            $row->passed_count = (int) ($passed[$row->id] ?? 0);
        }

        return $rows;
    }

    /** One exercise with its questions; each question has options [[letter, text], ...]. */
    public function exercise(string $id): ?object
    {
        $exercise = DB::table('exercises as x')->join('competencies as c', 'c.id', '=', 'x.competency_id')->where('x.id', $id)
            ->first(['x.id', 'x.title', 'x.competency_id', 'c.name as competency_name', 'x.kind', 'x.instructions', 'x.pass_mark', 'x.created_by', 'x.is_active']);
        if (! $exercise) {
            return null;
        }
        $exercise->instructions = (string) $exercise->instructions;
        $exercise->questions = DB::table('exercise_questions')->where('exercise_id', $id)->orderBy('position')->get()
            ->map(function ($q) {
                $options = [];
                foreach (['a', 'b', 'c', 'd'] as $letter) {
                    if ((string) $q->{"option_$letter"} !== '') {
                        $options[] = [$letter, $q->{"option_$letter"}];
                    }
                }

                return (object) ['id' => $q->id, 'position' => (int) $q->position, 'question' => $q->question, 'correct' => $q->correct, 'options' => $options];
            })->all();

        return $exercise;
    }

    /**
     * Create a training exercise for one skill. kind is 'read' or 'quiz'.
     *
     * @param  array<array{question:string,a:string,b:string,c:string,d:string,correct:string}>  $questions
     */
    public function saveExercise(array $data, array $questions = []): string
    {
        $title = trim((string) preg_replace('/\s+/', ' ', (string) ($data['title'] ?? '')));
        $kind = strtolower(trim((string) ($data['kind'] ?? '')));
        $competencyId = trim((string) ($data['competency_id'] ?? ''));
        $instructions = trim((string) ($data['instructions'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('Please give the exercise a title.');
        }
        if (! in_array($kind, ['read', 'quiz'], true)) {
            throw new InvalidArgumentException('Please choose the type of exercise.');
        }
        $mark = trim((string) ($data['pass_mark'] ?? '')) ?: '80';
        if (! preg_match('/^-?\d+$/', $mark)) {
            throw new InvalidArgumentException('The pass mark must be a number.');
        }
        $passMark = (int) $mark;
        if ($passMark < 1 || $passMark > 100) {
            throw new InvalidArgumentException('The pass mark must be between 1 and 100.');
        }
        if ($kind === 'read' && $instructions === '') {
            throw new InvalidArgumentException('Please write what the person should read or do.');
        }
        $clean = [];
        if ($kind === 'quiz') {
            foreach (array_values($questions) as $index => $q) {
                $number = $index + 1;
                $text = trim((string) ($q['question'] ?? ''));
                $options = [];
                foreach (['a', 'b', 'c', 'd'] as $letter) {
                    $options[$letter] = trim((string) ($q[$letter] ?? ''));
                }
                $correct = strtolower(trim((string) ($q['correct'] ?? '')));
                if ($text === '') {
                    throw new InvalidArgumentException("Question $number has no text.");
                }
                if ($options['a'] === '' || $options['b'] === '') {
                    throw new InvalidArgumentException("Question $number needs at least answers A and B.");
                }
                if (! isset($options[$correct]) || $options[$correct] === '') {
                    throw new InvalidArgumentException("Question $number: please mark which answer is correct.");
                }
                $clean[] = [$text, $options['a'], $options['b'], $options['c'] ?: null, $options['d'] ?: null, $correct];
            }
            if (! $clean) {
                throw new InvalidArgumentException('A quiz needs at least one question.');
            }
        }
        if (! DB::table('competencies')->where('id', $competencyId)->exists()) {
            throw new InvalidArgumentException('Please choose the skill this exercise is for.');
        }

        $id = self::newId('ex');
        DB::transaction(function () use ($id, $title, $competencyId, $kind, $instructions, $passMark, $data, $clean) {
            DB::table('exercises')->insert(['id' => $id, 'title' => $title, 'competency_id' => $competencyId, 'kind' => $kind,
                'instructions' => $instructions, 'pass_mark' => $passMark, 'created_by' => $data['created_by'] ?? null, 'is_active' => 1]);
            foreach ($clean as $index => [$text, $a, $b, $c, $d, $correct]) {
                DB::table('exercise_questions')->insert(['id' => self::newId('q'), 'exercise_id' => $id, 'position' => $index + 1,
                    'question' => $text, 'option_a' => $a, 'option_b' => $b, 'option_c' => $c, 'option_d' => $d, 'correct' => $correct]);
            }
        });

        return $id;
    }

    public function setExerciseActive(string $id, bool $active): void
    {
        DB::table('exercises')->where('id', $id)->update(['is_active' => $active ? 1 : 0]);
    }

    /** Give an exercise to people. Anyone who already has it open is skipped. Returns how many got it. */
    public function assignExercise(string $exerciseId, array $employeeIds, string $assignedBy, ?string $dueDate): int
    {
        $dueDate = self::cleanDate($dueDate);
        if (! DB::table('exercises')->where('id', $exerciseId)->where('is_active', 1)->exists()) {
            throw new InvalidArgumentException('That exercise is no longer available.');
        }
        $created = 0;
        foreach (array_unique(array_map('strval', $employeeIds)) as $employeeId) {
            if (! DB::table('employees')->where('id', $employeeId)->where('is_active', 1)->exists()) {
                continue;
            }
            $open = DB::table('exercise_assignments')->where('exercise_id', $exerciseId)->where('employee_id', $employeeId)
                ->where('status', '!=', 'passed')->exists();
            if ($open) {
                continue;
            }
            DB::table('exercise_assignments')->insert(['id' => self::newId('asg'), 'exercise_id' => $exerciseId, 'employee_id' => $employeeId,
                'assigned_by' => $assignedBy, 'due_date' => $dueDate, 'status' => 'assigned', 'attempts' => 0]);
            $created++;
        }

        return $created;
    }

    public function assignment(string $id): ?object
    {
        foreach ($this->matrix->assignments(null, $id) as $assignment) {
            return $assignment;
        }

        return null;
    }

    /**
     * Record one attempt. Returns the updated assignment; ->review lists which quiz answers were right.
     *
     * @param  array<string,string>  $answers  question id => letter
     */
    public function submitAssignment(string $id, array $answers = [], bool $confirmed = false): object
    {
        $assignment = $this->assignment($id);
        if (! $assignment) {
            throw new InvalidArgumentException('That exercise is no longer assigned.');
        }
        if ($assignment->status === 'passed') {
            throw new InvalidArgumentException('This exercise is already completed.');
        }
        $review = [];
        if ($assignment->kind === 'read') {
            if (! $confirmed) {
                throw new InvalidArgumentException('Please tick the box to confirm you have read and understood it.');
            }
            [$score, $passed] = [100, true];
        } else {
            $questions = $this->exercise($assignment->exercise_id)->questions;
            $answers = array_map(fn ($v) => strtolower(trim((string) $v)), $answers);
            $missing = array_map(fn ($q) => $q->position, array_filter($questions, fn ($q) => ($answers[$q->id] ?? '') === ''));
            if ($missing) {
                throw new InvalidArgumentException('Please answer every question. Not answered: '.implode(', ', $missing).'.');
            }
            $right = 0;
            foreach ($questions as $q) {
                $ok = $answers[$q->id] === $q->correct;
                $right += $ok ? 1 : 0;
                $review[] = (object) ['position' => $q->position, 'question' => $q->question, 'correct' => $ok];
            }
            // same rounding as the Python system (halves go to the even number)
            $score = $questions ? (int) round(100 * $right / count($questions), 0, PHP_ROUND_HALF_EVEN) : 0;
            $passed = $score >= (int) $assignment->pass_mark;
        }

        $today = today();
        DB::transaction(function () use ($id, $assignment, $passed, $score, $today) {
            DB::table('exercise_assignments')->where('id', $id)->update([
                'status' => $passed ? 'passed' : 'failed', 'score' => $score,
                'attempts' => DB::raw('attempts + 1'), 'completed_at' => $passed ? $today->toDateString() : null,
            ]);
            if ($passed) {
                // show it in the person's Training History
                $result = $assignment->kind === 'read' ? 'Read and confirmed' : "Quiz passed, $score%";
                DB::table('training_records')->insert([
                    'id' => self::newId('trn-rec'), 'employee_id' => $assignment->employee_id,
                    'title' => "{$assignment->title} ({$assignment->competency_name})", 'provider' => "Exercise: $result",
                    'completion_date' => $today->toDateString(), 'status' => 'Completed',
                    'reassessment_cycle' => $today->year.' Q'.(intdiv($today->month - 1, 3) + 1).' Review',
                ]);
            }
        });
        $this->matrix->forget();

        $updated = $this->assignment($id) ?? $assignment;
        $updated->review = $review;

        return $updated;
    }

    // ------------------------------------------------------------------ One Point Lessons

    protected function oplQuery()
    {
        return DB::table('opl_lessons as o')->leftJoin('competencies as c', 'c.id', '=', 'o.competency_id')
            ->select('o.*', 'c.name as competency_name');
    }

    public function oplLessons(bool $activeOnly = true): array
    {
        return $this->oplQuery()->when($activeOnly, fn ($q) => $q->where('o.is_active', 1))->orderBy('o.opl_number')->get()
            ->each(fn ($o) => $o->icon = $o->icon ?: '📋')->all();
    }

    /** By id or by OPL number. */
    public function oplLesson(string $key): ?object
    {
        $lesson = $this->oplQuery()->where(fn ($q) => $q->where('o.id', $key)->orWhere('o.opl_number', strtoupper($key)))->first();
        if ($lesson) {
            $lesson->icon = $lesson->icon ?: '📋';
        }

        return $lesson;
    }

    /** Create a lesson, or update the one with the same id or OPL number. Returns its id. */
    public function saveOplLesson(array $data): string
    {
        $number = strtoupper(trim((string) ($data['opl_number'] ?? '')));
        $title = trim((string) ($data['title'] ?? ''));
        if ($number === '' || $title === '') {
            throw new InvalidArgumentException('An OPL needs a number and a title.');
        }
        $id = ($data['id'] ?? null) ?: 'opl-'.str_replace(' ', '-', strtolower($number));
        $fields = [
            'title' => $title,
            'opl_type' => ($data['opl_type'] ?? null) ?: 'Basic Knowledge',
            'competency_id' => ($data['competency_id'] ?? null) ?: null,
            'department' => $data['department'] ?? null,
            'equipment_name' => $data['equipment_name'] ?? null,
            'author_name' => ($data['author_name'] ?? null) ?: 'Hume Maintenance Supervisor',
            'summary_points' => trim((string) ($data['summary_points'] ?? '')),
            'safety_precautions' => $data['safety_precautions'] ?? null,
            'icon' => ($data['icon'] ?? null) ?: '📋',
            'is_active' => 1,
        ];
        $existing = DB::table('opl_lessons')->where('id', $id)->orWhere('opl_number', $number)->value('id');
        if ($existing) {
            DB::table('opl_lessons')->where('id', $existing)->update($fields);

            return $existing;
        }
        DB::table('opl_lessons')->insert(['id' => $id, 'opl_number' => $number] + $fields);

        return $id;
    }

    public function deactivateOplLesson(string $id): void
    {
        DB::table('opl_lessons')->where('id', $id)->update(['is_active' => 0]);
    }
}
