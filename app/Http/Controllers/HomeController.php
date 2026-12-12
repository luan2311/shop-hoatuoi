<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Product;
use App\Services\NoSql\ReadCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    public function index()
    {
        // Mỗi khối trên trang chủ lấy 8 sản phẩm theo danh mục (như Trang_chu của đồ án cũ)
        $byCategory = fn (string $slug) => $this->cachedProducts($slug, fn () => Product::selling()->inCategory($slug)->take(8)->get());

        return view('home', [
            'banChay' => $this->cachedProducts('bestsellers', fn () => $this->banChay(8)),
            'boHoaTuoi' => $byCategory('bo-hoa-tuoi'),
            'keHoa' => $byCategory('ke-chuc-mung'),
            'gioHoa' => $byCategory('gio-hoa-chuc-mung'),
            'hoaSap' => $byCategory('hoa-sap'),
            'hoaCuoi' => $byCategory('hoa-cuoi'),
            'tinTucMoi' => Post::orderBy('published_at', 'desc')->orderBy('_id', 'desc')->take(3)->get(),
        ]);
    }

    private function cachedProducts(string $group, callable $load): Collection
    {
        $cache = app(ReadCache::class);

        return collect($cache->family('homepage', ['group' => $group], 600, fn () => $load()
            ->map(fn (Product $product) => ['id' => (string) $product->getKey()] + $product->only([
                'code', 'name', 'slug', 'price', 'image', 'stock', 'status', 'category', 'is_selling',
            ]))->all()))->map(fn (array $row) => (new Product)->newFromBuilder($row));
    }

    // Bán chạy: cộng số lượng theo product_code trong orders.items (bỏ đơn đã hủy),
    // thiếu thì bù bằng sản phẩm mới nhất
    private function banChay(int $limit)
    {
        $sold = [];
        $rows = DB::connection('mongodb')->getDatabase()->selectCollection('orders')->aggregate([
            ['$match' => ['status' => config('nosql.strict_srs') ? 'Completed' : ['$ne' => 'Cancelled']]],
            ['$unwind' => '$items'],
            ['$group' => ['_id' => '$items.product_code', 'sold' => ['$sum' => '$items.quantity']]],
            ['$sort' => ['sold' => -1]],
            ['$limit' => $limit],
        ]);
        foreach ($rows as $row) {
            $sold[$row['_id']] = $row['sold'];
        }

        $codes = array_keys($sold);
        $products = Product::selling()->whereIn('code', $codes)->get()
            ->sortBy(fn ($product) => array_search($product->code, $codes))
            ->values();

        if ($products->count() < $limit) {
            $products = $products->concat(
                Product::selling()->whereNotIn('code', $codes)->orderBy('_id', 'desc')->take($limit - $products->count())->get()
            );
        }

        return $products;
    }
}
