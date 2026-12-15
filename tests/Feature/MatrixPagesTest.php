<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\Matrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Personnel list, profile, assessment form and My Tasks. Today is 14 Dec 2026 (2026 Q4). */
class MatrixPagesTest extends TestCase
{
    use RefreshDatabase;

    protected const SUPERVISOR = ['username' => 'aziz.abdullah', 'display_name' => 'Abdul Aziz Bin Abdullah', 'email' => 'aziz.abdullah@hume.net',
        'role' => 'supervisor', 'source' => 'ldap'];

    protected const TECHNICIAN = ['username' => 'ridzuan.hashim', 'display_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net',
        'role' => 'viewer', 'source' => 'ldap', 'employee_id' => 'emp-1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 09:00:00');

        DB::table('departments')->insert(['id' => 'dep-1', 'name' => 'Crusher Maintenance', 'is_active' => 1]);
        DB::table('positions')->insert(['id' => 'pos-1', 'title' => 'Technician', 'department' => 'Crusher Maintenance']);
        foreach ([['c-safe', 'Lock Out Tag Out', 'Safety & Compliance', 1], ['c-lube', 'Lubrication', 'Mechanical', 2],
            ['c-belt', 'Belt Tracking', 'Mechanical', 3], ['c-weld', 'Welding', 'Mechanical', 4]] as [$id, $name, $category, $order]) {
            DB::table('competencies')->insert(['id' => $id, 'code' => strtoupper($id), 'name' => $name, 'category' => $category, 'is_active' => 1, 'sort_order' => $order]);
        }
        foreach (['c-safe' => 4, 'c-lube' => 3, 'c-belt' => 3] as $competency => $level) {
            DB::table('position_requirements')->insert(['position_id' => 'pos-1', 'competency_id' => $competency, 'required_rating' => $level]);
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

    protected function assess(string $employee, array $ratings, string $date): void
    {
        app(Matrix::class)->recordAssessment($employee, 'Abdul Aziz Bin Abdullah', '2026 Q4 Periodic Review', $date, $ratings);
    }

    public function test_profile_is_built_from_requirements_and_ratings(): void
    {
        $this->assess('emp-1', ['c-safe' => 3, 'c-lube' => 4, 'c-weld' => 2], '2026-11-02');
        $profile = app(Matrix::class)->profile('emp-1');

        // welding is rated but not required: it shows on the list and stays out of the score
        $this->assertSame(['c-safe', 'c-lube', 'c-belt', 'c-weld'], array_map(fn ($s) => $s->competency_id, $profile->scores));
        $this->assertSame([7, 10, 70.0, 2, 1], [$profile->overall->total_rating, $profile->overall->max_possible_rating,
            $profile->overall->percentage, $profile->overall->assessed_count, $profile->overall->unassessed_count]);
        // both are "fix first"; the one never checked is further from its requirement, so it leads
        $this->assertSame(['c-belt', 'c-safe'], array_map(fn ($g) => $g->competency_id, $profile->action_items));
        $this->assertNull(app(Matrix::class)->profile('nobody'));
    }

    public function test_supervisor_sees_their_team_with_who_is_due_first(): void
    {
        $this->assess('emp-2', ['c-safe' => 4, 'c-lube' => 3, 'c-belt' => 3], '2026-11-02');

        $this->as(self::SUPERVISOR)->get('/')->assertOk()
            ->assertSee('My Team')
            ->assertSeeInOrder(['Mohd Ridzuan Bin Hashim', 'Not assessed yet', 'Siti Aminah', 'All good'])
            ->assertDontSee('Tan Wei Ming');

        $this->as(self::SUPERVISOR)->get('/?view=all')->assertOk()->assertSee('Tan Wei Ming')->assertSee('Whole Plant');
        $this->as(self::SUPERVISOR)->get('/?view=all&dept=Nowhere')->assertOk()->assertSee('No personnel recorded');
    }

    public function test_an_assessment_from_an_earlier_quarter_is_due_again(): void
    {
        $this->assess('emp-2', ['c-safe' => 4, 'c-lube' => 3, 'c-belt' => 3], '2026-08-20');
        $this->as(self::SUPERVISOR)->get('/')->assertSee('Due this cycle (2026 Q4)');
    }

    public function test_technician_goes_to_own_profile_and_cannot_open_others(): void
    {
        $this->as(self::TECHNICIAN)->get('/')->assertRedirect('/me');
        $this->as(self::TECHNICIAN)->get('/me')->assertRedirect('/employee/emp-1');
        $this->as(self::TECHNICIAN)->get('/employee/emp-1')->assertOk()
            ->assertSee('has not been assessed yet')->assertDontSee('New Assessment');
        $this->as(self::TECHNICIAN)->get('/employee/emp-2')->assertForbidden();
        $this->as(self::TECHNICIAN)->get('/assess/emp-1')->assertForbidden();
        $this->as(self::TECHNICIAN)->post('/assess/emp-1', ['rating_c-safe' => '5'])->assertForbidden();
    }

    public function test_profile_page_and_chart(): void
    {
        $this->assess('emp-1', ['c-safe' => 3, 'c-lube' => 4], '2026-11-02');

        $this->as(self::SUPERVISOR)->get('/employee/emp-1')->assertOk()
            ->assertSee('meets 1 of 2 checked skills')
            ->assertSee('Safety refresher')
            ->assertSee('Check this skill first')
            ->assertSee('New Assessment')
            ->assertSee('/employee/emp-1/chart?size=1000', false);

        $chart = $this->as(self::SUPERVISOR)->get('/employee/emp-1/chart');
        $chart->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->assertStringContainsString('Lock Out Tag Out', $chart->getContent());

        $this->as(self::SUPERVISOR)->get('/employee/nobody')->assertNotFound();
        $this->as(self::SUPERVISOR)->get('/assess/nobody')->assertNotFound();
    }

    public function test_saving_an_assessment(): void
    {
        $this->as(self::SUPERVISOR)->get('/assess/emp-1')->assertOk()
            ->assertSee('Rate each skill')->assertSee('2026 Q4 Periodic Review')->assertSee('Abdul Aziz Bin Abdullah');

        $this->as(self::SUPERVISOR)->post('/assess/emp-1', [
            'rating_c-safe' => '4', 'rating_c-lube' => '2', 'rating_c-belt' => '',
            'assessment_date' => '2026-12-14', 'cycle_name' => '2026 Q4 Periodic Review', 'remarks' => 'First check',
        ])->assertOk()->assertSee('Assessment saved')->assertSee('60.0%')->assertSee('Next: Assess Siti Aminah');

        $saved = DB::table('assessments')->where('employee_id', 'emp-1')->first();
        $this->assertSame(['Abdul Aziz Bin Abdullah', 6, 10, 60.0, 'First check'],
            [$saved->assessor_name, (int) $saved->total_rating, (int) $saved->max_possible_rating, (float) $saved->overall_percentage, $saved->remarks]);
        $this->assertSame(2, DB::table('assessment_scores')->where('assessment_id', $saved->id)->count());
        $this->assertSame(['c-lube' => 2, 'c-safe' => 4],
            DB::table('employee_current_scores')->where('employee_id', 'emp-1')->orderBy('competency_id')->pluck('rating', 'competency_id')->map(fn ($v) => (int) $v)->all());

        // a second assessment updates the current score instead of adding a second one
        $this->as(self::SUPERVISOR)->post('/assess/emp-1', ['rating_c-lube' => '3'])->assertOk();
        $this->assertSame(3, (int) DB::table('employee_current_scores')->where(['employee_id' => 'emp-1', 'competency_id' => 'c-lube'])->value('rating'));
        $this->assertSame(2, DB::table('employee_current_scores')->where('employee_id', 'emp-1')->count());
    }

    public function test_assessment_needs_a_rating_and_refuses_bad_ones(): void
    {
        $this->as(self::SUPERVISOR)->post('/assess/emp-1', ['rating_c-safe' => ''])
            ->assertStatus(400)->assertSee('Please rate at least one competency');
        $this->as(self::SUPERVISOR)->post('/assess/emp-1', ['rating_c-safe' => '9'])->assertStatus(400)->assertSee('between 0 and 5');
        $this->as(self::SUPERVISOR)->post('/assess/emp-1', ['rating_c-ghost' => '3'])->assertStatus(400)->assertSee('Unknown or inactive skills');
        $this->assertSame(0, DB::table('assessments')->count());
    }

    public function test_a_skill_can_be_removed_from_and_returned_to_a_persons_list(): void
    {
        $this->assess('emp-1', ['c-safe' => 4, 'c-belt' => 1], '2026-12-01');

        $this->as(self::SUPERVISOR)->post('/assess/emp-1', ['rating_c-safe' => '4', 'removed_competencies' => 'c-belt'])->assertOk();
        $ids = fn () => array_map(fn ($s) => $s->competency_id, app(Matrix::class)->profile('emp-1')->scores);
        $this->assertSame(['c-safe', 'c-lube'], $ids());
        $this->assertFalse(DB::table('employee_current_scores')->where(['employee_id' => 'emp-1', 'competency_id' => 'c-belt'])->exists());

        $this->as(self::SUPERVISOR)->post('/assess/emp-1', ['rating_c-belt' => '3'])->assertOk();
        $this->assertSame(['c-safe', 'c-lube', 'c-belt'], $ids());
    }

    public function test_live_score_uses_the_same_rules(): void
    {
        $this->postJson('/api/scoring/preview', ['ratings' => [], 'required' => []])->assertStatus(401);

        $this->as(self::SUPERVISOR)->postJson('/api/scoring/preview', [
            'ratings' => ['c-safe' => 4, 'c-weld' => 5], 'required' => ['c-safe' => 4, 'c-lube' => 3, 'c-weld' => 0],
        ])->assertOk()->assertJson(['overallPercentage' => 80.0, 'totalRating' => 4, 'maxPossibleRating' => 5, 'assessedCount' => 1, 'unassessedCount' => 1]);

        $this->as(self::SUPERVISOR)->postJson('/api/scoring/preview', ['ratings' => ['x' => 9], 'required' => ['x' => 3]])->assertStatus(400);
    }

    public function test_my_tasks_for_a_supervisor(): void
    {
        $this->assess('emp-2', ['c-safe' => 4, 'c-lube' => 2], '2026-11-02');

        $this->as(self::SUPERVISOR)->get('/tasks')->assertOk()
            ->assertSeeInOrder(['Assess Mohd Ridzuan Bin Hashim', 'No assessment on record yet', 'Due 31 Dec 2026'])
            ->assertSee('Finish checking Siti Aminah')
            ->assertSee('Plan training for Siti Aminah')
            ->assertSee('1 of 2')            // team assessed this cycle
            ->assertDontSee('Tan Wei Ming')
            ->assertSee('title="3 waiting for you"', false);
    }

    public function test_a_missed_quarter_is_overdue(): void
    {
        $this->assess('emp-1', ['c-safe' => 4], '2026-05-10');   // Q2: both Q3 and Q4 missed
        $this->assess('emp-2', ['c-safe' => 4], '2026-09-10');   // Q3: only due
        $response = $this->as(self::SUPERVISOR)->get('/tasks')->assertOk();
        $response->assertSeeInOrder(['Assess Mohd Ridzuan Bin Hashim', 'Overdue', 'Assess Siti Aminah', 'Due 31 Dec 2026']);
        $response->assertSee('1 overdue.');
    }

    public function test_my_tasks_for_a_technician(): void
    {
        $this->as(self::TECHNICIAN)->get('/tasks')->assertOk()
            ->assertSee('Your assessment for this review cycle is still to come')
            ->assertSee('Nothing is waiting for you right now')
            ->assertDontSee('Assess Siti Aminah');

        $this->assess('emp-1', ['c-safe' => 2, 'c-lube' => 3, 'c-belt' => 3], '2026-12-01');
        $this->as(self::TECHNICIAN)->get('/tasks')->assertOk()
            ->assertSee('You have 1 skill that needs training')->assertSee('Lock Out Tag Out');
    }

    public function test_exercises_show_up_as_tasks(): void
    {
        DB::table('exercises')->insert(['id' => 'ex-1', 'title' => 'LOTO basics', 'competency_id' => 'c-safe', 'kind' => 'quiz', 'pass_mark' => 80, 'is_active' => 1]);
        DB::table('exercise_assignments')->insert(['id' => 'asg-1', 'exercise_id' => 'ex-1', 'employee_id' => 'emp-1',
            'assigned_by' => 'Abdul Aziz', 'due_date' => '2026-12-10', 'status' => 'failed', 'score' => 50, 'attempts' => 1]);

        $this->as(self::TECHNICIAN)->get('/tasks')->assertOk()
            ->assertSeeInOrder(['Training: LOTO basics', 'Last try: 50%. You need 80% to pass.', 'Overdue', 'Try again']);
    }

    public function test_admin_is_told_about_plant_setup_problems(): void
    {
        DB::table('positions')->insert(['id' => 'pos-2', 'title' => 'Fitter', 'department' => 'Crusher Maintenance']);
        config(['tpm.admin_users' => ['aziz.abdullah']]);

        $this->as(self::SUPERVISOR)->get('/tasks')->assertOk()
            ->assertSee('Plant Setup needs attention')
            ->assertSee('1 job position with no required skill levels: Fitter');
    }
}
