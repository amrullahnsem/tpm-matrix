<?php

namespace App\Http\Middleware;

use App\Providers\AppServiceProvider;
use App\Services\Access;
use App\Services\TaskBoard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Every page needs a sign-in, and each role only opens its own pages. */
class RequireLogin
{
    public function __construct(protected Access $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Nothing looked up for an earlier request may be shown on this one.
        app(TaskBoard::class)->forget();

        $path = trim($request->path(), '/');
        $base = AppServiceProvider::basePath();
        if ($base !== '' && ($path === $base || str_starts_with($path, $base.'/'))) {
            $path = ltrim(substr($path, strlen($base)), '/'); // the proxy kept the folder
        }
        if ($this->access->isPublic($path)) {
            return $next($request);
        }

        $isApi = str_starts_with($path, 'api/');
        $user = $this->access->user();
        if (! $user) {
            if ($isApi) {
                return response()->json(['error' => 'Please sign in first.'], 401);
            }
            $target = '/'.$path.($request->getQueryString() ? '?'.$request->getQueryString() : '');

            return redirect()->to(url('/login').'?next='.rawurlencode($target));
        }

        if (! $this->access->mayOpen($user, $path)) {
            if ($isApi) {
                return response()->json(['error' => 'Forbidden: you do not have access to this.'], 403);
            }

            return response()->view('forbidden', [], 403);
        }

        return $next($request);
    }
}
