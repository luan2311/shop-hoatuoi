<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\NoSql\Bridge;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;
use Throwable;

class AuditController extends Controller
{
    public function __invoke(Request $request, Bridge $bridge): View
    {
        abort_unless(config('nosql.strict_srs'), 404);
        $filters = $request->validate([
            'user' => ['nullable', 'regex:/^[a-f0-9]{24}$/i'],
            'month' => ['nullable', 'date_format:Y-m'],
            'day' => ['nullable', 'date_format:Y-m-d'],
            'action' => ['nullable', 'regex:/^[A-Z_]{1,50}$/D'],
            'page_token' => ['nullable', 'string', 'max:4096'],
        ]);
        $user = $filters['user'] ?? null;
        $day = $filters['day'] ?? ($user ? null : now('UTC')->toDateString());
        $month = $day ? substr($day, 0, 7) : ($filters['month'] ?? now('UTC')->format('Y-m'));
        $params = ['user' => $user, 'bucket' => $user ? $month : $day, 'action' => $filters['action'] ?? null, 'day' => $day];
        $signature = hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
        if (! empty($filters['page_token'])) {
            try {
                $token = json_decode(Crypt::decryptString($filters['page_token']), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(400, 'Mã trang không hợp lệ.');
            }
            abort_unless(($token['signature'] ?? null) === $signature && is_string($token['paging'] ?? null), 400);
            $params['paging'] = $token['paging'];
        }
        $next = null;
        try {
            $result = $bridge->call('cassandra.audit', $params);
            $rows = $result['rows'];
            if (is_string($result['paging'])) {
                $next = Crypt::encryptString(json_encode(['signature' => $signature, 'paging' => $result['paging']], JSON_THROW_ON_ERROR));
            }
        } catch (Throwable $error) {
            $rows = null;
            logger()->warning('Không tải được nhật ký Cassandra.', ['type' => $error::class]);
        }

        return view('admin.nosql-audit', compact('rows', 'next', 'user', 'day', 'month'));
    }
}
