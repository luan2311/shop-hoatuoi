<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductBrowseRequest;
use App\Models\Category;
use App\Models\Product;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\CommandException;

class ProductController extends Controller
{
    /**
     * Danh sách sản phẩm (hỗ trợ phân trang 12 sp/trang, lọc danh mục, tìm kiếm và sắp xếp)
     * Port từ C# MVC tat_ca_san_pham / bo_hoa_tuoi / ... trong SanPhamController.cs
     */
    public function index(ProductBrowseRequest $request)
    {
        $query = Product::selling();
        $currentCategory = null;

        if ($id = $request->validated('category_id')) {
            $currentCategory = Category::findOrFail($id);
            $query->where('category.code', $currentCategory->code);
        }

        if ($slug = $request->validated('category_slug')) {
            $currentCategory = Category::where('slug', $slug)->first();
            $query->where('category.code', $currentCategory?->code ?? '__missing_category__');
        }

        $keyword = trim($request->validated('q') ?? '');
        if ($keyword !== '') {
            $query->matchingKeyword($keyword);
        }

        $sort = $request->validated('sort');
        [$column, $direction] = match ($sort) {
            'price-asc' => ['price', 'asc'],
            'price-desc' => ['price', 'desc'],
            'alpha-asc' => ['name', 'asc'],
            'alpha-desc' => ['name', 'desc'],
            default => ['code', 'asc'],
        };

        foreach (['min_price' => '>=', 'max_price' => '<='] as $bound => $operator) {
            if ($request->filled($bound)) {
                $query->where('price', $operator, $request->integer($bound));
            }
        }
        $cache = app(ReadCache::class);
        $page = $request->integer('page', 1);
        $parameters = [
            'page' => $page, 'category' => $currentCategory?->code, 'slug' => $slug ?? '',
            'q' => $keyword, 'sort' => $sort ?? 'default',
            'min' => $request->filled('min_price') ? $request->integer('min_price') : null,
            'max' => $request->filled('max_price') ? $request->integer('max_price') : null,
        ];
        $result = $cache->family('catalog', $parameters, 300, function () use ($query, $column, $direction, $page): array {
            $items = $query->orderBy($column, $direction)->orderBy('_id')->paginate(12, ['*'], 'page', $page);

            return [
                'total' => $items->total(),
                'items' => $items->getCollection()->map(fn (Product $product) => $this->cacheProduct($product))->all(),
            ];
        });
        $products = (new LengthAwarePaginator(
            array_map(fn (array $row) => (new Product)->newFromBuilder($row), $result['items']),
            $result['total'], 12, $page, ['path' => $request->url()],
        ))->withQueryString();
        $categories = collect($cache->family('categories', [], 3600, fn () => Category::orderBy('name')->get()
            ->map(fn (Category $item) => ['id' => (string) $item->getKey()] + $item->only(['code', 'slug', 'name']))->all()))
            ->map(fn (array $row) => (new Category)->newFromBuilder($row));

        return view('products.index', [
            'products' => $products,
            'categories' => $categories,
            'currentCategory' => $currentCategory,
            'currentSort' => $sort ?? 'default',
            'keyword' => $keyword,
        ]);
    }

    /**
     * Chi tiết sản phẩm & 4 sản phẩm liên quan
     * Port từ C# MVC chi_tiet_san_pham(string id) trong SanPhamController.cs
     */
    public function show(string $slug)
    {
        $product = Product::where('slug', $slug)
            ->orWhere('code', $slug)
            ->firstOrFail();

        if (config('nosql.enabled')) {
            $request = request();
            $user = $request->user();
            $viewer = $user ? (string) $user->getKey() : $request->session()->getId();
            $outbox = app(Outbox::class);
            if (! preg_match('/bot|crawler|spider|slurp/i', (string) $request->userAgent())) {
                $outbox->bestEffort(fn () => $this->recordView($outbox, $product->code, $viewer, $user ? $viewer : null));
            }
            $relatedProducts = app(Projections::class)->recommendations($product, $user);
        } else {
            $relatedProducts = Product::selling()->where('category.code', data_get($product->category, 'code'))
                ->where('_id', '!=', $product->getKey())
                ->orderBy('code')
                ->limit(4)
                ->get();
        }

        $recentProducts = collect();
        $personalProducts = collect();
        if (config('nosql.strict_srs')) {
            $personalProducts = app(Projections::class)->srsRecommendations($product, request()->user(), true);
        }
        if (config('nosql.strict_srs') && ($user = request()->user())) {
            $cache = app(ReadCache::class);
            $codes = $cache->soft(fn () => $cache->redis()->eval(<<<'LUA'
redis.call('LREM', KEYS[1], 0, ARGV[1])
redis.call('LPUSH', KEYS[1], ARGV[1])
redis.call('LTRIM', KEYS[1], 0, 9)
redis.call('EXPIRE', KEYS[1], 2592000)
return redis.call('LRANGE', KEYS[1], 0, 9)
LUA, 1, 'recent:'.$user->getKey(), $product->code), []);
            $byCode = Product::selling()->whereIn('code', $codes)->get()->keyBy('code');
            $recentProducts = collect($codes)->map(fn ($code) => $byCode->get($code))->filter()->values();
        }

        return view('products.show', compact('product', 'relatedProducts', 'recentProducts', 'personalProducts'));
    }

    /**
     * Tìm kiếm realtime qua AJAX (gợi ý dropdown ở thanh search header)
     * Port từ C# MVC SearchAjax(string keyword) trong SanPhamController.cs
     */
    public function searchAjax(ProductBrowseRequest $request)
    {
        $keyword = trim($request->validated('q') ?? '');
        if ($keyword === '') {
            return response()->json(['products' => []]);
        }

        $cache = app(ReadCache::class);
        $keyword = preg_replace('/\s+/u', ' ', $keyword) ?? $keyword;
        $products = $cache->family('search', ['q' => mb_strtolower($keyword)], 120, function () use ($keyword): array {
            $codes = [];
            if (config('nosql.strict_srs') && preg_match('/[\p{L}\p{N}]/u', $keyword)) {
                try {
                    $rows = DB::connection('mongodb')->getDatabase()->products->find([
                        '$text' => ['$search' => $keyword], 'is_selling' => ['$ne' => false],
                    ], ['projection' => ['code' => 1], 'sort' => ['score' => ['$meta' => 'textScore'], 'code' => 1], 'limit' => 6]);
                    foreach ($rows as $row) {
                        $codes[] = (string) $row['code'];
                    }
                } catch (CommandException $error) {
                    if ($error->getCode() !== 27) {
                        throw $error;
                    }
                }
            }
            $rows = $codes === []
                ? Product::selling()->matchingKeyword($keyword)->orderBy('code')->limit(6)->get()
                : Product::selling()->whereIn('code', $codes)->get()->sortBy(fn ($product) => array_search($product->code, $codes, true))->values();

            return $rows->map(fn (Product $product) => [
                'id' => (string) $product->getKey(),
                'code' => $product->code,
                'name' => $product->name,
                'price' => $product->price,
                'formatted_price' => $product->formatted_price,
                'slug' => $product->slug,
                'image_url' => $product->image_url ?? asset('storage/products/'.$product->image),
                'url' => route('products.show', $product->slug),
            ])->all();
        });
        if (config('nosql.strict_srs')) {
            $outbox = app(Outbox::class);
            $term = str_contains($keyword, '@') || preg_match('/\d{7,}/', $keyword) ? '[đã lọc]' : mb_strtolower($keyword);
            $outbox->bestEffort(fn () => $outbox->record('search:'.Str::ulid(), 'search.recorded', [
                'term' => $term, 'matches' => count($products),
            ]));
        }

        return response()->json(['products' => $products]);
    }

    private function cacheProduct(Product $product): array
    {
        return ['id' => (string) $product->getKey()] + $product->only([
            'code', 'name', 'slug', 'price', 'image', 'description', 'stock', 'status', 'brand', 'category', 'is_selling',
        ]);
    }

    private function recordView(Outbox $outbox, string $code, string $viewer, ?string $user): void
    {
        $id = hash('sha256', $viewer."\0".$code);
        $data = ['product' => $code, 'user' => $user];
        if (! config('nosql.strict_srs')) {
            $window = intdiv(now()->timestamp, 900);
            $outbox->record('view:'.hash('sha256', $viewer.'|'.$code.'|'.$window), 'product.viewed', $data);

            return;
        }
        $db = DB::connection('mongodb');
        $markers = $db->getDatabase()->view_markers;
        // Create the stable key independently so competing transactions only update a known document.
        $markers->updateOne(['_id' => $id], ['$setOnInsert' => [
            'until' => new UTCDateTime(0), 'expires_at' => new UTCDateTime(now()->addMinute()),
        ]], ['upsert' => true]);
        $db->transaction(function () use ($db, $markers, $id, $outbox, $data): void {
            $now = now();
            $next = new UTCDateTime($now->copy()->addMinutes(10));
            if ($markers->updateOne(['_id' => $id, 'until' => ['$lte' => new UTCDateTime($now)]], [
                '$set' => ['until' => $next, 'expires_at' => $next],
            ], ['session' => $db->getSession()])->getModifiedCount() === 1) {
                $outbox->record('view:'.Str::ulid(), 'product.viewed', $data, $now->getTimestampMs());
            }
        }, attempts: 5);
    }

    /**
     * Lấy thông tin sản phẩm dạng JSON qua AJAX (dùng cho modal xem nhanh / add to cart)
     * Port từ C# MVC GetProductInfo(string id) trong SanPhamController.cs
     */
    public function getProductInfo(string $id)
    {
        $product = app(ReadCache::class)->product($id, fn () => Product::where('code', $id)
            ->orWhere('_id', $id)
            ->orWhere('slug', $id)
            ->first());

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy sản phẩm',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'product' => [
                'id' => (string) $product->getKey(),
                'MaSP' => $product->code,
                'TenSP' => $product->name,
                'GiaBan' => $product->price,
                'formatted_price' => $product->formatted_price,
                'AnhSP' => $product->image,
                'image_url' => $product->image_url ?? asset('storage/products/'.$product->image),
                'MoTaSP' => $product->description,
                'SoLuongTon' => $product->stock,
                'TinhTrang' => $product->status,
                'ThuongHieu' => $product->brand,
                'TenLoai' => data_get($product->category, 'name'),
                'Slug' => $product->slug,
            ],
        ]);
    }

    /**
     * RESTful API: Lấy toàn bộ danh sách sản phẩm
     * Port từ C# Web API GetAllSanPham trong APIController/SanPhamController.cs
     */
    public function apiIndex()
    {
        $products = Product::orderBy('code')->get()->map(fn (Product $p) => [
            'id' => (string) $p->getKey(),
            'code' => $p->code,
            'name' => $p->name,
            'slug' => $p->slug,
            'price' => $p->price,
            'formatted_price' => $p->formatted_price,
            'image' => $p->image,
            'image_url' => $p->image_url ?? asset('storage/products/'.$p->image),
            'stock' => $p->stock,
            'status' => $p->status,
            'brand' => $p->brand,
            'category' => $p->category,
        ]);

        return response()->json($products);
    }

    /**
     * RESTful API: Lấy chi tiết sản phẩm theo mã SP hoặc ID
     * Port từ C# Web API GetSanPhamById(string id) trong APIController/SanPhamController.cs
     */
    public function apiShow(string $id)
    {
        $product = app(ReadCache::class)->product($id, fn () => Product::where('code', $id)
            ->orWhere('_id', $id)
            ->orWhere('slug', $id)
            ->first());

        if (! $product) {
            return response()->json(['message' => 'Không tìm thấy sản phẩm'], 404);
        }

        return response()->json([
            'id' => (string) $product->getKey(),
            'code' => $product->code,
            'name' => $product->name,
            'slug' => $product->slug,
            'price' => $product->price,
            'formatted_price' => $product->formatted_price,
            'image' => $product->image,
            'image_url' => $product->image_url ?? asset('storage/products/'.$product->image),
            'description' => $product->description,
            'stock' => $product->stock,
            'status' => $product->status,
            'brand' => $product->brand,
            'category' => $product->category,
        ]);
    }
}
