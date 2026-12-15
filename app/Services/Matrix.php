<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/** Reads and writes the matrix data: people, their skill profile and assessments. */
class Matrix
{
    /** Profiles looked up during this request, so a page never builds the same one twice. */
    protected array $profiles = [];

    protected function employeeQuery()
    {
        return DB::table('employees as e')
            ->join('positions as p', 'p.id', '=', 'e.position_id')
            ->select('e.*', 'p.title as position_title');
    }

    /** Active people, by employee number. */
    public function employees(?string $department = null): Collection
    {
        return $this->employeeQuery()
            ->where('e.is_active', 1)
            ->when($department, fn ($q) => $q->where('e.department', $department))
            ->orderBy('e.employee_number')
            ->get();
    }

    /** Everyone, including people switched off. */
    public function allEmployees(): Collection
    {
        return $this->employeeQuery()->orderBy('e.employee_number')->get();
    }

    public function employee(string $id): ?object
    {
        return $this->employeeQuery()->where('e.id', $id)->first();
    }

    /** Departments that have at least one active person. */
    public function departments(): array
    {
        return DB::table('employees')->where('is_active', 1)->whereNotNull('department')->where('department', '!=', '')
            ->distinct()->orderBy('department')->pluck('department')->all();
    }

    public function competencies(bool $activeOnly = true): Collection
    {
        return DB::table('competencies')
            ->when($activeOnly, fn ($q) => $q->where('is_active', 1))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** competency id => required level, for one job position. */
    public function positionRequirements(string $positionId): array
    {
        return DB::table('position_requirements')->where('position_id', $positionId)
            ->pluck('required_rating', 'competency_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Everything the profile page needs for one person, or null if there is no such person.
     *
     * The skill list is every skill the job requires plus every skill the person has
     * been rated on, minus skills a supervisor removed for this person.
     */
    public function profile(string $employeeId): ?object
    {
        if (array_key_exists($employeeId, $this->profiles)) {
            return $this->profiles[$employeeId];
        }
        $employee = $this->employee($employeeId);
        if (! $employee) {
            return $this->profiles[$employeeId] = null;
        }

        $requirements = $this->positionRequirements($employee->position_id);
        $ratings = DB::table('employee_current_scores')->where('employee_id', $employeeId)
            ->pluck('rating', 'competency_id')->map(fn ($v) => (int) $v)->all();
        $excluded = DB::table('employee_excluded_competencies')->where('employee_id', $employeeId)
            ->pluck('competency_id')->all();
        $competencies = $this->competencies()->keyBy('id');

        $ids = array_diff(array_unique([...array_keys($requirements), ...array_keys($ratings)]), $excluded);
        $ids = array_filter($ids, fn ($id) => $competencies->has($id));
        usort($ids, fn ($a, $b) => [(int) $competencies[$a]->sort_order, $a] <=> [(int) $competencies[$b]->sort_order, $b]);

        $scores = [];
        foreach ($ids as $id) {
            // no requirement for this job => 0, so it never counts as a gap
            $scores[] = Scoring::score($id, $competencies[$id]->name, $competencies[$id]->category,
                $requirements[$id] ?? 0, $ratings[$id] ?? null);
        }
        $gaps = Scoring::analyseGaps($scores);

        return $this->profiles[$employeeId] = (object) [
            'employee' => $employee,
            'scores' => $scores,
            'gaps' => $gaps,
            'overall' => Scoring::overall(
                array_map(fn ($s) => $s->rating_score, $scores),
                array_map(fn ($s) => $s->required_score > 0, $scores),
            ),
            'action_items' => array_values(array_filter($gaps, fn ($g) => $g->is_actionable)),
            'assessments' => DB::table('assessments')->where('employee_id', $employeeId)
                ->orderByDesc('assessment_date')->get()->all(),
            'training' => DB::table('training_records')->where('employee_id', $employeeId)
                ->orderByDesc('completion_date')->get()->all(),
        ];
    }

    /** Forget cached profiles (after a save). */
    public function forget(): void
    {
        $this->profiles = [];
    }

    /**
     * Save an assessment and refresh the person's current scores, all or nothing.
     *
     * @param  array<string,int>  $ratings  competency id => 0..5
     */
    public function recordAssessment(string $employeeId, string $assessor, string $cycle, ?string $date, array $ratings, ?string $remarks = null): string
    {
        if (! $ratings) {
            throw new InvalidArgumentException('An assessment must contain at least one skill rating.');
        }
        foreach ($ratings as $rating) {
            Scoring::validate($rating);
        }
        if (! DB::table('employees')->where('id', $employeeId)->exists()) {
            throw new RuntimeException("Employee $employeeId not found.");
        }
        $known = DB::table('competencies')->where('is_active', 1)->pluck('id')->all();
        $unknown = array_diff(array_map('strval', array_keys($ratings)), $known);
        if ($unknown) {
            sort($unknown);
            throw new InvalidArgumentException('Unknown or inactive skills: '.implode(', ', $unknown));
        }

        $total = array_sum($ratings);
        $maximum = count($ratings) * Scoring::MAX_RATING;
        $id = 'ass-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);

        DB::transaction(function () use ($id, $employeeId, $assessor, $cycle, $date, $ratings, $remarks, $total, $maximum) {
            DB::table('assessments')->insert([
                'id' => $id,
                'employee_id' => $employeeId,
                'cycle_name' => $cycle,
                'assessment_date' => $date ?: today()->toDateString(),
                'assessor_name' => $assessor,
                'total_rating' => $total,
                'max_possible_rating' => $maximum,
                'overall_percentage' => round($total / $maximum * 100, 2),
                'remarks' => $remarks,
            ]);
            $now = now()->format('Y-m-d H:i:s');
            foreach ($ratings as $competencyId => $rating) {
                $percentage = Scoring::percentage($rating);
                DB::table('assessment_scores')->insert([
                    'assessment_id' => $id, 'competency_id' => (string) $competencyId, 'rating' => $rating, 'percentage' => $percentage,
                ]);
                DB::table('employee_current_scores')->updateOrInsert(
                    ['employee_id' => $employeeId, 'competency_id' => (string) $competencyId],
                    ['rating' => $rating, 'percentage' => $percentage, 'assessment_id' => $id, 'updated_at' => $now],
                );
            }
        });
        $this->forget();

        return $id;
    }

    /**
     * Update which skills are on one person's list: $removed come off (and lose their
     * current score), $present are back on the list if they were removed earlier.
     */
    public function syncExclusions(string $employeeId, array $removed, array $present): void
    {
        DB::transaction(function () use ($employeeId, $removed, $present) {
            foreach ($removed as $competencyId) {
                DB::table('employee_excluded_competencies')->insertOrIgnore(['employee_id' => $employeeId, 'competency_id' => $competencyId]);
                DB::table('employee_current_scores')->where('employee_id', $employeeId)->where('competency_id', $competencyId)->delete();
            }
            if ($present) {
                DB::table('employee_excluded_competencies')->where('employee_id', $employeeId)->whereIn('competency_id', $present)->delete();
            }
        });
        $this->forget();
    }

    /** Training exercises given to people, newest first. Pass an employee id for one person, or one assignment id. */
    public function assignments(?string $employeeId = null, ?string $assignmentId = null): array
    {
        return DB::table('exercise_assignments as a')
            ->join('exercises as x', 'x.id', '=', 'a.exercise_id')
            ->join('competencies as c', 'c.id', '=', 'x.competency_id')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->when($employeeId, fn ($q) => $q->where('a.employee_id', $employeeId))
            ->when($assignmentId, fn ($q) => $q->where('a.id', $assignmentId))
            ->orderByDesc('a.created_at')->orderBy('a.id')
            ->get(['a.id', 'a.exercise_id', 'a.employee_id', 'e.full_name as employee_name', 'a.assigned_by', 'a.due_date',
                'a.status', 'a.score', 'a.attempts', 'a.completed_at', 'x.title', 'x.kind', 'x.pass_mark',
                'x.competency_id', 'c.name as competency_name'])
            ->all();
    }

    /** Skills a supervisor told people to complete. Pass an id for one person. */
    public function skillAssignments(?string $employeeId = null): array
    {
        return DB::table('skill_assignments as s')
            ->join('employees as e', 'e.id', '=', 's.employee_id')
            ->join('competencies as c', 'c.id', '=', 's.competency_id')
            ->where('e.is_active', 1)
            ->when($employeeId, fn ($q) => $q->where('s.employee_id', $employeeId))
            ->orderBy('e.full_name')->orderBy('c.sort_order')->orderBy('c.name')
            ->get(['s.id', 's.employee_id', 'e.full_name as employee_name', 'e.department', 's.competency_id',
                'c.name as competency_name', 'c.category', 's.assigned_by', 's.due_date'])
            ->all();
    }

    /** Plant Setup items an administrator still has to fix: [{tab, text}]. */
    public function setupWarnings(): array
    {
        $people = $this->allEmployees()->where('is_active', 1)->values();
        $activeDepartments = DB::table('departments')->where('is_active', 1)->pluck('name')->all();
        $names = fn (Collection $rows, string $field) => $rows->take(3)->pluck($field)->implode(', ').($rows->count() > 3 ? '...' : '');
        $warnings = [];

        $noSupervisor = $people->filter(fn ($e) => trim((string) $e->supervisor) === '')->values();
        if ($noSupervisor->count()) {
            $warnings[] = ['tab' => 'employee-setup', 'text' => $noSupervisor->count().' '
                .($noSupervisor->count() === 1 ? 'person has' : 'people have').' no supervisor: '.$names($noSupervisor, 'full_name')];
        }
        $lost = $people->filter(fn ($e) => ! in_array($e->department, $activeDepartments, true))->values();
        if ($lost->count()) {
            $warnings[] = ['tab' => 'employee-setup', 'text' => $lost->count().' '
                .($lost->count() === 1 ? 'person is' : 'people are').' in a department that is not active: '.$names($lost, 'full_name')];
        }
        $blank = DB::table('positions as p')
            ->whereNotExists(fn ($q) => $q->from('position_requirements as r')->whereColumn('r.position_id', 'p.id'))
            ->orderBy('p.department')->orderBy('p.title')->get();
        if ($blank->count()) {
            $warnings[] = ['tab' => 'positions', 'text' => $blank->count().' job position'.($blank->count() === 1 ? '' : 's')
                .' with no required skill levels: '.$names($blank, 'title')];
        }

        return $warnings;
    }
}
