<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\Matrix;
use App\Services\Training;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Assign Skills, My Skills, training exercises and the OPL library. Today is 14 Dec 2026. */
class TrainingPagesTest extends TestCase
{
    use RefreshDatabase;

    protected const SUPERVISOR = ['username' => 'aziz.abdullah', 'display_name' => 'Abdul Aziz Bin Abdullah', 'email' => 'aziz.abdullah@hume.net',
        'role' => 'supervisor', 'source' => 'ldap'];

    protected const TECHNICIAN = ['username' => 'ridzuan.hashim', 'display_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net',
        'role' => 'viewer', 'source' => 'ldap', 'employee_id' => 'emp-1'];

    protected const OTHER_TECHNICIAN = ['username' => 'siti.aminah', 'display_name' => 'Siti Aminah', 'email' => 'siti.aminah@hume.net',
        'role' => 'viewer', 'source' => 'ldap', 'employee_id' => 'emp-2'];

    protected const ADMIN = ['username' => 'admin', 'display_name' => 'Local Admin', 'role' => 'admin', 'source' => 'local'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 09:00:00');

        DB::table('departments')->insert(['id' => 'dep-1', 'name' => 'Crusher Maintenance', 'is_active' => 1]);
        DB::table('positions')->insert(['id' => 'pos-1', 'title' => 'Technician', 'department' => 'Crusher Maintenance']);
        foreach ([['c-safe', 'Lock Out Tag Out', 'Safety & Compliance', 1], ['c-lube', 'Lubrication', 'Mechanical', 2],
            ['c-belt', 'Belt Tracking', 'Mechanical', 3]] as [$id, $name, $category, $order]) {
            DB::table('competencies')->insert(['id' => $id, 'code' => strtoupper($id), 'name' => $name, 'category' => $category, 'is_active' => 1, 'sort_order' => $order]);
            DB::table('position_requirements')->insert(['position_id' => 'pos-1', 'competency_id' => $id, 'required_rating' => 3]);
        }
        $boss = 'Abdul Aziz Bin Abdullah (aziz.abdullah)';
        DB::table('employees')->insert([
            ['id' => 'emp-1', 'employee_number' => 'EMP/CRU/0001', 'full_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net',
                'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'supervisor' => $boss, 'is_active' => 1],
            ['id' => 'emp-2', 'employee_number' => 'EMP/CRU/0002', 'full_name' => 'Siti Aminah', 'email' => 'siti.aminah@hume.net',
                'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'supervisor' => $boss, 'is_active' => 1],
            ['id' => 'emp-3', 'employee_number' => 'EMP/CRU/0003', 'full_name' => 'Tan Wei Ming', 'email' => 'tan.weiming@hume.net',
                'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'supervisor' => 'Someone Else (someone.else)', 'is_active' => 1],
        ]);
    }

    protected function as(array $user): static
    {
        return $this->withSession([Access::SESSION_KEY => $user]);
    }

    protected function training(): Training
    {
        return app(Training::class);
    }

    /** A two-question quiz on lubrication (answers: a, b). Returns its id. */
    protected function quiz(int $passMark = 80): string
    {
        return $this->training()->saveExercise(
            ['title' => 'Lube quiz', 'kind' => 'quiz', 'competency_id' => 'c-lube', 'pass_mark' => $passMark, 'created_by' => 'Abdul Aziz'],
            [['question' => 'Which grease?', 'a' => 'EP2', 'b' => 'Butter', 'c' => '', 'd' => '', 'correct' => 'a'],
                ['question' => 'How often?', 'a' => 'Never', 'b' => 'Weekly', 'c' => 'Hourly', 'd' => '', 'correct' => 'b']],
        );
    }

    protected function reading(string $skill = 'c-safe'): string
    {
        return $this->training()->saveExercise(['title' => 'LOTO sheet', 'kind' => 'read', 'competency_id' => $skill, 'instructions' => 'Read OPL-S-001.']);
    }

    // ---------------------------------------------------------------- assigned skills

    public function test_assign_skills_page_lists_the_team(): void
    {
        $this->as(self::SUPERVISOR)->get('/skills')->assertOk()
            ->assertSee('Tick the people')->assertSee('Mohd Ridzuan Bin Hashim')->assertSee('Siti Aminah')
            ->assertDontSee('Tan Wei Ming')                       // not in this supervisor's team
            ->assertSee('No exercise yet: you assess')
            ->assertSee('No skills have been assigned in this department yet');
    }

    public function test_assigning_skills_hands_out_their_exercises(): void
    {
        $this->quiz();

        $this->as(self::SUPERVISOR)->post('/skills/assign', ['dept' => 'Crusher Maintenance', 'due_date' => '2027-01-15',
            'employee_ids' => ['emp-1', 'emp-2', 'emp-3'], 'competency_ids' => ['c-lube', 'c-belt']])
            ->assertRedirectContains('/skills?dept=Crusher+Maintenance')
            ->assertRedirectContains(urlencode('4 skill assignments added for 2 people. 2 exercises sent to My Tasks.'));

        $this->assertSame(4, DB::table('skill_assignments')->count());
        $this->assertFalse(DB::table('skill_assignments')->where('employee_id', 'emp-3')->exists());   // outside the team
        $this->assertSame(2, DB::table('exercise_assignments')->where('due_date', '2027-01-15')->count());

        // again: nothing new, only the due date moves
        $this->as(self::SUPERVISOR)->post('/skills/assign', ['dept' => 'Crusher Maintenance', 'due_date' => '2027-02-01',
            'employee_ids' => ['emp-1'], 'competency_ids' => ['c-lube']])
            ->assertRedirectContains(urlencode('0 skill assignments added for 1 person. 1 already assigned (due date updated).'));
        $this->assertSame(4, DB::table('skill_assignments')->count());
        $this->assertSame(2, DB::table('exercise_assignments')->count());

        $this->as(self::SUPERVISOR)->get('/skills?dept=Crusher+Maintenance')->assertOk()
            ->assertSee('Assigned in Crusher Maintenance')->assertSee('Doing exercise 0/1')
            ->assertSee('Waiting for your assessment')->assertSee('01 Feb 2027')->assertSee('2 skills already assigned');

        $this->as(self::SUPERVISOR)->get('/tasks')->assertSee('Assess Mohd Ridzuan Bin Hashim');
    }

    public function test_assigning_needs_people_skills_and_a_real_date(): void
    {
        $post = fn (array $data) => $this->as(self::SUPERVISOR)->post('/skills/assign', $data + ['dept' => 'Crusher Maintenance']);

        $post(['competency_ids' => ['c-lube']])->assertRedirectContains(urlencode('Please tick at least one person.'));
        $post(['employee_ids' => ['emp-1']])->assertRedirectContains(urlencode('Please tick at least one skill.'));
        $post(['employee_ids' => ['emp-1'], 'competency_ids' => ['c-lube'], 'due_date' => '2027-02-31'])
            ->assertRedirectContains(urlencode('The due date is not a valid date.'));
        $this->assertSame(0, DB::table('skill_assignments')->count());
    }

    public function test_removing_an_assigned_skill(): void
    {
        $this->training()->assignSkills(['emp-1', 'emp-3'], ['c-belt'], 'Abdul Aziz', null);
        $mine = DB::table('skill_assignments')->where('employee_id', 'emp-1')->value('id');
        $theirs = DB::table('skill_assignments')->where('employee_id', 'emp-3')->value('id');

        $this->as(self::SUPERVISOR)->post('/skills/remove', ['id' => $theirs])->assertRedirectContains(urlencode('That assigned skill was not found.'));
        $this->as(self::SUPERVISOR)->post('/skills/remove', ['id' => $mine, 'dept' => 'Crusher Maintenance'])
            ->assertRedirectContains(urlencode('Skill removed from that person.'));
        $this->assertSame([$theirs], DB::table('skill_assignments')->pluck('id')->all());
    }

    public function test_my_skills(): void
    {
        $this->as(self::TECHNICIAN)->get('/my-skills')->assertOk()->assertSee('No skills assigned');
        $this->as(self::SUPERVISOR)->get('/my-skills')->assertOk()->assertSee('not linked to a person in the matrix');

        $this->quiz();
        $this->training()->assignSkills(['emp-1'], ['c-lube', 'c-belt', 'c-safe'], 'Abdul Aziz', '2026-12-01');
        app(Matrix::class)->recordAssessment('emp-1', 'Abdul Aziz', '2026 Q4 Periodic Review', '2026-12-10', ['c-safe' => 4]);

        $this->as(self::TECHNICIAN)->get('/my-skills')->assertOk()
            ->assertSee('1 skill')->assertSee('has an exercise waiting for you')
            ->assertSee('Rated level 4. The job needs level 3.')                       // passed by assessment
            ->assertSee('0 of 1 exercise done.')->assertSee('Next: Lube quiz.')         // exercise to do
            ->assertSee('Your supervisor will assess you directly.')                   // no exercise
            ->assertSee('Overdue')->assertSee('Assigned by Abdul Aziz')->assertSee('Start');
        $this->as(self::TECHNICIAN)->get('/skills')->assertForbidden();
    }

    // ---------------------------------------------------------------- exercises

    public function test_creating_a_quiz_and_giving_it_to_people(): void
    {
        $this->as(self::SUPERVISOR)->get('/exercises/new?competency=c-lube&employee=emp-2')->assertOk()
            ->assertSee('New exercise')->assertSee('Select everyone with a gap in this skill');

        $this->as(self::SUPERVISOR)->post('/exercises/save', [
            'title' => '  Lube   basics ', 'kind' => 'quiz', 'competency_id' => 'c-lube', 'pass_mark' => '70', 'due_date' => '2027-01-10',
            'employee_ids' => ['emp-1', 'emp-3'],
            'q1_text' => 'Which grease?', 'q1_a' => 'EP2', 'q1_b' => 'Butter', 'q1_correct' => 'a',
            'q2_text' => 'How often?', 'q2_a' => 'Never', 'q2_b' => 'Weekly', 'q2_c' => 'Hourly', 'q2_correct' => 'b',
        ])->assertRedirectContains(urlencode('Exercise created and given to 1 person.'));

        $exercise = DB::table('exercises')->first();
        $this->assertSame(['Lube basics', 'quiz', 70, 'Abdul Aziz Bin Abdullah'], [$exercise->title, $exercise->kind, (int) $exercise->pass_mark, $exercise->created_by]);
        $this->assertSame(2, DB::table('exercise_questions')->where('exercise_id', $exercise->id)->count());
        $this->assertSame(['emp-1'], DB::table('exercise_assignments')->pluck('employee_id')->all());

        $this->as(self::SUPERVISOR)->get('/exercises')->assertOk()
            ->assertSee('Lube basics')->assertSee('Quiz · 2 questions · pass 70%')->assertSee('Not started')->assertSee('Preview');

        // the same person is not given an open exercise twice
        $this->as(self::SUPERVISOR)->post('/exercises/assign', ['exercise_id' => $exercise->id, 'employee_ids' => ['emp-1']])
            ->assertRedirectContains(urlencode('Nothing to do: those people already have this exercise open.'));
        $this->as(self::SUPERVISOR)->post('/exercises/assign', ['exercise_id' => $exercise->id, 'employee_ids' => ['emp-1', 'emp-2']])
            ->assertRedirectContains(urlencode('Exercise given to 1 person.'));
        $this->as(self::SUPERVISOR)->post('/exercises/assign', ['exercise_id' => $exercise->id])
            ->assertRedirectContains(urlencode('Please tick at least one person.'));
    }

    public function test_an_exercise_that_is_not_complete_is_refused(): void
    {
        $save = fn (array $data) => $this->as(self::SUPERVISOR)->post('/exercises/save', $data + ['competency_id' => 'c-lube', 'title' => 'X', 'kind' => 'quiz']);

        $save(['title' => ''])->assertRedirectContains(urlencode('Please give the exercise a title.'));
        $save(['kind' => 'read'])->assertRedirectContains(urlencode('Please write what the person should read or do.'));
        $save([])->assertRedirectContains(urlencode('A quiz needs at least one question.'));
        $save(['q1_text' => 'Q', 'q1_a' => 'A'])->assertRedirectContains(urlencode('Question 1 needs at least answers A and B.'));
        $save(['q1_text' => 'Q', 'q1_a' => 'A', 'q1_b' => 'B', 'q1_correct' => 'c'])->assertRedirectContains(urlencode('Question 1: please mark which answer is correct.'));
        $save(['pass_mark' => '150', 'q1_text' => 'Q', 'q1_a' => 'A', 'q1_b' => 'B', 'q1_correct' => 'a'])->assertRedirectContains(urlencode('The pass mark must be between 1 and 100.'));
        $save(['competency_id' => 'nope', 'kind' => 'read', 'instructions' => 'Read'])->assertRedirectContains(urlencode('Please choose the skill this exercise is for.'));
        $save(['kind' => 'read', 'instructions' => 'Read', 'employee_ids' => ['emp-1'], 'due_date' => 'soon'])->assertRedirectContains(urlencode('The due date is not a valid date.'));
        $this->assertSame(0, DB::table('exercises')->count());
    }

    public function test_retiring_an_exercise(): void
    {
        $id = $this->reading();
        $this->as(self::SUPERVISOR)->post('/exercises/active', ['id' => $id, 'active' => '0'])->assertRedirectContains(urlencode('Exercise retired.'));
        $this->as(self::SUPERVISOR)->post('/exercises/assign', ['exercise_id' => $id, 'employee_ids' => ['emp-1']])
            ->assertRedirectContains(urlencode('That exercise is no longer available.'));
        $this->as(self::SUPERVISOR)->get('/exercises')->assertSee('Bring back');
        $this->as(self::SUPERVISOR)->post('/exercises/active', ['id' => $id, 'active' => '1'])->assertRedirectContains(urlencode('Exercise is available again.'));
    }

    // ---------------------------------------------------------------- doing an exercise

    public function test_a_quiz_is_marked_and_can_be_tried_again(): void
    {
        $id = $this->quiz();
        $this->training()->assignExercise($id, ['emp-1'], 'Abdul Aziz', '2026-12-20');
        $assignment = DB::table('exercise_assignments')->value('id');
        [$q1, $q2] = DB::table('exercise_questions')->orderBy('position')->pluck('id')->all();

        $this->as(self::TECHNICIAN)->get("/training/$assignment")->assertOk()
            ->assertSee('Lube quiz')->assertSee('2 questions')->assertSee('pass mark 80%')->assertSee('Submit answers');

        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", ["answer_$q1" => 'a'])
            ->assertStatus(400)->assertSee('Please answer every question. Not answered: 2.');

        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", ["answer_$q1" => 'a', "answer_$q2" => 'a'])->assertOk()
            ->assertSee('Not passed yet. Score: 50%')->assertSeeInOrder(['Which grease?', 'Correct', 'How often?', 'Not correct']);
        $this->as(self::TECHNICIAN)->get('/tasks')->assertSee('Last try: 50%. You need 80% to pass.')->assertSee('Try again');

        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", ["answer_$q1" => 'a', "answer_$q2" => 'b'])->assertOk()
            ->assertSee('Well done. Exercise completed. Score: 100%')->assertSee('after 2 tries');

        $row = DB::table('exercise_assignments')->first();
        $this->assertSame(['passed', 100, 2, '2026-12-14'], [$row->status, (int) $row->score, (int) $row->attempts, $row->completed_at]);
        $record = DB::table('training_records')->first();
        $this->assertSame(['emp-1', 'Lube quiz (Lubrication)', 'Exercise: Quiz passed, 100%', '2026-12-14', 'Completed', '2026 Q4 Review'],
            [$record->employee_id, $record->title, $record->provider, $record->completion_date, $record->status, $record->reassessment_cycle]);

        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", ["answer_$q1" => 'a', "answer_$q2" => 'b'])
            ->assertStatus(400)->assertSee('This exercise is already completed.');
        $this->as(self::TECHNICIAN)->get("/employee/emp-1")->assertSee('Lube quiz (Lubrication)')->assertSee('Completed · 100%');
    }

    public function test_read_and_confirm(): void
    {
        $this->training()->assignExercise($this->reading(), ['emp-1'], 'Abdul Aziz', null);
        $assignment = DB::table('exercise_assignments')->value('id');

        $this->as(self::TECHNICIAN)->get("/training/$assignment")->assertOk()->assertSee('Read OPL-S-001.')->assertSee('Mark as completed');
        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", [])->assertStatus(400)->assertSee('Please tick the box');
        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", ['confirmed' => '1'])->assertOk()->assertSee('Well done. Exercise completed.');
        $this->assertSame('Exercise: Read and confirmed', DB::table('training_records')->value('provider'));
    }

    public function test_only_the_person_it_was_given_to_can_do_it(): void
    {
        $this->training()->assignExercise($this->reading(), ['emp-1'], 'Abdul Aziz', null);
        $assignment = DB::table('exercise_assignments')->value('id');

        $this->as(self::OTHER_TECHNICIAN)->get("/training/$assignment")->assertForbidden();
        $this->as(self::OTHER_TECHNICIAN)->post("/training/$assignment/submit", ['confirmed' => '1'])->assertForbidden();
        $this->as(self::SUPERVISOR)->get("/training/$assignment")->assertOk()->assertSee('This is a preview.')->assertDontSee('Mark as completed');
        $this->as(self::SUPERVISOR)->post("/training/$assignment/submit", ['confirmed' => '1'])->assertForbidden();
        $this->as(self::SUPERVISOR)->get('/training/nothing')->assertNotFound();
        $this->assertSame('assigned', DB::table('exercise_assignments')->value('status'));
    }

    public function test_finished_exercises_ask_the_supervisor_to_reassess(): void
    {
        app(Matrix::class)->recordAssessment('emp-1', 'Abdul Aziz', '2026 Q4 Periodic Review', '2026-12-01', ['c-safe' => 1, 'c-lube' => 3, 'c-belt' => 3]);
        $this->training()->assignExercise($this->reading(), ['emp-1'], 'Abdul Aziz', null);
        $assignment = DB::table('exercise_assignments')->value('id');
        $this->as(self::TECHNICIAN)->post("/training/$assignment/submit", ['confirmed' => '1'])->assertOk();

        $this->as(self::SUPERVISOR)->get('/tasks')->assertOk()
            ->assertSee('Re-assess Mohd Ridzuan Bin Hashim on Lock Out Tag Out')->assertSee('/assess/emp-1?focus=c-safe', false);
        $this->as(self::SUPERVISOR)->get('/exercises')->assertSee('Re-assess');
    }

    // ---------------------------------------------------------------- OPL

    public function test_opl_library(): void
    {
        $this->as(self::ADMIN)->post('/admin/opl/save', ['opl_number' => 'opl-m-001', 'title' => 'Grease the apron feeder', 'opl_type' => 'Basic Knowledge',
            'competency_id' => 'c-lube', 'department' => 'Crusher Maintenance', 'summary_points' => "1. Stop\n2. Grease", 'safety_precautions' => 'LOTO first', 'redirect_url' => '/opl'])
            ->assertRedirectContains('/opl?msg=One+Point+Lesson+saved+successfully');
        $this->as(self::ADMIN)->post('/admin/opl/save', ['opl_number' => 'OPL-S-002', 'title' => 'Guard check', 'opl_type' => 'Trouble Case', 'summary_points' => 'Check'])->assertRedirect();
        $this->assertSame(['opl-opl-m-001', 'OPL-M-001'], [DB::table('opl_lessons')->orderBy('opl_number')->value('id'), DB::table('opl_lessons')->orderBy('opl_number')->value('opl_number')]);

        // saving the same number again updates it
        $this->as(self::ADMIN)->post('/admin/opl/save', ['opl_number' => 'OPL-M-001', 'title' => 'Grease the apron feeder (rev 2)', 'competency_id' => 'c-lube', 'summary_points' => 'New'])->assertRedirect();
        $this->assertSame(2, DB::table('opl_lessons')->count());

        // everyone can read; only the administrator sees the publishing controls
        $this->as(self::TECHNICIAN)->get('/opl')->assertOk()
            ->assertSee('Grease the apron feeder (rev 2)')->assertSee('Guard check')->assertSee('TPM Skill: Lubrication')
            ->assertDontSee('Create New OPL Lesson')->assertDontSee('Deactivate');
        $this->as(self::ADMIN)->get('/opl')->assertSee('Create New OPL Lesson')->assertSee('Deactivate');
        $this->as(self::TECHNICIAN)->get('/opl?dept=Nowhere')->assertOk()->assertSee('No One Point Lessons found');

        $this->as(self::TECHNICIAN)->get('/opl/opl-opl-m-001')->assertOk()->assertSee('ONE POINT LESSON')->assertSee('OPL-M-001')->assertSee('Lubrication');
        $this->as(self::TECHNICIAN)->get('/opl/opl-s-002')->assertOk()->assertSee('Guard check');    // by number too
        $this->as(self::TECHNICIAN)->get('/opl/nothing')->assertNotFound();

        $this->as(self::SUPERVISOR)->post('/admin/opl/save', ['opl_number' => 'OPL-X', 'title' => 'X'])->assertForbidden();
        $this->as(self::TECHNICIAN)->post('/admin/opl/delete', ['opl_id' => 'opl-opl-m-001'])->assertForbidden();
        $this->as(self::ADMIN)->post('/admin/opl/save', ['opl_number' => '', 'title' => ''])->assertRedirectContains(urlencode('An OPL needs a number and a title.'));

        $this->as(self::ADMIN)->post('/admin/opl/delete', ['opl_id' => 'opl-opl-m-001'])->assertRedirectContains('One+Point+Lesson+deactivated');
        $this->as(self::TECHNICIAN)->get('/opl')->assertDontSee('Grease the apron feeder')->assertSee('Guard check');
    }

    public function test_quiz_scores_round_like_the_python_system(): void
    {
        // 1 right of 8 is 12.5%: Python rounds halves to the even number, so 12, not 13
        $questions = [];
        for ($n = 1; $n <= 8; $n++) {
            $questions[] = ['question' => "Q$n", 'a' => 'yes', 'b' => 'no', 'c' => '', 'd' => '', 'correct' => 'a'];
        }
        $id = $this->training()->saveExercise(['title' => 'Eight', 'kind' => 'quiz', 'competency_id' => 'c-belt'], $questions);
        app(Training::class)->assignExercise($id, ['emp-1'], '', null);
        $answers = DB::table('exercise_questions')->orderBy('position')->pluck('id')->mapWithKeys(fn ($q, $i) => [$q => $i === 0 ? 'a' : 'b'])->all();
        $result = app(Training::class)->submitAssignment(DB::table('exercise_assignments')->value('id'), $answers);
        $this->assertSame(['failed', 12], [$result->status, (int) $result->score]);
    }
}
