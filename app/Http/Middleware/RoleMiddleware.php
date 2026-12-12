<?php

namespace App\Http\Middleware;

use App\Services\NoSql\AuditTrail;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        if (! $request->user()) {
            abort(403, 'Bạn không có quyền truy cập trang này.');
        }

        $hasRole = false;
        foreach ($roles as $role) {
            if ($request->user()->hasRole($role)) {
                $hasRole = true;
                break;
            }
        }

        if (! $hasRole) {
            app(AuditTrail::class)->record('ACCESS_DENIED', $request->user(), $request->route()?->getName(), 'FAILED');
            abort(403, 'Bạn không có quyền truy cập trang này.');
        }

        return $next($request);
    }
}
