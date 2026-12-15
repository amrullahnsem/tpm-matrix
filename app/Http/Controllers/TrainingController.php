<?php

namespace App\Http\Controllers;

use App\Services\TaskBoard;
use App\Services\Training;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Doing a training exercise: the person's side. Supervisors can open it as a preview. */
class TrainingController extends Controller
{
    public function __construct(protected Training $training, protected TaskBoard $board) {}

    protected function load(string $id): object
    {
        $assignment = $this->training->assignment($id) ?? abort(404, 'Exercise not found');
        if (! $this->isOwner($assignment) && tpm_role() === 'viewer') {
            abort(403, 'This exercise belongs to someone else.');
        }

        return $assignment;
    }

    protected function isOwner(object $assignment): bool
    {
        return (tpm_user()['employee_id'] ?? null) === $assignment->employee_id;
    }

    protected function page(object $assignment, array $extra = [], int $status = 200)
    {
        return response()->view('training_do', $extra + [
            'assignment' => $assignment,
            'exercise' => $this->training->exercise($assignment->exercise_id),
            'isOwner' => $this->isOwner($assignment),
            'error' => null,
            'review' => null,
            'justSubmitted' => false,
            'answers' => [],
        ], $status);
    }

    public function show(string $assignment)
    {
        return $this->page($this->load($assignment));
    }

    public function submit(Request $request, string $assignment)
    {
        $current = $this->load($assignment);
        if (! $this->isOwner($current)) {
            abort(403, 'Only the person it was given to can complete this exercise.');
        }
        $answers = [];
        foreach ($request->post() as $key => $value) {
            if (str_starts_with((string) $key, 'answer_')) {
                $answers[substr((string) $key, 7)] = strtolower(trim((string) $value));
            }
        }
        try {
            $result = $this->training->submitAssignment($assignment, $answers, (string) $request->post('confirmed', '') === '1');
        } catch (InvalidArgumentException $problem) {
            return $this->page($current, ['error' => $problem->getMessage(), 'answers' => $answers], 400);
        }
        $this->board->forget();

        return $this->page($result, ['review' => $result->review, 'justSubmitted' => true]);
    }
}
