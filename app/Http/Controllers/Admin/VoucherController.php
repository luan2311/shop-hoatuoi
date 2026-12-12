<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\NoSql\AuditTrail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MongoDB\BSON\Regex;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

class VoucherController extends Controller
{
    public function index(Request $request): View
    {
        $query = $request->validate(['q' => ['nullable', 'string', 'max:50'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $filter = empty($query['q']) ? [] : ['code' => new Regex(preg_quote($query['q']), 'i')];
        $collection = $this->collection();
        $page = (int) ($query['page'] ?? 1);
        $rows = $collection->find($filter, ['sort' => ['code' => 1], 'skip' => ($page - 1) * 20, 'limit' => 20])->toArray();
        $vouchers = (new LengthAwarePaginator($rows, $collection->countDocuments($filter), 20, $page, ['path' => $request->url()]))->withQueryString();

        return view('admin.vouchers.index', compact('vouchers'));
    }

    public function edit(string $voucher): View
    {
        $record = $this->collection()->findOne(['code' => $voucher]);
        abort_if($record === null, 404);

        return view('admin.vouchers.form', compact('record'));
    }

    public function create(): View
    {
        $this->collection();

        return view('admin.vouchers.form', ['record' => null]);
    }

    public function store(Request $request, AuditTrail $audit): RedirectResponse
    {
        $code = strtoupper($request->validate(['code' => ['required', 'regex:/^[A-Za-z0-9_-]{1,50}$/D']])['code']);
        $payload = $this->attributes($request);
        try {
            $this->collection()->insertOne(['code' => $code, 'used' => 0] + $payload);
        } catch (BulkWriteException $exception) {
            if ($exception->getCode() !== 11000) {
                throw $exception;
            }
            throw ValidationException::withMessages(['code' => 'Mã này đã tồn tại.']);
        }
        $audit->record('VOUCHER_CREATED', $request->user(), $code);

        return to_route('admin.vouchers.index')->with('status', 'Đã tạo ưu đãi.');
    }

    public function update(Request $request, string $voucher, AuditTrail $audit): RedirectResponse
    {
        $updated = $this->collection()->updateOne(['code' => $voucher], ['$set' => $this->attributes($request)]);
        abort_if($updated->getMatchedCount() === 0, 404);
        $audit->record('VOUCHER_UPDATED', $request->user(), $voucher);

        return to_route('admin.vouchers.index')->with('status', 'Đã cập nhật ưu đãi.');
    }

    private function attributes(Request $request): array
    {
        $input = $request->validate([
            'kind' => ['required', Rule::in(['FIXED', 'PERCENT', 'FREESHIP'])],
            'value' => ['required', 'integer', 'min:0', $request->input('kind') === 'PERCENT' ? 'max:100' : 'max:1000000000'],
            'active' => ['required', 'boolean'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i', Rule::when($request->filled('starts_at'), 'after:starts_at')],
            'minimum' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'maximum_discount' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'total_limit' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'customer_limit' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
        ]);
        foreach (['starts_at', 'ends_at'] as $field) {
            $input[$field] = empty($input[$field]) ? null : Carbon::parse($input[$field], 'Asia/Ho_Chi_Minh')->timestamp;
        }
        foreach (['value', 'minimum', 'maximum_discount', 'total_limit', 'customer_limit'] as $field) {
            $input[$field] = isset($input[$field]) ? (int) $input[$field] : null;
        }
        $input['active'] = $request->boolean('active');

        return $input;
    }

    private function collection(): Collection
    {
        abort_unless(config('nosql.strict_srs'), 404);

        return DB::connection('mongodb')->getDatabase()->selectCollection('vouchers');
    }
}
