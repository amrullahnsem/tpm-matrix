<?php

namespace App\Http\Controllers;

use App\Services\Matrix;
use App\Services\TaskBoard;
use App\Services\Training;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Assigned skills: the supervisor ticks people and skills; each person sees them under My Skills. */
class SkillController extends Controller
{
    public function __construct(protected Matrix $matrix, protected Training $training, protected TaskBoard $board) {}

    public function index(Request $request)
    {
        $people = $this->training->peopleInScope(tpm_user() ?? []);
        $departments = $people->pluck('department')->filter()->unique()->sort()->values()->all();
        $dept = (string) $request->query('dept', '');
        if (! in_array($dept, $departments, true)) {
            $dept = count($departments) === 1 ? $departments[0] : '';
        }
        $inDept = $dept !== '' ? $people->where('department', $dept)->values() : collect();

        $exerciseCount = [];
        foreach ($this->training->exercises() as $x) {
            $exerciseCount[$x->competency_id] = ($exerciseCount[$x->competency_id] ?? 0) + 1;
        }
        $rows = [];
        $assignedCount = [];
        foreach ($inDept as $person) {
            $items = $this->training->skillItems($person->id);
            $assignedCount[$person->id] = count($items);
            if ($items) {
                $rows[] = ['person' => $person, 'items' => $items, 'done' => count(array_filter($items, fn ($i) => $i->state === 'passed'))];
            }
        }

        return view('skills_assign', [
            'departments' => $departments,
            'dept' => $dept,
            'people' => $inDept,
            'assignedCount' => $assignedCount,
            'categories' => $this->matrix->competencies()->groupBy('category'),
            'exerciseCount' => $exerciseCount,
            'rows' => $rows,
            'defaultDue' => today()->addDays(30)->toDateString(),
            'today' => today()->toDateString(),
            'message' => $request->query('msg'),
            'error' => $request->query('err'),
        ]);
    }

    public function assign(Request $request)
    {
        $dept = (string) $request->post('dept', '');
        $back = ['dept' => $dept];
        $allowed = $this->training->peopleInScope(tpm_user() ?? [])->pluck('id')->all();
        $chosen = array_values(array_intersect(array_map('strval', (array) $request->post('employee_ids', [])), $allowed));
        try {
            $result = $this->training->assignSkills($chosen, (array) $request->post('competency_ids', []),
                $this->signedInName(), (string) $request->post('due_date', ''));
        } catch (InvalidArgumentException $problem) {
            return $this->goTo('/skills', err: $problem->getMessage(), query: $back);
        }
        $this->board->forget();

        $msg = $result['created'].' skill assignment'.($result['created'] === 1 ? '' : 's').' added for '
            .count($chosen).' '.(count($chosen) === 1 ? 'person' : 'people').'.';
        if ($result['updated']) {
            $msg .= " {$result['updated']} already assigned (due date updated).";
        }
        if ($result['exercises']) {
            $msg .= " {$result['exercises']} exercise".($result['exercises'] === 1 ? '' : 's').' sent to My Tasks.';
        }

        return $this->goTo('/skills', $msg, query: $back);
    }

    public function remove(Request $request)
    {
        $back = ['dept' => (string) $request->post('dept', '')];
        $id = (string) $request->post('id', '');
        $allowed = $this->training->peopleInScope(tpm_user() ?? [])->pluck('id')->all();
        $owner = DB::table('skill_assignments')->where('id', $id)->value('employee_id');
        if ($owner === null || ! in_array($owner, $allowed, true)) {
            return $this->goTo('/skills', err: 'That assigned skill was not found.', query: $back);
        }
        $this->training->removeSkillAssignment($id);
        $this->board->forget();

        return $this->goTo('/skills', 'Skill removed from that person.', query: $back);
    }

    /** My Skills: what the signed-in person was told to complete. */
    public function mine()
    {
        $employeeId = tpm_user()['employee_id'] ?? null;
        $employee = $employeeId ? $this->matrix->employee($employeeId) : null;
        $items = $employee ? $this->training->skillItems($employeeId) : [];

        return view('my_skills', [
            'employee' => $employee,
            'items' => $items,
            'done' => count(array_filter($items, fn ($i) => $i->state === 'passed')),
            'todo' => count(array_filter($items, fn ($i) => $i->state === 'todo')),
        ]);
    }
}
