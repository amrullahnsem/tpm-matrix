<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Who is signed in and what they may open.
 *
 *   viewer     - a technician: own profile, own tasks and skills, OPL library
 *   supervisor - assess staff, see the plant directory, download reports
 *   admin      - everything, including Plant Setup and IT / System
 */
class Access
{
    public const SESSION_KEY = 'tpm_user';

    public const ROLES = ['viewer' => 0, 'supervisor' => 1, 'admin' => 2];

    public const PUBLIC_PATHS = ['login', 'logout', 'healthz', 'up', 'api/health', 'favicon.ico'];

    public const ADMIN_PREFIXES = ['admin', 'deployment'];

    public const VIEWER_PREFIXES = ['opl', 'api/opl', 'me', 'my-skills', 'tasks', 'training', 'api/scoring/rating-scale'];

    public function user(): ?array
    {
        $user = session(self::SESSION_KEY);

        return is_array($user) ? $user : null;
    }

    public function isAdmin(?array $user): bool
    {
        if (! $user) {
            return false;
        }
        $username = strtolower((string) ($user['username'] ?? ''));
        $local = ($user['source'] ?? '') === 'local'
            && $username === strtolower((string) config('tpm.local_admin.user'));

        return ($user['role'] ?? '') === 'admin' || $local || in_array($username, config('tpm.admin_users'), true);
    }

    public function roleOf(?array $user): string
    {
        if (! $user) {
            return '';
        }
        if ($this->isAdmin($user)) {
            return 'admin';
        }
        $role = (string) ($user['role'] ?? 'supervisor');

        return isset(self::ROLES[$role]) ? $role : 'supervisor';
    }

    /** True when the employee's supervisor field names this user. */
    public function supervises(array $user, object $employee): bool
    {
        $supervisor = strtolower((string) ($employee->supervisor ?? ''));
        if ($supervisor === '') {
            return false;
        }
        $display = strtolower(trim((string) ($user['display_name'] ?? '')));
        $username = strtolower(trim((string) ($user['username'] ?? '')));
        if ($display !== '' && str_contains($supervisor, $display)) {
            return true;
        }

        return $username !== ''
            && (str_contains($supervisor, "($username)") || str_contains($supervisor, '('.explode('.', $username)[0].')'));
    }

    /** The employee record that belongs to a signed-in user (by e-mail or username). */
    public function matchEmployee(array $user, iterable $employees): ?object
    {
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $username = strtolower(trim((string) ($user['username'] ?? '')));
        foreach ($employees as $employee) {
            $own = strtolower(trim((string) ($employee->email ?? '')));
            if ($own !== '' && ($own === $email || explode('@', $own)[0] === $username)) {
                return $employee;
            }
        }

        return null;
    }

    /**
     * Decide the role at sign-in and link the user to their own employee record.
     * Admins stay admins. Someone tracked in the matrix who supervises nobody and has
     * no supervisory job title becomes a viewer. Everyone else is a supervisor.
     */
    public function finalize(array $user): array
    {
        try {
            $employees = DB::table('employees')->where('is_active', 1)->get();
            $own = $this->matchEmployee($user, $employees);
            if ($own) {
                $user['employee_id'] = $own->id;
            }
            if (! $this->isAdmin($user)) {
                $hasTeam = $employees->contains(fn ($e) => $this->supervises($user, $e));
                $title = strtolower((string) ($user['title'] ?? ''));
                $senior = collect(config('tpm.supervisor_title_words'))->contains(fn ($word) => str_contains($title, $word));
                $user['role'] = ($own && ! $hasTeam && ! $senior) ? 'viewer' : 'supervisor';
            }
        } catch (\Throwable) {
            // never block sign-in because the lookup failed
        }

        return $user;
    }

    public function isPublic(string $path): bool
    {
        return in_array($path, self::PUBLIC_PATHS, true);
    }

    public function mayOpen(array $user, string $path): bool
    {
        $role = $this->roleOf($user);
        if ($this->startsWith($path, self::ADMIN_PREFIXES)) {
            return $role === 'admin';
        }
        if ($role !== 'viewer') {
            return true;
        }
        if ($path === '' || $this->startsWith($path, self::VIEWER_PREFIXES)) {
            return true;
        }
        $own = (string) ($user['employee_id'] ?? '');

        return $own !== '' && $this->startsWith($path, ["employee/$own", "api/employees/$own"]);
    }

    /** Only allow redirects to pages inside this site. */
    public function safeNext(?string $url): string
    {
        $url = trim((string) $url) ?: '/';
        if (! str_starts_with($url, '/') || str_starts_with($url, '//') || str_contains($url, '\\') || str_contains($url, '://')) {
            return '/';
        }

        return $url;
    }

    protected function startsWith(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
