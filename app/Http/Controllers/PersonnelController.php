<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\Matrix;
use App\Services\Radar;
use App\Services\Scoring;
use App\Services\TaskRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PersonnelController extends Controller
{
    protected const STATUS_ORDER = ['due' => 0, 'gap' => 1, 'partial' => 2, 'ok' => 3];

    public function __construct(protected Access $access, protected Matrix $matrix) {}

    /** One row of the personnel list: the person plus a plain-language status. */
    protected function teamRow(object $employee, CarbonImmutable $today): array
    {
        $profile = $this->matrix->profile($employee->id);
        $overall = $profile->overall;
        $gapCount = count(array_filter($profile->gaps, fn ($g) => $g->status === Scoring::GAP));
        $last = $profile->assessments ? TaskRules::asDate($profile->assessments[0]->assessment_date) : null;

        if ($overall->assessed_count === 0) {
            [$status, $label] = ['due', 'Not assessed yet'];
        } elseif (! TaskRules::assessedThisCycle($profile, $today)) {
            [$status, $label] = ['due', 'Due this cycle ('.TaskRules::cycleName($today).')'];
        } elseif ($gapCount) {
            [$status, $label] = ['gap', $gapCount.' skill gap'.($gapCount === 1 ? '' : 's')];
        } elseif ($overall->unassessed_count) {
            [$status, $label] = ['partial', $overall->unassessed_count.' not checked yet'];
        } else {
            [$status, $label] = ['ok', 'All good'];
        }

        return [
            'employee' => $employee,
            'status' => $status,
            'status_label' => $label,
            'percentage' => $overall->percentage,
            'assessed' => $overall->assessed_count,
            'total' => $overall->total_count,
            'gap_count' => $gapCount,
            'last_date' => $last?->toDateString(),
        ];
    }

    public function index(Request $request)
    {
        $user = tpm_user() ?? [];
        // Technicians go straight to their own profile.
        if ($this->access->roleOf($user) === 'viewer' && ! empty($user['employee_id'])) {
            return redirect()->to(url('/me'));
        }

        $dept = (string) $request->query('dept', '');
        $view = $request->query('view');
        $employees = $this->matrix->employees($dept ?: null);
        $hasTeam = $this->matrix->employees()->contains(fn ($e) => $this->access->supervises($user, $e));
        if (! in_array($view, ['team', 'all'], true)) {
            $view = $hasTeam && $dept === '' ? 'team' : 'all';
        }
        if ($view === 'team' && $hasTeam) {
            $employees = $employees->filter(fn ($e) => $this->access->supervises($user, $e))->values();
        } else {
            $view = 'all';
        }

        $today = CarbonImmutable::today();
        $rows = $employees->map(fn ($e) => $this->teamRow($e, $today))->values()->all();
        usort($rows, fn ($a, $b) => (self::STATUS_ORDER[$a['status']] <=> self::STATUS_ORDER[$b['status']])
            ?: strcmp((string) $a['employee']->employee_number, (string) $b['employee']->employee_number));
        $counts = [];
        foreach (array_keys(self::STATUS_ORDER) as $key) {
            $counts[$key] = count(array_filter($rows, fn ($r) => $r['status'] === $key));
        }

        return view('employees', [
            'rows' => $rows,
            'counts' => $counts,
            'view' => $view,
            'hasTeam' => $hasTeam,
            'departments' => $this->matrix->departments(),
            'selectedDept' => $dept,
        ]);
    }

    /** Shortcut to the signed-in person's own profile. */
    public function me()
    {
        $own = tpm_user()['employee_id'] ?? null;

        return redirect()->to(url($own ? "/employee/$own" : '/'));
    }

    public function show(Request $request, string $employee)
    {
        $profile = $this->matrix->profile($employee) ?? abort(404, "Employee $employee not found");

        return view('profile', [
            'profile' => $profile,
            'employee' => $profile->employee,
            'assignments' => $this->matrix->assignments($employee),
            'isOwnProfile' => (tpm_user()['employee_id'] ?? null) === $employee,
            'message' => $request->query('msg'),
        ]);
    }

    public function chart(Request $request, string $employee)
    {
        $profile = $this->matrix->profile($employee) ?? abort(404, "Employee $employee not found");
        $size = max(300, min(2000, (int) $request->query('size', 1000)));

        return response(Radar::svg($profile->scores, $size, $profile->employee->full_name), 200, ['Content-Type' => 'image/svg+xml']);
    }
}
