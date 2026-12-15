<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\LdapAuth;
use App\Services\PlantSetup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/** IT / System, for IT administrators: sign-in settings, backup and maintenance. */
class SystemController extends Controller
{
    public const TABS = ['ldap', 'actions', 'windows', 'mysql', 'docker', 'linux'];

    public function index(Request $request, PlantSetup $setup)
    {
        $tab = (string) $request->query('tab', 'ldap');
        $password = (string) config('tpm.local_admin.password');

        return view('system', [
            'activeTab' => in_array($tab, self::TABS, true) ? $tab : 'ldap',
            'section' => 'system',
            'db' => $setup->databaseStats(),
            'ldap' => config('tpm.ldap'),
            'localAdmin' => (string) config('tpm.local_admin.user'),
            'localAdminOn' => $password !== '',
            'adminUsers' => config('tpm.admin_users'),
            'lookupAccount' => (string) config('tpm.ldap.bind_user') !== '',
            'server' => [
                'address' => config('app.url'),
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'environment' => app()->environment(),
                'debug' => (bool) config('app.debug'),
                'time' => now()->format('Y-m-d H:i:s'),
            ],
            'message' => $request->query('msg'),
            'error' => $request->query('err'),
        ]);
    }

    /** Can this server reach Active Directory right now? */
    public function ldapStatus(LdapAuth $ldap)
    {
        return response()->json($ldap->status());
    }

    /** Try a username and password. Nobody is signed in or out by this. */
    public function testLogin(Request $request, LdapAuth $ldap, Access $access)
    {
        [$user, $problem] = $ldap->attempt((string) $request->input('username', ''), (string) $request->input('password', ''));
        if (! $user) {
            return response()->json(['status' => 'error', 'error' => $problem], 401);
        }
        $user = $access->finalize($user);

        return response()->json(['status' => 'ok', 'user' => [
            'display_name' => $user['display_name'] ?? '', 'username' => $user['username'] ?? '', 'email' => $user['email'] ?? '',
            'department' => $user['department'] ?? '', 'role' => $access->roleOf($user), 'source' => $user['source'] ?? '',
        ]]);
    }

    /** Download a copy of the database file (SQLite only). */
    public function backup(PlantSetup $setup)
    {
        $db = $setup->databaseStats();
        if ($db->engine !== 'sqlite') {
            return $this->goTo('/admin/system', err: 'The data is on a '.$db->engine_display.' server. Back it up there, for example with mysqldump or HeidiSQL.', query: ['tab' => 'actions']);
        }
        if (! $db->file) {
            abort(404, 'Database file not found');
        }

        return response()->download($db->file, 'tpm_matrix_backup_'.now()->format('Ymd_His').'.sqlite', ['Content-Type' => 'application/x-sqlite3']);
    }

    /** Add any tables or columns a new version needs. Safe to run at any time. */
    public function migrate()
    {
        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (Throwable $problem) {
            report($problem);

            return $this->goTo('/admin/system', err: 'The update could not be completed. The details are in the server log.', query: ['tab' => 'actions']);
        }
        $nothing = str_contains(Artisan::output(), 'Nothing to migrate');

        return $this->goTo('/admin/system', $nothing ? 'The database structure is already up to date.' : 'Database structure updated.', query: ['tab' => 'actions']);
    }
}
