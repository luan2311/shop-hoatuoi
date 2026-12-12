<?php

namespace App\Services\NoSql;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\SalesService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class Projections
{
    public function __construct(private ReadCache $cache, private Bridge $bridge) {}

    public function targets(string $kind): array
    {
        return match ($kind) {
            'cart.changed' => ['redis'],
            'category.changed' => config('nosql.strict_srs') ? ['neo4j', 'redis'] : ['neo4j'],
            'audit.recorded', 'search.recorded' => ['cassandra'],
            'wishlist.changed' => ['neo4j', 'redis'],
            default => ['redis', 'cassandra', 'neo4j'],
        };
    }

    public function apply(string $target, array $event): void
    {
        $data = $event['data'];
        if ($event['kind'] === 'category.changed' && $target === 'neo4j') {
            $category = Category::where('code', $data['category'])->first();
            $this->bridge->call('neo4j.category', ['code' => $data['category'], 'category' => $category?->only(['name', 'slug'])]);

            return;
        }

        if ($target === 'redis') {
            $this->redis($event);
        } elseif ($target === 'cassandra') {
            $this->bridge->call('cassandra.event', ['id' => $event['_id'], 'kind' => $event['kind'], 'at' => $event['at']] + $data);
        } else {
            if ($event['kind'] === 'wishlist.changed') {
                $this->bridge->call('neo4j.wishlist', $data);

                return;
            }
            $codes = array_values(array_unique(array_merge(
                array_column($data['items'] ?? [], 'code'), isset($data['product']) ? [$data['product']] : [],
                isset($data['previous']) ? [$data['previous']] : [],
            )));
            $user = $data['user'] ?? null;
            $this->graph(
                $codes, $user,
                $event['kind'] === 'product.viewed' ? [$data['product']] : [],
                ($data['status'] ?? null) === 'Completed' ? $codes : [],
            );
            if (config('nosql.strict_srs') && in_array($event['kind'], ['admin.product.stopped', 'admin.product.resumed'], true)) {
                $this->cache->soft(fn () => $this->cache->redis()->set('revision:recommend', bin2hex(random_bytes(16))));
            }
            if (config('nosql.strict_srs') && isset($data['order'], $data['status'])) {
                $this->orderGraph($data['order'], $user, $data['status'], $data['items']);
            }
        }
    }

    public function orderGraph(string $code, string $user, string $status, array $items): void
    {
        $ranks = ['Pending' => 0, 'Processing' => 1, 'Shipped' => 2, 'Completed' => 3, 'Cancelled' => 4];
        $lines = [];
        foreach ($items as $item) {
            $sku = $item['code'];
            $lines[$sku] = ['code' => $sku, 'quantity' => ($lines[$sku]['quantity'] ?? 0) + (int) $item['quantity']];
        }
        $this->bridge->call('neo4j.order', [
            'order' => $code, 'user' => $user, 'status' => $status, 'revision' => $ranks[$status],
            'items' => $status === 'Cancelled' ? [] : array_values($lines),
        ]);
    }

    public function graph(array $codes, ?string $user = null, array $viewed = [], array $bought = []): void
    {
        $products = Product::whereIn('code', $codes)->get()->keyBy('code');
        $this->bridge->call('neo4j.write', [
            'products' => array_map(fn ($code) => [
                'code' => $code,
                'exists' => $products->has($code),
                'selling' => $products->get($code)?->is_selling ?? false,
                'category' => data_get($products->get($code)?->category, 'code'),
            ], $codes),
            'user' => $user,
            'viewed' => $viewed,
            'bought' => $bought,
        ]);
    }

    private function redis(array $event): void
    {
        $data = $event['data'];
        $redis = $this->cache->redis();
        if ($event['kind'] === 'wishlist.changed') {
            $redis->set('revision:recommend', bin2hex(random_bytes(16)));

            return;
        }
        if ($event['kind'] === 'product.viewed') {
            $date = CarbonImmutable::createFromTimestampMs($event['at'], 'UTC')->startOfDay();
            $expires = $date->addDays(90)->timestamp;
            if ($expires <= now()->timestamp) {
                return;
            }

            $redis->eval(<<<'LUA'
if redis.call('SISMEMBER', KEYS[3], ARGV[1]) == 1 then
    redis.call('EXPIRE', KEYS[3], 7776000, 'NX')
    return
end
if redis.call('SADD', KEYS[1], ARGV[1]) == 1 then
    redis.call('INCR', KEYS[2])
end
redis.call('EXPIREAT', KEYS[1], ARGV[2])
redis.call('EXPIRE', KEYS[3], 7776000, 'NX')
LUA, 3, 'view-seen:'.$date->format('Ymd').':'.$data['product'], 'views:product:'.$data['product'],
                'view-events:'.$data['product'], $event['_id'], $expires);

            return;
        }

        $keys = array_map(fn ($code) => 'cache:product:'.$code, array_column($data['items'] ?? [], 'code'));
        if (isset($data['product'])) {
            $keys[] = 'cache:product:'.$data['product'];
        }
        if (isset($data['previous'])) {
            $keys[] = 'cache:product:'.$data['previous'];
        }
        if (in_array($event['kind'], ['cart.changed', 'order.created'], true)) {
            $keys[] = 'cart:'.$data['user'];
        }
        $this->cache->invalidate(...$keys);
        if (str_starts_with($event['kind'], 'admin.product.')
            || in_array($event['kind'], ['product.changed', 'category.changed', 'order.created', 'order.status'], true)) {
            $this->cache->invalidateCatalog();
        }
        if ($event['kind'] === 'order.status') {
            $redis->publish(OrderStatusStream::channel($data['order']), 'changed');
        }

        if (($data['status'] ?? '') !== 'Completed') {
            return;
        }
        $date = CarbonImmutable::createFromTimestampMs($event['at'], 'UTC');
        $expires = $date->startOfDay()->addDays(config('nosql.ranking_days'))->timestamp;
        if ($expires <= now()->timestamp) {
            return;
        }
        $args = [];
        foreach ($data['items'] as $item) {
            $args[] = $item['quantity'];
            $args[] = $item['code'];
        }
        $periods = [
            [$date->format('Ymd'), $expires],
        ];
        if (config('nosql.strict_srs')) {
            $periods[] = ['month:'.$date->format('Ym'), $date->endOfMonth()->addDays(config('nosql.ranking_days'))->timestamp];
        }
        foreach ($periods as [$bucket, $until]) {
            $redis->eval(<<<'LUA'
if redis.call('SADD', KEYS[1], ARGV[1]) == 1 then
    for i = 3, #ARGV, 2 do
        redis.call('ZINCRBY', KEYS[2], ARGV[i], ARGV[i+1])
    end
end
redis.call('EXPIREAT', KEYS[1], ARGV[2])
redis.call('EXPIREAT', KEYS[2], ARGV[2])
LUA, 2, 'bestseller-events:'.$bucket, 'bestseller:'.$bucket, $data['order'], $until, ...$args);
        }
    }

    public function recommendations(Product $product, ?User $user): Collection
    {
        if (config('nosql.strict_srs')) {
            return $this->srsRecommendations($product, $user, false);
        }
        $codes = [];
        if (config('nosql.enabled')) {
            try {
                $codes = array_values(array_unique(array_column($this->bridge->call('neo4j.recommend', [
                    'code' => $product->code, 'user' => $user ? (string) $user->getKey() : null,
                ]), 'code')));
            } catch (Throwable $error) {
                logger()->warning('NoSQL graph read failed', ['type' => $error::class]);
            }
        }
        $eligible = Product::inStock()->where('code', '!=', $product->code);
        $found = $codes === [] ? collect() : (clone $eligible)->whereIn('code', $codes)->get()->keyBy('code');
        $related = collect($codes)->map(fn ($code) => $found->get($code))->filter()->take(4)->values();
        if ($related->count() < 4) {
            $related = $related->concat($eligible->where('category.code', data_get($product->category, 'code'))
                ->whereNotIn('code', $related->pluck('code')->all())->orderBy('code')->limit(4 - $related->count())->get());
        }

        return $related;
    }

    public function srsRecommendations(Product $product, ?User $user, bool $personal): Collection
    {
        $codes = [];
        if (! $personal || $user) {
            try {
                $codes = $this->cache->family('recommend', [
                    'personal' => $personal, 'code' => $product->code, 'user' => $personal ? (string) $user?->getKey() : '',
                ], $personal ? 900 : 3600, fn () => array_column($this->bridge->call($personal ? 'neo4j.personal' : 'neo4j.co-purchase', [
                    'code' => $product->code, 'user' => (string) $user?->getKey(),
                ], 0.5), 'code'));
            } catch (Throwable $error) {
                logger()->warning('NoSQL recommendation unavailable', ['type' => $error::class]);
            }
        }
        $excluded = [$product->code];
        if ($user) {
            $sales = app(SalesService::class);
            $excluded = array_merge($excluded, array_column($sales->cart($user)?->items ?? [], 'product_code'));
            if ($personal) {
                foreach ($sales->owned(Order::query(), $user)->where('status', 'Completed')->select('items')->cursor() as $order) {
                    $excluded = array_merge($excluded, array_column($order->items ?? [], 'product_code'));
                }
            }
        }

        $eligible = Product::inStock()->whereNotIn('code', array_unique($excluded));
        $products = (clone $eligible)->whereIn('code', $codes)->get()->keyBy('code');
        $found = collect($codes)->map(fn ($code) => $products->get($code))->filter()->unique('code')->take(8)->values();
        if ($found->count() < 8) {
            $fresh = $this->cache->soft(fn () => $this->cache->redis()->zrevrange('bestseller:'.now('UTC')->format('Ymd'), 0, 39), []);
            $fresh = array_diff($fresh, $found->pluck('code')->all());
            $ranked = (clone $eligible)->whereIn('code', $fresh)->get()->keyBy('code');
            $found = $found->concat(collect($fresh)->map(fn ($code) => $ranked->get($code))->filter())->take(8)->values();
        }
        if ($found->count() < 8) {
            $found = $found->concat($eligible->where('category.code', data_get($product->category, 'code'))
                ->whereNotIn('code', $found->pluck('code')->all())->orderBy('code')->limit(8 - $found->count())->get());
        }

        return $found;
    }

    public function health(): array
    {
        return array_column($this->healthSnapshot(), 'status', 'database');
    }

    public function healthSnapshot(): array
    {
        $checks = [
            'MongoDB' => function () {
                $db = DB::connection('mongodb')->getDatabase();
                $hello = $db->command(['hello' => 1])->toArray()[0];
                if (! isset($hello->setName) || ! $hello->isWritablePrimary) {
                    throw new \RuntimeException('Replica-set primary required');
                }

                return $db->command(['buildInfo' => 1])->toArray()[0]->version.' / '.$hello->setName;
            },
            'Redis' => fn () => $this->cache->redis()->ping() ? 'PONG' : 'Unavailable',
            'Cassandra' => fn () => $this->bridge->call('cassandra.health')['version'],
            'Neo4j' => fn () => $this->bridge->call('neo4j.health')['version'],
        ];
        $results = [];
        foreach ($checks as $name => $check) {
            $start = hrtime(true);
            try {
                $status = (string) $check();
            } catch (Throwable $error) {
                $status = 'Unavailable';
                logger()->warning('NoSQL health check failed', ['service' => $name, 'type' => $error::class]);
            }
            $results[] = ['database' => $name, 'status' => $status, 'elapsed_ms' => (hrtime(true) - $start) / 1_000_000];
        }

        return $results;
    }
}
