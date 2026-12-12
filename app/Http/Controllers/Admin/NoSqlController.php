<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\NoSql\Bridge;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class NoSqlController extends Controller
{
    public function __invoke(Request $request, Projections $projections, Outbox $outbox, Bridge $bridge, ReadCache $cache)
    {
        $filters = $request->validate([
            'product' => 'nullable|string|max:80',
            'user' => 'nullable|regex:/^[a-fA-F0-9]{24}$/',
            'month' => 'nullable|date_format:Y-m',
            'order' => 'nullable|string|max:80',
            'day' => 'nullable|date_format:Y-m-d',
        ]);
        $month = $filters['month'] ?? now('UTC')->format('Y-m');
        $day = $filters['day'] ?? now('UTC')->toDateString();
        $health = $projections->health();
        $pending = $this->read(fn () => $outbox->collection()->countDocuments(['pending' => true]));
        $retry = $this->read(fn () => $outbox->collection()->countDocuments(['pending' => true, 'errors.0' => ['$exists' => true]]));
        $completed = $this->read(fn () => $outbox->collection()->countDocuments(['pending' => false, 'state' => ['$ne' => 'failed']]));
        $failed = $this->read(fn () => $outbox->collection()->countDocuments(['state' => 'failed']));
        $redisInfo = ($health['Redis'] ?? null) === 'PONG' ? $cache->soft(fn () => $cache->redis()->info('server')) : null;
        $redisVersion = $redisInfo['Server']['redis_version'] ?? $redisInfo['redis_version'] ?? null;
        $product = $this->read(fn () => isset($filters['product'])
            ? Product::where('code', $filters['product'])->first()
            : Product::inStock()->orderBy('code')->first());

        $views = $product ? $cache->soft(fn () => (int) $cache->redis()->get('views:product:'.$product->code)) : null;
        $metrics = $cache->soft(fn () => $cache->redis()->hgetall('metrics:cache'));
        $bestsellers = $cache->soft(fn () => $cache->redis()->zrevrange('bestseller:'.str_replace('-', '', $day), 0, 9, ['withscores' => true]));
        $monthlyBestsellers = config('nosql.strict_srs') ? $cache->soft(fn () => $cache->redis()
            ->zrevrange('bestseller:month:'.str_replace('-', '', $month), 0, 9, ['withscores' => true])) : null;
        $activity = isset($filters['user'])
            ? $this->read(fn () => $bridge->call('cassandra.activity', ['user' => $filters['user'], 'bucket' => $month]))
            : [];
        $productViews = $product
            ? $this->read(fn () => $bridge->call('cassandra.product-views', ['product' => $product->code, 'bucket' => $day]))
            : [];
        $timeline = isset($filters['order'])
            ? $this->read(fn () => $bridge->call('cassandra.order', ['order' => $filters['order']]))
            : [];
        $statistics = config('nosql.strict_srs')
            ? $this->read(fn () => $bridge->call('cassandra.statistics', ['day' => $day]))
            : null;
        $topViewed = null;
        if (config('nosql.strict_srs')) {
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');
            $topViewed = $this->read(fn () => $outbox->collection()->aggregate([
                ['$match' => ['kind' => 'product.viewed', 'at' => [
                    '$gte' => $end->subDays(6)->getTimestampMs(),
                    '$lt' => $end->addDay()->getTimestampMs(),
                ]]],
                ['$group' => ['_id' => '$data.product', 'views' => ['$sum' => 1]]],
                ['$sort' => ['views' => -1, '_id' => 1]],
                ['$limit' => 10],
            ])->toArray());
        }
        $recommendations = $product ? ($this->read(fn () => $projections->recommendations($product, null)) ?? collect()) : collect();

        $canBackup = app()->isLocal() && config('database.connections.mongodb.database') === 'shop_hoatuoi_nosql_demo';
        $backup = $canBackup ? $this->read(fn () => DB::connection('mongodb')->getDatabase()
            ->nosql_backup_requests->findOne(['_id' => 'mongo-demo'])) : null;

        return view('admin.nosql', compact('canBackup', 'backup', 'filters', 'month', 'day', 'health', 'pending', 'retry', 'product',
            'views', 'metrics', 'bestsellers', 'activity', 'productViews', 'timeline', 'recommendations', 'completed', 'redisVersion', 'statistics', 'failed', 'monthlyBestsellers', 'topViewed'));
    }

    private function read(callable $query): mixed
    {
        try {
            return $query();
        } catch (Throwable $error) {
            logger()->warning('NoSQL admin read failed', ['type' => $error::class]);

            return null;
        }
    }
}
