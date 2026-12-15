<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\LdapAuth;
use App\Services\PlantSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Plant Setup and IT / System. Today is 14 Dec 2026. */
class SetupPagesTest extends TestCase
{
    use RefreshDatabase;

    protected const ADMIN = ['username' => 'admin', 'display_name' => 'Local Admin', 'role' => 'admin', 'source' => 'local'];

    protected const SUPERVISOR = ['username' => 'aziz.abdullah', 'display_name' => 'Abdul Aziz Bin Abdullah', 'email' => 'aziz.abdullah@hume.net',
        'role' => 'supervisor', 'source' => 'ldap'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 09:00:00');

        DB::table('departments')->insert([
            ['id' => 'dept-crusher', 'name' => 'Crusher Maintenance', 'code' => 'CRU', 'head' => 'Ir. Tan', 'is_active' => 1],
            ['id' => 'dept-quarry', 'name' => 'QUARRY', 'code' => 'QRY', 'head' => '', 'is_active' => 1],
        ]);
        DB::table('positions')->insert([
            ['id' => 'pos-1', 'title' => 'Technician', 'department' => 'Crusher Maintenance'],
            ['id' => 'pos-2', 'title' => 'Quarry Operator', 'department' => 'QUARRY'],
        ]);
        foreach ([['c-safe', 'Lock Out Tag Out', 'Safety & Compliance', 1], ['c-lube', 'Lubrication', 'Mechanical', 2]] as [$id, $name, $category, $order]) {
            DB::table('competencies')->insert(['id' => $id, 'code' => strtoupper($id), 'name' => $name, 'category' => $category, 'is_active' => 1, 'sort_order' => $order]);
            DB::table('position_requirements')->insert(['position_id' => 'pos-1', 'competency_id' => $id, 'required_rating' => 3]);
        }
        DB::table('employees')->insert([
            ['id' => 'emp-1', 'employee_number' => 'EMP/CRU/0101', 'full_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net',
                'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'supervisor' => 'Abdul Aziz Bin Abdullah (aziz.abdullah)', 'is_active' => 1, 'years_of_experience' => 5],
            ['id' => 'emp-2', 'employee_number' => 'EMP/CRU/0105', 'full_name' => 'Siti Aminah', 'email' => null,
                'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'supervisor' => null, 'is_active' => 1, 'years_of_experience' => 2],
        ]);
    }

    protected function as(array $user): static
    {
        return $this->withSession([Access::SESSION_KEY => $user]);
    }

    protected function admin(): static
    {
        return $this->as(self::ADMIN);
    }

    // ---------------------------------------------------------------- access and overview

    public function test_only_administrators_open_plant_setup_and_system(): void
    {
        $this->get('/admin')->assertRedirectContains('/login');

        foreach (['/admin', '/admin/system', '/admin/positions/pos-1', '/admin/people/next-number', '/admin/system/ldap-status', '/admin/system/backup', '/deployment'] as $path) {
            $this->as(self::SUPERVISOR)->get($path)->assertForbidden();
        }
        $this->as(self::SUPERVISOR)->post('/admin/departments/save', ['name' => 'Sneaky'])->assertForbidden();
        $this->as(self::SUPERVISOR)->post('/admin/system/migrate')->assertForbidden();
        $this->as(self::SUPERVISOR)->post('/admin/system/test-login', ['username' => 'a', 'password' => 'b'])->assertForbidden();
        $this->assertFalse(DB::table('departments')->where('name', 'Sneaky')->exists());
    }

    public function test_plant_setup_overview(): void
    {
        $this->admin()->get('/admin')->assertOk()
            ->assertSee('People, Departments &amp; Training', false)
            ->assertSeeInOrder(['<strong>2</strong> departments', '<strong>2</strong> job positions', '<strong>2</strong> people'], false)
            ->assertSee('1 person has no supervisor: Siti Aminah')
            ->assertSee('1 job position with no required skill levels: Quarry Operator')
            ->assertSee('2 skills set')->assertSee('Not set yet')->assertSee('None set')
            ->assertSee('id="tab-employee-setup" class="tab-pane active"', false)
            ->assertDontSee('Fill in from Active Directory');          // no look-up account in the tests

        $this->admin()->get('/admin?tab=positions')->assertSee('id="tab-positions" class="tab-pane active"', false);
        $this->admin()->get('/admin/training')->assertSee('id="tab-training-setup" class="tab-pane active"', false);
        $this->admin()->get('/admin?tab=actions')->assertRedirectContains('/admin/system?tab=actions');
    }

    // ---------------------------------------------------------------- departments

    public function test_departments(): void
    {
        $save = fn (array $data) => $this->admin()->post('/admin/departments/save', $data);

        $save(['name' => '  Kiln   Maintenance ', 'head' => 'Lim'])->assertRedirectContains('/admin?tab=departments&msg=Department+added');
        $this->assertSame(['dept-kiln-maintenance', 'Kiln Maintenance', 'KIL', 'Lim', 1],
            array_values((array) DB::table('departments')->where('name', 'Kiln Maintenance')->first(['id', 'name', 'code', 'head', 'is_active'])));
        $save(['name' => ''])->assertRedirectContains(urlencode('Please enter a department name.'));
        $save(['name' => 'crusher maintenance'])->assertRedirectContains(urlencode("A department called 'Crusher Maintenance' already exists."));

        // a new name follows through to people and positions
        $save(['id' => 'dept-crusher', 'name' => 'Crusher & Quarry Maintenance', 'code' => 'cru'])->assertRedirectContains('msg=Department+updated');
        $this->assertSame(2, DB::table('employees')->where('department', 'Crusher & Quarry Maintenance')->count());
        $this->assertSame('Crusher & Quarry Maintenance', DB::table('positions')->where('id', 'pos-1')->value('department'));
        $this->assertSame('CRU', DB::table('departments')->where('id', 'dept-crusher')->value('code'));

        $active = fn (string $id, string $on) => $this->admin()->post('/admin/departments/active', ['id' => $id, 'active' => $on]);
        $active('dept-crusher', '0')->assertRedirectContains(urlencode("'Crusher & Quarry Maintenance' still has 2 active people. Move them to another department first."));
        $active('dept-quarry', '0')->assertRedirectContains('msg=Department+deactivated');
        $this->assertSame(0, (int) DB::table('departments')->where('id', 'dept-quarry')->value('is_active'));
        $active('dept-quarry', '1')->assertRedirectContains('msg=Department+reactivated');
        $active('nothing', '0')->assertRedirectContains(urlencode('That department no longer exists.'));
    }

    public function test_department_codes(): void
    {
        $this->assertSame(['QRY', 'CRU', 'RAW', 'IT', 'KIL', 'GEN'], array_map([PlantSetup::class, 'departmentCode'],
            ['quarry', 'Crusher Maintenance', 'Raw Mill & Pyro', ' it ', 'Kiln', '***']));
        $this->assertSame('dept-kiln-2', PlantSetup::uniqueId('dept', ' Kiln! ', ['dept-kiln']));
        $this->assertSame('pos-new', PlantSetup::uniqueId('pos', '???', []));
    }

    // ---------------------------------------------------------------- job positions

    public function test_job_positions(): void
    {
        $save = fn (array $data) => $this->admin()->post('/admin/positions/save', $data);

        $save(['title' => 'Kiln Burner', 'department' => 'QUARRY'])
            ->assertRedirectContains('/admin/positions/pos-kiln-burner?msg='.urlencode('Job position added. Now set the required levels.'));
        $save(['title' => 'Senior Technician', 'department' => 'Crusher Maintenance', 'copy_from' => 'pos-1'])->assertRedirectContains('/admin?tab=positions&msg=Job+position+added');
        $this->assertSame(2, DB::table('position_requirements')->where('position_id', 'pos-senior-technician')->count());
        $save(['id' => 'pos-2', 'title' => 'Quarry Driller', 'department' => 'QUARRY'])->assertRedirectContains('msg=Job+position+updated');

        $save(['title' => '', 'department' => 'QUARRY'])->assertRedirectContains(urlencode('Please enter a job position title.'));
        $save(['title' => 'X', 'department' => 'Nowhere'])->assertRedirectContains(urlencode('Please choose a department from the list.'));
        $save(['title' => 'technician', 'department' => 'QUARRY'])->assertRedirectContains(urlencode("'Technician' already exists in Crusher Maintenance."));

        $delete = fn (string $id) => $this->admin()->post('/admin/positions/delete', ['id' => $id]);
        $delete('pos-1')->assertRedirectContains(urlencode('This job position is assigned to 2 people. Move them to another position first.'));
        $delete('pos-senior-technician')->assertRedirectContains('msg=Job+position+removed');
        $this->assertSame(0, DB::table('position_requirements')->where('position_id', 'pos-senior-technician')->count());
        $this->assertFalse(DB::table('positions')->where('id', 'pos-senior-technician')->exists());
    }

    public function test_required_levels(): void
    {
        $this->admin()->get('/admin/positions/pos-1')->assertOk()
            ->assertSee('Technician')->assertSee('Set the level this job requires for each skill.')
            ->assertSee('name="req_c-safe" value="3" checked', false)->assertSee('Not required');
        $this->admin()->get('/admin/positions/nothing')->assertNotFound();

        $this->admin()->post('/admin/positions/pos-1/requirements', ['req_c-safe' => '5', 'req_c-lube' => ''])
            ->assertRedirectContains('/admin?tab=positions&msg=Required+skill+levels+saved');
        $this->assertSame(['c-safe' => 5], DB::table('position_requirements')->where('position_id', 'pos-1')->pluck('required_rating', 'competency_id')->map(fn ($v) => (int) $v)->all());

        $bad = fn (array $data, string $id = 'pos-1') => $this->admin()->post("/admin/positions/$id/requirements", $data);
        $bad(['req_c-safe' => 'high'])->assertRedirectContains('/admin/positions/pos-1?err='.urlencode('Required levels must be numbers from 0 to 5.'));
        $bad(['req_c-safe' => '6'])->assertRedirectContains(urlencode('Required level for c-safe must be between 0 and 5.'));
        $bad(['req_c-nope' => '2'])->assertRedirectContains(urlencode("Unknown skill 'c-nope'."));
        $bad(['req_c-safe' => '2'], 'nothing')->assertRedirectContains(urlencode('That job position no longer exists.'));
        $this->assertSame(5, (int) DB::table('position_requirements')->where('position_id', 'pos-1')->value('required_rating'));
    }

    // ---------------------------------------------------------------- people

    public function test_adding_and_changing_people(): void
    {
        $this->admin()->getJson('/admin/people/next-number?department=Crusher+Maintenance')->assertOk()->assertExactJson(['employeeNumber' => 'EMP/CRU/0106']);
        $this->admin()->getJson('/admin/people/next-number?department=QUARRY')->assertExactJson(['employeeNumber' => 'EMP/QRY/0001']);

        $save = fn (array $data) => $this->admin()->post('/admin/people/save', $data + ['department' => 'Crusher Maintenance', 'position_id' => 'pos-1']);

        $save(['full_name' => ' Tan  Wei Lun ', 'email' => 'WeiLun.Tan@hume.net', 'supervisor' => '__other__', 'supervisor_other' => 'Ir. Tan', 'join_date' => '2024-03-01', 'years_of_experience' => '3'])
            ->assertRedirectContains('/admin?tab=employee-setup&msg='.urlencode('Person added to the matrix'));
        $person = DB::table('employees')->where('id', 'emp-cru-0106')->first();
        $this->assertSame(['EMP/CRU/0106', 'Tan Wei Lun', 'weilun.tan@hume.net', 'Ir. Tan', '2024-03-01', 3, 1],
            [$person->employee_number, $person->full_name, $person->email, $person->supervisor, $person->join_date, (int) $person->years_of_experience, (int) $person->is_active]);

        $save(['full_name' => ''])->assertRedirectContains(urlencode("Please enter the person's full name."));
        $save(['full_name' => 'A', 'years_of_experience' => 'many'])->assertRedirectContains(urlencode('Years of experience must be a whole number.'));
        $save(['full_name' => 'A', 'years_of_experience' => '61'])->assertRedirectContains(urlencode('Years of experience must be between 0 and 60.'));
        $save(['full_name' => 'A', 'join_date' => '2024-02-30'])->assertRedirectContains(urlencode('Date joined is not a valid date.'));
        $save(['full_name' => 'A', 'department' => 'Nowhere'])->assertRedirectContains(urlencode('Please choose a department from the list.'));
        $save(['full_name' => 'A', 'position_id' => 'nope'])->assertRedirectContains(urlencode('Please choose a job position from the list.'));
        $save(['full_name' => 'A', 'employee_number' => 'emp/cru/0101'])->assertRedirectContains(urlencode('Employee number EMP/CRU/0101 is already used by Mohd Ridzuan Bin Hashim.'));
        $save(['full_name' => 'A', 'email' => 'ridzuan.hashim@hume.net'])->assertRedirectContains(urlencode('The e-mail ridzuan.hashim@hume.net is already used by Mohd Ridzuan Bin Hashim.'));
        $this->assertSame(3, DB::table('employees')->count());

        // change: same number and e-mail are fine for the same person
        $save(['id' => 'emp-1', 'full_name' => 'Mohd Ridzuan Hashim', 'employee_number' => 'EMP/CRU/0101', 'email' => 'ridzuan.hashim@hume.net',
            'department' => 'QUARRY', 'position_id' => 'pos-2', 'supervisor' => 'Siti Aminah'])->assertRedirectContains('msg=Person+updated');
        $this->assertSame(['Mohd Ridzuan Hashim', 'QUARRY', 'pos-2', 'Siti Aminah'],
            array_values((array) DB::table('employees')->where('id', 'emp-1')->first(['full_name', 'department', 'position_id', 'supervisor'])));

        $this->admin()->get('/admin')->assertSee('Tan Wei Lun')->assertSee('EMP/CRU/0106 · weilun.tan@hume.net');
    }

    public function test_switching_a_person_off_and_on(): void
    {
        $active = fn (string $id, string $on) => $this->admin()->post('/admin/people/active', ['id' => $id, 'active' => $on]);

        $active('emp-2', '0')->assertRedirectContains(urlencode('Person deactivated. Their history is kept.'));
        $this->assertSame(0, (int) DB::table('employees')->where('id', 'emp-2')->value('is_active'));
        $this->admin()->get('/')->assertDontSee('Siti Aminah');
        $this->admin()->get('/admin')->assertSee('Siti Aminah')->assertSee('Reactivate');

        // changing a switched-off person does not switch them on again
        $this->admin()->post('/admin/people/save', ['id' => 'emp-2', 'full_name' => 'Siti Aminah', 'employee_number' => 'EMP/CRU/0105',
            'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'is_active' => '0'])->assertRedirectContains('msg=Person+updated');
        $this->assertSame(0, (int) DB::table('employees')->where('id', 'emp-2')->value('is_active'));

        $active('emp-2', '1')->assertRedirectContains('msg=Person+reactivated');
        $active('nothing', '0')->assertRedirectContains(urlencode('That person no longer exists.'));
    }

    public function test_supervisor_list(): void
    {
        $this->assertSame(['Abdul Aziz Bin Abdullah (aziz.abdullah)', 'Mohd Ridzuan Bin Hashim', 'Siti Aminah'], app(PlantSetup::class)->supervisorOptions());
    }

    // ---------------------------------------------------------------- training setup

    public function test_course_catalog(): void
    {
        $save = fn (array $data) => $this->admin()->post('/admin/training/course/save', $data);

        $save(['course_code' => 'trn-lube 01', 'title' => 'Lubrication basics', 'competency_id' => 'c-lube', 'duration_hours' => '16'])
            ->assertRedirectContains('/admin?tab=training-setup&msg=Course+saved+successfully');
        $course = DB::table('training_courses')->first();
        $this->assertSame(['trn-trn-lube-01', 'TRN-LUBE 01', 'Lubrication basics', 'c-lube', null, 16, 1],
            [$course->id, $course->course_code, $course->title, $course->competency_id, $course->department, (int) $course->duration_hours, (int) $course->is_active]);

        $save(['course_code' => 'TRN-LUBE 01', 'title' => 'Lubrication basics (rev 2)', 'department' => 'QUARRY'])->assertRedirect();
        $this->assertSame(['Lubrication basics (rev 2)', 'QUARRY', 1], [DB::table('training_courses')->value('title'), DB::table('training_courses')->value('department'), DB::table('training_courses')->count()]);
        $save(['course_code' => '', 'title' => 'X'])->assertRedirectContains(urlencode('A course needs a code and a title.'));

        $this->admin()->get('/admin?tab=training-setup')->assertOk()->assertSee('[TRN-LUBE 01] Lubrication basics (rev 2) (8h)')->assertSee('1 courses in the catalog');
        $this->admin()->post('/admin/training/course/delete', ['course_id' => 'trn-trn-lube-01'])->assertRedirectContains('msg=Course+deactivated');
        $this->admin()->get('/admin?tab=training-setup')->assertDontSee('[TRN-LUBE 01]')->assertSee('Inactive');
    }

    public function test_scheduling_training_and_updating_its_status(): void
    {
        $assign = fn (array $data) => $this->admin()->post('/admin/training/assign', $data + ['employee_id' => 'emp-1', 'title' => 'Kiln safety', 'completion_date' => '2027-01-20']);

        $assign(['provider' => 'FLSmidth', 'redirect_url' => '/admin?tab=training-setup'])
            ->assertRedirectContains('/admin?tab=training-setup&msg=Training+scheduled+successfully');
        $record = DB::table('training_records')->first();
        $this->assertSame(['emp-1', 'Kiln safety', 'FLSmidth', '2027-01-20', 'Scheduled', '2026 Q4 Review'],
            [$record->employee_id, $record->title, $record->provider, $record->completion_date, $record->status, $record->reassessment_cycle]);

        $assign(['redirect_url' => 'https://elsewhere.example/'])->assertRedirectContains('msg=Training+scheduled+successfully');   // goes to the home page instead
        $assign(['employee_id' => 'nobody'])->assertRedirectContains(urlencode('Please choose a person.'));
        $assign(['title' => ''])->assertRedirectContains(urlencode('Please enter the course title.'));
        $assign(['completion_date' => 'soon'])->assertRedirectContains(urlencode('The target date is not a valid date.'));
        $assign(['status' => 'Maybe'])->assertRedirectContains(urlencode('Please choose a status from the list.'));
        $this->assertSame(2, DB::table('training_records')->count());

        $this->admin()->get('/admin?tab=training-setup')->assertOk()->assertSee('2 scheduled')->assertSee('Kiln safety')->assertSee('Training log (2 records)');

        $this->admin()->post('/admin/training/record/status', ['record_id' => $record->id, 'status' => 'Completed'])
            ->assertRedirectContains('msg=Training+status+updated+successfully');
        $this->assertSame(['Completed', '2027-01-20'], array_values((array) DB::table('training_records')->where('id', $record->id)->first(['status', 'completion_date'])));
        $this->admin()->post('/admin/training/record/status', ['record_id' => $record->id, 'status' => 'Done'])->assertRedirectContains(urlencode('Please choose a status from the list.'));
        $this->admin()->post('/admin/training/record/status', ['record_id' => 'nothing', 'status' => 'Completed'])->assertRedirectContains(urlencode('That training record no longer exists.'));
        $this->admin()->get('/employee/emp-1')->assertSee('Kiln safety');
    }

    // ---------------------------------------------------------------- IT / System

    public function test_system_page_does_not_show_the_admin_password(): void
    {
        config(['tpm.local_admin.password' => 'kept-out-of-the-page-123']);

        $this->admin()->get('/admin/system')->assertOk()
            ->assertSee('EFLOW System Administration')->assertSee('SQLite 3')->assertSee('2 people')
            ->assertSee('password set')->assertDontSee('kept-out-of-the-page-123')
            ->assertSee('id="tab-ldap" class="tab-pane active"', false);
        $this->admin()->get('/admin/system?tab=actions')->assertSee('id="tab-actions" class="tab-pane active"', false)->assertSee('Update database structure');
        $this->admin()->get('/admin/system?tab=docker')->assertSee('id="tab-guides" class="tab-pane active"', false);

        $this->admin()->get('/admin/ldap')->assertRedirectContains('/admin/system');
        $this->admin()->get('/deployment')->assertRedirectContains('/admin/system?tab=actions');
    }

    public function test_testing_a_login_does_not_change_who_is_signed_in(): void
    {
        config(['tpm.local_admin.user' => 'admin', 'tpm.local_admin.password' => 'only-for-this-test-123']);

        $this->admin()->postJson('/admin/system/test-login', ['username' => 'admin', 'password' => 'wrong'])
            ->assertStatus(401)->assertJson(['status' => 'error', 'error' => 'Invalid local administrator credentials.']);
        $this->admin()->postJson('/admin/system/test-login', ['username' => 'admin', 'password' => 'only-for-this-test-123'])
            ->assertOk()->assertJson(['status' => 'ok', 'user' => ['username' => 'admin', 'role' => 'admin', 'source' => 'local']])
            ->assertSessionHas(Access::SESSION_KEY, self::ADMIN);
        $this->admin()->postJson('/admin/system/test-login', [])->assertStatus(401)->assertJson(['error' => 'Username and password are required.']);
    }

    public function test_directory_check_and_maintenance(): void
    {
        $this->app->instance(LdapAuth::class, new class extends LdapAuth
        {
            public function status(): array
            {
                return ['status' => 'connected', 'host' => 'hume.net', 'port' => 389, 'latency_ms' => 12.5];
            }
        });
        $this->admin()->getJson('/admin/system/ldap-status')->assertOk()->assertJson(['status' => 'connected', 'latency_ms' => 12.5]);

        $this->admin()->get('/admin/system/backup')->assertNotFound();      // the test database is in memory, there is no file
        $this->admin()->post('/admin/system/migrate')->assertRedirectContains('/admin/system?tab=actions&msg='.urlencode('The database structure is already up to date.'));
    }
}
