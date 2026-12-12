<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\NoSql\Outbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;

class NoSqlOperationsController extends Controller
{
    public function export(): JsonResponse
    {
        abort_unless(app()->isLocal(), 404);
        $academic = DB::connection('mongodb')->getClient()->selectDatabase('shop_hoatuoi_nosql_academic');
        $data = $academic->orders->find(['order_code' => ['$regex' => '^AC-HD-']], [
            'projection' => ['_id' => 0, 'order_code' => 1, 'status' => 1, 'total_amount' => 1, 'items.product_code' => 1, 'items.quantity' => 1],
            'sort' => ['order_code' => 1], 'limit' => 500,
        ])->toArray();

        return response()->json(['orders' => $data], headers: [
            'Content-Disposition' => 'attachment; filename="flower-academic-orders.json"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function backup(): RedirectResponse
    {
        $db = DB::connection('mongodb')->getDatabase();
        abort_unless(app()->isLocal() && $db->getDatabaseName() === 'shop_hoatuoi_nosql_demo', 404);
        $db->nosql_backup_requests->updateOne(['_id' => 'mongo-demo'], [[
            '$set' => ['state' => ['$cond' => [
                ['$in' => ['$state', ['queued', 'running']]], '$state', 'queued',
            ]]],
        ]], ['upsert' => true]);

        return to_route('admin.nosql')->with('status', 'Đã yêu cầu sao lưu MongoDB demo.');
    }

    public function retry(Outbox $outbox): RedirectResponse
    {
        $result = $outbox->collection()->updateMany(
            ['pending' => true, 'errors.0' => ['$exists' => true], 'lease' => ['$exists' => false]],
            ['$set' => ['due' => new UTCDateTime]],
        );

        $failed = $outbox->collection()->updateMany(['state' => 'failed'], [
            '$set' => ['pending' => true, 'state' => 'retry', 'due' => new UTCDateTime, 'attempts' => 0],
        ]);

        return to_route('admin.nosql')->with('status', 'Sự kiện đã lên lịch thử lại: '.($result->getModifiedCount() + $failed->getModifiedCount()));
    }
}
