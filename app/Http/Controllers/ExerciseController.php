<?php

namespace App\Http\Controllers;

use App\Services\Matrix;
use App\Services\Scoring;
use App\Services\TaskBoard;
use App\Services\Training;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Training exercises: the supervisor's side (create, give to people, follow results). */
class ExerciseController extends Controller
{
    public const MAX_QUESTIONS = 40;

    public function __construct(protected Matrix $matrix, protected Training $training, protected TaskBoard $board) {}

    protected function chosenPeople(Request $request): array
    {
        $allowed = $this->training->peopleInScope(tpm_user() ?? [])->pluck('id')->all();

        return array_values(array_intersect(array_map('strval', (array) $request->post('employee_ids', [])), $allowed));
    }

    public function index(Request $request)
    {
        $people = $this->training->peopleInScope(tpm_user() ?? []);
        $ids = $people->pluck('id')->all();

        return view('exercises', [
            'exercises' => $this->training->exercises(false),
            'assignments' => array_values(array_filter($this->matrix->assignments(), fn ($a) => in_array($a->employee_id, $ids, true))),
            'people' => $people,
            'today' => today()->toDateString(),
            'message' => $request->query('msg'),
            'error' => $request->query('err'),
        ]);
    }

    public function create(Request $request)
    {
        $people = $this->training->peopleInScope(tpm_user() ?? []);
        $gapMap = [];
        foreach ($people as $person) {
            $gaps = array_filter($this->matrix->profile($person->id)->gaps, fn ($g) => $g->status === Scoring::GAP);
            $gapMap[$person->id] = array_values(array_map(fn ($g) => $g->competency_id, $gaps));
        }

        return view('exercise_form', [
            'competencies' => $this->matrix->competencies()->groupBy('category'),
            'people' => $people,
            'gapMap' => $gapMap,
            'selectedCompetency' => (string) $request->query('competency', ''),
            'selectedEmployee' => (string) $request->query('employee', ''),
            'defaultDue' => today()->addDays(14)->toDateString(),
            'today' => today()->toDateString(),
            'error' => $request->query('err'),
        ]);
    }

    public function store(Request $request)
    {
        $field = fn (string $name) => trim((string) $request->post($name, ''));
        $questions = [];
        for ($n = 1; $n <= self::MAX_QUESTIONS; $n++) {
            $q = ['question' => $field("q{$n}_text"), 'a' => $field("q{$n}_a"), 'b' => $field("q{$n}_b"),
                'c' => $field("q{$n}_c"), 'd' => $field("q{$n}_d"), 'correct' => $field("q{$n}_correct")];
            if ($q['question'] !== '' || $q['a'] !== '' || $q['b'] !== '') {
                $questions[] = $q;
            }
        }
        $by = $this->signedInName();
        $data = ['title' => $field('title'), 'kind' => $field('kind'), 'competency_id' => $field('competency_id'),
            'instructions' => $field('instructions'), 'pass_mark' => $field('pass_mark') ?: '80', 'created_by' => $by ?: null];
        $chosen = $this->chosenPeople($request);
        try {
            // check the due date before the exercise is created, so a bad date leaves nothing half done
            $due = Training::cleanDate((string) $request->post('due_date', ''));
            $id = $this->training->saveExercise($data, $questions);
            $assigned = $chosen ? $this->training->assignExercise($id, $chosen, $by, $due) : 0;
        } catch (InvalidArgumentException $problem) {
            return $this->goTo('/exercises/new', err: $problem->getMessage(), query: ['competency' => $data['competency_id']]);
        }
        $this->board->forget();
        $who = $assigned ? " and given to $assigned ".($assigned === 1 ? 'person' : 'people') : '. Nobody has been given it yet';

        return $this->goTo('/exercises', "Exercise created$who.");
    }

    public function assign(Request $request)
    {
        $chosen = $this->chosenPeople($request);
        if (! $chosen) {
            return $this->goTo('/exercises', err: 'Please tick at least one person.');
        }
        try {
            $assigned = $this->training->assignExercise((string) $request->post('exercise_id', ''), $chosen,
                $this->signedInName(), (string) $request->post('due_date', ''));
        } catch (InvalidArgumentException $problem) {
            return $this->goTo('/exercises', err: $problem->getMessage());
        }
        $this->board->forget();

        return $this->goTo('/exercises', $assigned
            ? "Exercise given to $assigned ".($assigned === 1 ? 'person' : 'people').'.'
            : 'Nothing to do: those people already have this exercise open.');
    }

    public function active(Request $request)
    {
        $active = (string) $request->post('active', '') === '1';
        $this->training->setExerciseActive((string) $request->post('id', ''), $active);

        return $this->goTo('/exercises', $active ? 'Exercise is available again.'
            : 'Exercise retired. People who already have it can still finish it.');
    }
}
