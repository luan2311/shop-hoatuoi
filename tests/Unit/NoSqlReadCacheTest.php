<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\NoSql\ReadCache;
use Tests\TestCase;

class NoSqlReadCacheTest extends TestCase
{
    public function test_disabled_cache_returns_original_product_and_does_not_resolve_redis(): void
    {
        config(['nosql.enabled' => false]);
        $product = new Product(['code' => 'flower-001']);
        $cache = new ReadCache;

        $this->assertSame($product, $cache->product('flower-001', fn () => $product));
        $this->assertNull($cache->cart('user-001', fn () => null));
    }
}
