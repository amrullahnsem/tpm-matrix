<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\LdapAuth;
use App\Services\Matrix;
use App\Services\PlantSetup;
use App\Services\Scoring;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Plant Setup, for the TPM coordinator: departments, job positions, people and training. */
class PlantSetupController extends Controller
{
    public const TABS = ['departments', 'positions', 'employee-setup', 'training-setup'];

    public function __construct(protected PlantSetup $setup, protected Matrix $matrix) {}

    public function index(Request $request, LdapAuth $ldap)
    {
        $tab = (string) $request->query('tab', '');
        if (in_array($tab, SystemController::TABS, true)) {
            return redirect()->to(url('/admin/system').'?tab='.$tab);
        }
        if (! in_array($tab, self::TABS, true)) {
            $tab = $request->is('admin/training', '*/admin/training') ? 'training-setup' : 'employee-setup';
        }

        $people = $this->matrix->allEmployees();
        $byMail = $people->filter(fn ($e) => $e->email)->keyBy(fn ($e) => strtolower($e->email));
        $byNumber = $people->keyBy('employee_number');
        $directory = array_map(fn ($u) => $u + ['in_matrix' => (bool) (($byNumber[$u['number']] ?? $byMail[strtolower($u['mail'])] ?? null)?->is_active)],
            $ldap->directoryUsers());

        return view('setup', [
            'activeTab' => $tab,
            'checklist' => $this->setup->checklist(),
            'employees' => $people,
            'activeEmployees' => $people->where('is_active', 1)->values(),
            'plantDepartments' => $this->setup->plantDepartments(),
            'departmentRecords' => $this->setup->departmentRecords(),
            'positionRecords' => $this->setup->positionRecords(),
            'supervisorOptions' => $this->setup->supervisorOptions(),
            'directory' => $directory,
            'competencies' => $this->matrix->competencies(),
            'courses' => $this->setup->courses(),
            'records' => $this->setup->trainingRecords(),
            'today' => now()->toDateString(),
            'cycle' => now()->year.' Q'.now()->quarter.' Periodic Review',
            'message' => $request->query('msg'),
            'error' => $request->query('err'),
        ]);
    }

    /** Back to one tab of Plant Setup with a notice or a problem. */
    protected function tab(string $tab, ?string $msg = null, ?string $err = null)
    {
        return $this->goTo('/admin', $msg, $err, ['tab' => $tab]);
    }

    /** Back to where the form says (a page of this site), with a notice or a problem. */
    protected function back(Request $request, string $default, ?string $msg = null, ?string $err = null)
    {
        $target = app(Access::class)->safeNext((string) $request->post('redirect_url', '') ?: $default);
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        parse_str($query, $kept);
        unset($kept['msg'], $kept['err']);

        return $this->goTo($path, $msg, $err, $kept);
    }

    protected function field(Request $request, string $name): string
    {
        $value = $request->post($name, '');

        return is_scalar($value) ? trim((string) $value) : '';
    }

    // ---------------------------------------------------------------- departments

    public function saveDepartment(Request $request)
    {
        $id = $this->field($request, 'id') ?: null;
        try {
            $this->setup->saveDepartment($id, $this->field($request, 'name'), $this->field($request, 'code'), $this->field($request, 'head'));
        } catch (InvalidArgumentException $problem) {
            return $this->tab('departments', err: $problem->getMessage());
        }

        return $this->tab('departments', $id ? 'Department updated' : 'Department added');
    }

    public function departmentActive(Request $request)
    {
        $active = $this->field($request, 'active') === '1';
        try {
            $this->setup->setDepartmentActive($this->field($request, 'id'), $active);
        } catch (InvalidArgumentException $problem) {
            return $this->tab('departments', err: $problem->getMessage());
        }

        return $this->tab('departments', $active ? 'Department reactivated' : 'Department deactivated');
    }

    // ---------------------------------------------------------------- job positions

    public function savePosition(Request $request)
    {
        $id = $this->field($request, 'id') ?: null;
        $copyFrom = $this->field($request, 'copy_from') ?: null;
        try {
            $saved = $this->setup->savePosition($id, $this->field($request, 'title'), $this->field($request, 'department'), $copyFrom);
        } catch (InvalidArgumentException $problem) {
            return $this->tab('positions', err: $problem->getMessage());
        }
        if (! $id && ! $copyFrom) {
            // a blank new position needs its required levels next
            return $this->goTo("/admin/positions/$saved", 'Job position added. Now set the required levels.');
        }

        return $this->tab('positions', $id ? 'Job position updated' : 'Job position added');
    }

    public function deletePosition(Request $request)
    {
        try {
            $this->setup->deletePosition($this->field($request, 'id'));
        } catch (InvalidArgumentException $problem) {
            return $this->tab('positions', err: $problem->getMessage());
        }

        return $this->tab('positions', 'Job position removed');
    }

    public function position(Request $request, string $position)
    {
        return view('setup_position', [
            'position' => $this->setup->position($position) ?? abort(404, 'Job position not found'),
            'categories' => $this->matrix->competencies()->groupBy('category'),
            'requirements' => $this->matrix->positionRequirements($position),
            'ratingScale' => Scoring::scale(),
            'section' => 'plant',
            'message' => $request->query('msg'),
            'error' => $request->query('err'),
        ]);
    }

    public function saveRequirements(Request $request, string $position)
    {
        $levels = [];
        foreach ($request->post() as $key => $value) {
            if (! str_starts_with((string) $key, 'req_')) {
                continue;
            }
            // an empty choice ("Not required") arrives as null
            $text = $value === null ? '' : (is_scalar($value) ? trim((string) $value) : 'x');
            if ($text !== '' && ! preg_match('/^-?\d+$/', $text)) {
                return $this->goTo("/admin/positions/$position", err: 'Required levels must be numbers from 0 to 5.');
            }
            $levels[substr((string) $key, 4)] = $text === '' ? null : (int) $text;
        }
        try {
            $this->setup->setPositionRequirements($position, $levels);
        } catch (InvalidArgumentException $problem) {
            return $this->goTo("/admin/positions/$position", err: $problem->getMessage());
        }

        return $this->tab('positions', 'Required skill levels saved');
    }

    // ---------------------------------------------------------------- people

    public function nextNumber(Request $request)
    {
        return response()->json(['employeeNumber' => $this->setup->suggestEmployeeNumber((string) $request->query('department', ''))]);
    }

    public function savePerson(Request $request)
    {
        $id = $this->field($request, 'id') ?: null;
        $supervisor = $this->field($request, 'supervisor');
        if ($supervisor === '__other__') {
            $supervisor = $this->field($request, 'supervisor_other');
        }
        try {
            $this->setup->savePerson([
                'id' => $id,
                'full_name' => $this->field($request, 'full_name'),
                'employee_number' => $this->field($request, 'employee_number'),
                'email' => $this->field($request, 'email'),
                'department' => $this->field($request, 'department'),
                'position_id' => $this->field($request, 'position_id'),
                'supervisor' => $supervisor,
                'join_date' => $this->field($request, 'join_date'),
                'years_of_experience' => $this->field($request, 'years_of_experience'),
                'is_active' => in_array($request->post('is_active', '1'), ['1', 'true', 'on', 'yes'], true),
            ]);
        } catch (InvalidArgumentException $problem) {
            return $this->tab('employee-setup', err: $problem->getMessage());
        }

        return $this->tab('employee-setup', $id ? 'Person updated' : 'Person added to the matrix');
    }

    public function personActive(Request $request)
    {
        $active = $this->field($request, 'active') === '1';
        try {
            $this->setup->setPersonActive($this->field($request, 'id'), $active);
        } catch (InvalidArgumentException $problem) {
            return $this->tab('employee-setup', err: $problem->getMessage());
        }

        return $this->tab('employee-setup', $active ? 'Person reactivated' : 'Person deactivated. Their history is kept.');
    }

    // ---------------------------------------------------------------- training

    public function assignTraining(Request $request)
    {
        try {
            $this->setup->assignTraining([
                'employee_id' => $this->field($request, 'employee_id'),
                'title' => $this->field($request, 'title'),
                'provider' => $this->field($request, 'provider'),
                'completion_date' => $this->field($request, 'completion_date'),
                'status' => $this->field($request, 'status'),
                'reassessment_cycle' => $this->field($request, 'reassessment_cycle'),
            ]);
        } catch (InvalidArgumentException $problem) {
            return $this->back($request, '/admin?tab=training-setup', err: $problem->getMessage());
        }

        return $this->back($request, '/admin?tab=training-setup', 'Training scheduled successfully');
    }

    public function trainingStatus(Request $request)
    {
        try {
            $this->setup->updateTrainingStatus($this->field($request, 'record_id'), $this->field($request, 'status'), $this->field($request, 'completion_date') ?: null);
        } catch (InvalidArgumentException $problem) {
            return $this->back($request, '/admin?tab=training-setup', err: $problem->getMessage());
        }

        return $this->back($request, '/admin?tab=training-setup', 'Training status updated successfully');
    }

    public function saveCourse(Request $request)
    {
        try {
            $this->setup->saveCourse([
                'id' => $this->field($request, 'id'),
                'course_code' => $this->field($request, 'course_code'),
                'title' => $this->field($request, 'title'),
                'competency_id' => $this->field($request, 'competency_id'),
                'department' => $this->field($request, 'department'),
                'provider' => $this->field($request, 'provider'),
                'duration_hours' => $this->field($request, 'duration_hours') ?: 8,
            ]);
        } catch (InvalidArgumentException $problem) {
            return $this->tab('training-setup', err: $problem->getMessage());
        }

        return $this->tab('training-setup', 'Course saved successfully');
    }

    public function deleteCourse(Request $request)
    {
        $this->setup->deactivateCourse($this->field($request, 'course_id'));

        return $this->tab('training-setup', 'Course deactivated');
    }
}
