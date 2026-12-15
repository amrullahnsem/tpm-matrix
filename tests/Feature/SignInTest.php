<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\LdapAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('positions')->insert(['id' => 'pos-1', 'title' => 'Technician', 'department' => 'Crusher Maintenance']);
        DB::table('employees')->insert([
            ['id' => 'emp-101', 'employee_number' => 'E101', 'full_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net',
                'department' => 'Crusher Maintenance', 'position_id' => 'pos-1', 'supervisor' => 'Abdul Aziz Bin Abdullah (aziz.abdullah)', 'is_active' => 1],
        ]);
    }

    /** Make the directory accept one person without touching the network. */
    protected function directoryKnows(array $user): void
    {
        $this->app->bind(LdapAuth::class, fn () => new class($user) extends LdapAuth
        {
            public function __construct(private array $known) {}

            protected function directory(string $username, string $password): array
            {
                return $username === $this->known['username'] && $password === 'right'
                    ? [$this->known, null]
                    : [null, 'Invalid Active Directory credentials. Please check your username and domain password.'];
            }
        });
    }

    protected function ldapUser(string $username, string $name, string $title = ''): array
    {
        return ['username' => $username, 'display_name' => $name, 'email' => "$username@hume.net",
            'department' => '', 'title' => $title, 'role' => 'supervisor', 'source' => 'ldap'];
    }

    public function test_pages_need_a_sign_in(): void
    {
        $this->get('/tasks')->assertRedirect('/login?next=%2Ftasks');
        $this->get('/login')->assertOk()->assertSee('Sign In');
        $this->get('/healthz')->assertOk()->assertJson(['status' => 'ok']);
    }

    public function test_wrong_password_is_refused(): void
    {
        $this->directoryKnows($this->ldapUser('aziz.abdullah', 'Abdul Aziz Bin Abdullah'));
        $this->post('/login', ['username' => 'aziz.abdullah', 'password' => 'wrong'])
            ->assertStatus(401)->assertSee('Invalid Active Directory credentials');
        $this->get('/tasks')->assertRedirect();
    }

    public function test_someone_with_a_team_signs_in_as_supervisor(): void
    {
        $this->directoryKnows($this->ldapUser('aziz.abdullah', 'Abdul Aziz Bin Abdullah'));
        $this->post('/login', ['username' => 'aziz.abdullah', 'password' => 'right', 'next' => '/'])->assertRedirect('/tasks');
        $this->assertSame('supervisor', session(Access::SESSION_KEY)['role']);
        $this->get('/tasks')->assertOk()->assertSee('Assign Skills')->assertDontSee('Plant Setup');
    }

    public function test_a_technician_signs_in_as_viewer_and_is_kept_out_of_team_pages(): void
    {
        $this->directoryKnows($this->ldapUser('ridzuan.hashim', 'Mohd Ridzuan Bin Hashim', 'Technician'));
        $this->post('/login', ['username' => 'ridzuan.hashim', 'password' => 'right'])->assertRedirect('/tasks');
        $user = session(Access::SESSION_KEY);
        $this->assertSame(['viewer', 'emp-101'], [$user['role'], $user['employee_id']]);
        $this->get('/tasks')->assertOk()->assertSee('My Skills')->assertDontSee('Assign Skills');
        $this->get('/skills')->assertForbidden();
        $this->get('/admin')->assertForbidden();
    }

    public function test_admin_users_setting_gives_admin_access(): void
    {
        config(['tpm.admin_users' => ['aziz.abdullah']]);
        $this->directoryKnows($this->ldapUser('aziz.abdullah', 'Abdul Aziz Bin Abdullah'));
        $this->post('/login', ['username' => 'aziz.abdullah', 'password' => 'right']);
        $this->get('/tasks')->assertSee('Plant Setup')->assertSee('IT / System');
    }

    public function test_local_admin_works_only_when_a_password_is_set(): void
    {
        config(['tpm.local_admin.password' => null]);
        $this->post('/login', ['username' => 'admin', 'password' => 'admin123'])->assertStatus(401);

        config(['tpm.local_admin.password' => 's3cret-pass']);
        $this->post('/login', ['username' => 'admin', 'password' => 's3cret-pass'])->assertRedirect('/tasks');
        $this->get('/tasks')->assertSee('Plant Setup');
    }

    public function test_sign_in_only_returns_to_pages_inside_the_site(): void
    {
        config(['tpm.local_admin.password' => 's3cret-pass']);
        $this->post('/login', ['username' => 'admin', 'password' => 's3cret-pass', 'next' => '//evil.example/x'])
            ->assertRedirect('/tasks');
    }

    public function test_sign_out(): void
    {
        config(['tpm.local_admin.password' => 's3cret-pass']);
        $this->post('/login', ['username' => 'admin', 'password' => 's3cret-pass']);
        $this->get('/logout')->assertRedirect('/login');
        $this->get('/tasks')->assertRedirect();
    }
}
