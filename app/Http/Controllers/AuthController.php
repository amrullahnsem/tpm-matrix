<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\LdapAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    public function __construct(protected Access $access, protected LdapAuth $ldap) {}

    public function show(Request $request)
    {
        $next = $this->access->safeNext($request->query('next'));
        if ($this->access->user()) {
            return redirect()->to(url($next));
        }

        return view('login', ['next' => $next, 'error' => null]);
    }

    public function login(Request $request)
    {
        $next = (string) $request->input('next', '/');
        [$user, $error] = $this->ldap->attempt((string) $request->input('username'), (string) $request->input('password'));
        if (! $user) {
            return response()->view('login', ['next' => $next, 'error' => $error], 401);
        }

        $request->session()->regenerate();
        $request->session()->put(Access::SESSION_KEY, $this->access->finalize($user));

        $target = $this->access->safeNext($next);

        return redirect()->to(url($target === '/' ? '/tasks' : $target), 303); // start with what is waiting
    }

    public function logout(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to(url('/login'), 303);
    }

    public function health()
    {
        try {
            DB::select('select 1');
            $database = 'connected';
        } catch (\Throwable) {
            $database = 'error';
        }

        return response()->json(['status' => $database === 'connected' ? 'ok' : 'degraded', 'app' => 'eflow-tpm-matrix', 'database' => $database]);
    }
}
