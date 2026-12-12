<?php

namespace App\Http\Middleware;

use App\Services\NoSql\SecureState;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\DB;
use Predis\PredisException;
use RedisException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademicRedisSession
{
    public function __construct(private SecureState $state, private SessionManager $sessions) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('nosql.strict_srs') || config('session.driver') !== 'redis') {
            return $next($request);
        }

        DB::connection('mongodb')->getDatabase()->command(['ping' => 1])->toArray();
        try {
            $this->state->requireAvailable();
        } catch (HttpExceptionInterface $error) {
            if (! $request->isMethodSafe() || ! $request->routeIs('home', 'products.*', 'contact.index', 'posts.*')) {
                throw $error;
            }
            config(['session.driver' => 'array']);
            $this->sessions->forgetDrivers();
            try {
                $response = $next($request);
                $response->headers->removeCookie(config('session.cookie'), config('session.path'), config('session.domain'));
                $response->headers->removeCookie('XSRF-TOKEN', config('session.path'), config('session.domain'));

                return $response;
            } finally {
                config(['session.driver' => 'redis']);
                $this->sessions->forgetDrivers();
            }
        }

        try {
            return $next($request);
        } catch (PredisException|RedisException) {
            abort(503, 'Dịch vụ phiên làm việc tạm thời gián đoạn. Vui lòng thử lại sau.');
        }
    }
}
