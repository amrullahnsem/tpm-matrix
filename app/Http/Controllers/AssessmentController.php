<?php

namespace App\Http\Controllers;

use App\Services\Matrix;
use App\Services\Scoring;
use App\Services\TaskBoard;
use App\Services\TaskRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class AssessmentController extends Controller
{
    public function __construct(protected Matrix $matrix, protected TaskBoard $board) {}

    /** e.g. "2026 Q4 Periodic Review" */
    protected function cycle(int $offset = 0): string
    {
        return TaskRules::cycleName(CarbonImmutable::today(), $offset).' Periodic Review';
    }

    protected function page(object $profile, array $extra = [], int $status = 200)
    {
        return response()->view('assess', $extra + [
            'profile' => $profile,
            'employee' => $profile->employee,
            'ratingScale' => Scoring::scale(),
            'cycles' => [$this->cycle(-1), $this->cycle(), $this->cycle(1)],
            'currentCycle' => $this->cycle(),
            'assessorName' => $this->signedInName() ?: (string) $profile->employee->supervisor,
            'today' => today()->toDateString(),
            'saved' => false,
            'error' => null,
            'nextTask' => null,
            'allCompetencies' => $this->matrix->competencies(),
            'positionRequirements' => $this->matrix->positionRequirements($profile->employee->position_id),
        ], $status);
    }

    public function form(string $employee)
    {
        $profile = $this->matrix->profile($employee) ?? abort(404, "Employee $employee not found");

        return $this->page($profile);
    }

    public function store(Request $request, string $employee)
    {
        $profile = $this->matrix->profile($employee) ?? abort(404, "Employee $employee not found");

        $ratings = [];
        $present = [];
        foreach ($request->post() as $key => $value) {
            $key = (string) $key;
            if (! str_starts_with($key, 'rating_')) {
                continue;
            }
            $competencyId = substr($key, 7);
            $present[] = $competencyId;
            $value = trim((string) $value);
            if ($value !== '' && preg_match('/^-?\d+$/', $value)) {
                $ratings[$competencyId] = (int) $value;
            }
        }
        // Skills the supervisor took off this person's list on the form.
        $removed = array_values(array_filter(array_map('trim', explode(',', (string) $request->post('removed_competencies', '')))));

        if (! $ratings && ! $removed) {
            return $this->page($profile, ['error' => 'Please rate at least one competency before submitting.'], 400);
        }

        try {
            foreach ($ratings as $rating) {
                Scoring::validate($rating); // refuse a bad rating before anything is changed
            }
            $this->matrix->syncExclusions($employee, $removed, $present);
            if ($ratings) {
                $this->matrix->recordAssessment(
                    $employee,
                    trim((string) $request->post('assessor_name', '')) ?: ($this->signedInName() ?: 'Supervisor'),
                    trim((string) $request->post('cycle_name', '')) ?: $this->cycle(),
                    trim((string) $request->post('assessment_date', '')) ?: null,
                    $ratings,
                    trim((string) $request->post('remarks', '')) ?: null,
                );
            }
        } catch (InvalidArgumentException|RuntimeException $problem) {
            $this->matrix->forget();

            return $this->page($this->matrix->profile($employee), ['error' => $problem->getMessage()], 400);
        }

        $this->board->forget();
        $next = null;
        foreach ($this->board->forUser(tpm_user())['tasks'] as $task) {
            if ($task->kind === 'assess' && $task->employee_id !== $employee) {
                $next = $task;
                break;
            }
        }

        return $this->page($this->matrix->profile($employee), ['saved' => true, 'nextTask' => $next]);
    }

    /**
     * Live score for the assessment form. The browser sends the form as it stands and the
     * server uses the same rules as on save, so the two numbers can never disagree.
     */
    public function preview(Request $request)
    {
        $ratings = $request->json('ratings', []);
        $required = $request->json('required', []);
        if (! is_array($ratings) || ! is_array($required)) {
            return response()->json(['error' => 'ratings and required must be objects'], 400);
        }

        // Every skill with a requirement counts, rated or not; otherwise the form
        // would show full coverage before anything has been rated.
        $series = $mask = [];
        foreach (array_unique([...array_keys($required), ...array_keys($ratings)]) as $key) {
            $value = $ratings[$key] ?? null;
            $mask[] = (bool) ($required[$key] ?? 0);
            $series[] = in_array($value, [null, '', 'unassessed'], true) ? null : (int) $value;
        }
        try {
            $result = Scoring::overall($series, $mask);
        } catch (InvalidArgumentException $problem) {
            return response()->json(['error' => $problem->getMessage()], 400);
        }

        return response()->json([
            'overallPercentage' => $result->percentage,
            'totalRating' => $result->total_rating,
            'maxPossibleRating' => $result->max_possible_rating,
            'assessedCount' => $result->assessed_count,
            'unassessedCount' => $result->unassessed_count,
            'coveragePercentage' => round($result->coverage_percentage, 2),
        ]);
    }
}
