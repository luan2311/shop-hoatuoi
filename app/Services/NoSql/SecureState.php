<?php

namespace App\Services\NoSql;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;
use Predis\PredisException;
use RedisException;

class SecureState
{
    public function __construct(private ReadCache $cache) {}

    public function redis(): Connection
    {
        return $this->cache->redis();
    }

    public function requireAvailable(): void
    {
        $this->execute(fn () => $this->redis()->ping());
    }

    public function execute(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (PredisException|RedisException) {
            abort(503, 'Dịch vụ phiên làm việc tạm thời gián đoạn. Vui lòng thử lại sau.');
        }
    }

    public function limit(string $scope, string $subject, int $maximum, int $seconds): string
    {
        if (! config('nosql.strict_srs')) {
            return '';
        }

        $key = 'limit:'.$scope.':'.hash('sha256', $subject);
        $retry = (int) $this->execute(fn () => $this->redis()->eval(<<<'LUA'
local count = tonumber(redis.call('GET', KEYS[1]) or '0')
if count >= tonumber(ARGV[1]) then
    return math.max(1, redis.call('TTL', KEYS[1]))
end
if redis.call('INCR', KEYS[1]) == 1 then
    redis.call('EXPIRE', KEYS[1], ARGV[2])
end
return 0
LUA, 1, $key, $maximum, $seconds));
        abort_if($retry > 0, 429, 'Vượt quá số lần cho phép. Vui lòng thử lại sau.', ['Retry-After' => (string) $retry]);

        return $key;
    }

    public function start(Request $request, User $user): void
    {
        if (config('nosql.strict_srs')) {
            $request->session()->put('auth_revision', (string) ($user->auth_revision ?? ''));
        }
    }

    public function track(Request $request, User $user): void
    {
        $ttl = 60 * (int) config('session.lifetime');
        $index = 'sessions:user:'.$user->getKey();
        $member = hash_hmac('sha256', $request->session()->getId(), config('app.key'));
        $this->cache->soft(fn () => $this->redis()->eval(<<<'LUA'
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', ARGV[1])
redis.call('ZADD', KEYS[1], ARGV[2], ARGV[3])
redis.call('EXPIRE', KEYS[1], ARGV[4])
LUA, 1, $index, time(), time() + $ttl, $member, $ttl));
    }

    public function forget(Request $request, User $user): void
    {
        if (config('nosql.strict_srs')) {
            $member = $this->sessionDigest($request);
            DB::connection('mongodb')->getDatabase()->auth_session_revocations->updateOne(
                ['_id' => $member],
                ['$set' => ['expires_at' => new UTCDateTime(now()->addMinutes((int) config('session.lifetime') + 1))]],
                ['upsert' => true],
            );
            $this->cache->soft(fn () => $this->redis()->zrem('sessions:user:'.$user->getKey(), $member));
        }
    }

    public function revoked(Request $request): bool
    {
        return DB::connection('mongodb')->getDatabase()->auth_session_revocations->findOne(
            ['_id' => $this->sessionDigest($request)], ['projection' => ['_id' => 1]],
        ) !== null;
    }

    private function sessionDigest(Request $request): string
    {
        return hash_hmac('sha256', $request->session()->getId(), config('app.key'));
    }
}
