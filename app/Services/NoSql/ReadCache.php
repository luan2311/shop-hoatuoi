<?php

namespace App\Services\NoSql;

use App\Models\Cart;
use App\Models\Product;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Throwable;

class ReadCache
{
    public function redis(): Connection
    {
        return Redis::connection('flower');
    }

    public function family(string $group, array $parameters, int $ttl, callable $load): array
    {
        if (! config('nosql.strict_srs')) {
            return $load();
        }
        ksort($parameters);
        $versionKey = 'revision:'.$group;
        $version = $this->soft(fn () => $this->redis()->get($versionKey) ?? '');
        if ($version === null) {
            return $load();
        }
        $key = 'listing:'.$group.':'.hash('sha256', json_encode([$version, $parameters], JSON_THROW_ON_ERROR));
        $cached = $this->soft(fn () => $this->redis()->eval(<<<'LUA'
if (redis.call('GET', KEYS[1]) or '') ~= ARGV[1] then return false end
local data = redis.call('GET', KEYS[2])
if data then redis.call('HINCRBY', KEYS[3], ARGV[2], 1) end
return data or false
LUA, 3, $versionKey, $key, 'metrics:cache', $version, $group.'_hit'));
        if (is_string($cached) && is_array($data = json_decode($cached, true))) {
            return $data;
        }

        $data = $load();
        $this->soft(fn () => $this->redis()->eval(<<<'LUA'
if (redis.call('GET', KEYS[1]) or '') == ARGV[1] then
    redis.call('SET', KEYS[2], ARGV[2], 'EX', ARGV[3])
    redis.call('HINCRBY', KEYS[3], ARGV[4], 1)
end
LUA, 3, $versionKey, $key, 'metrics:cache', $version, json_encode($data, JSON_THROW_ON_ERROR), $ttl, $group.'_miss'));

        return $data;
    }

    public function invalidateCatalog(): void
    {
        if (config('nosql.strict_srs')) {
            foreach (['catalog', 'homepage', 'categories', 'search', 'recommend'] as $group) {
                $this->redis()->set('revision:'.$group, bin2hex(random_bytes(16)));
            }
        }
    }

    public function product(string $input, callable $load): ?Product
    {
        $data = $this->remember('cache:product:'.$input, 'product', config('nosql.product_ttl'), function () use ($load, $input) {
            $product = $load();
            if ($product?->code !== $input) {
                return [$product, null];
            }

            return [$product, ['id' => (string) $product->getKey()] + $product->only([
                'code', 'name', 'slug', 'price', 'image', 'description', 'stock', 'status', 'brand', 'category',
            ])];
        });

        return is_array($data) ? (new Product)->newFromBuilder($data) : $data;
    }

    public function cart(string $user, callable $load): ?Cart
    {
        $data = $this->remember('cart:'.$user, 'cart', config('nosql.cart_ttl'), function () use ($load) {
            $cart = $load();

            return [$cart, ['items' => $cart?->items ?? []]];
        });

        return is_array($data) ? (new Cart)->newFromBuilder($data) : $data;
    }

    private function remember(string $key, string $kind, int $ttl, callable $load): mixed
    {
        if (! config('nosql.enabled')) {
            return $load()[0];
        }

        [$cached, $version] = $this->soft(fn () => $this->redis()->eval(<<<'LUA'
local value = redis.call('GET', KEYS[1])
if value then
    redis.call('HINCRBY', KEYS[3], ARGV[1], 1)
end
return {value or false, redis.call('GET', KEYS[2]) or ''}
LUA, 3, $key, 'version:'.$key, 'metrics:cache', $kind.'_hit'), [null, null]);
        if (is_string($cached)) {
            $decoded = json_decode($cached, true);
            if (is_array($decoded) && ($kind === 'cart' ? isset($decoded['items']) : isset($decoded['code']))) {
                return $decoded;
            }
        }

        [$value, $data] = $load();
        if ($version !== null) {
            $this->soft(function () use ($key, $kind, $ttl, $version, $data): void {
                $redis = $this->redis();
                $redis->hincrby('metrics:cache', $kind.'_miss', 1);
                if ($data !== null) {
                    $redis->eval(<<<'LUA'
if (redis.call('GET', KEYS[1]) or '') == ARGV[1] then
    redis.call('SET', KEYS[2], ARGV[2], 'EX', ARGV[3])
end
LUA, 2, 'version:'.$key, $key, $version, json_encode($data, JSON_THROW_ON_ERROR), $ttl);
                }
            });
        }

        return $value;
    }

    public function invalidate(string ...$keys): void
    {
        foreach (array_unique($keys) as $key) {
            $this->redis()->eval(<<<'LUA'
redis.call('SET', KEYS[1], ARGV[1], 'EX', 691200)
redis.call('DEL', KEYS[2])
LUA, 2, 'version:'.$key, $key, bin2hex(random_bytes(16)));
        }
    }

    public function soft(callable $operation, mixed $fallback = null): mixed
    {
        try {
            return $operation();
        } catch (Throwable $error) {
            logger()->warning('NoSQL Redis operation failed', ['type' => $error::class]);

            return $fallback;
        }
    }
}
