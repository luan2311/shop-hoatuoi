<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\UTCDateTime;

class DashboardController extends Controller
{
    private const REVENUE_TIMEZONE = 'Asia/Ho_Chi_Minh';

    private const REVENUE_AMOUNT = ['$ifNull' => ['$total', '$total_amount', 0]];

    /**
     * Display the main admin dashboard view.
     */
    public function index()
    {
        $totalCategories = Category::count();
        $totalProducts = Product::count();
        $totalOrders = Order::count();
        $totalUsers = User::count();

        // Thống kê doanh thu và đơn hoàn thành (tương tự Dashboard C# ASP.NET MVC 5)
        $completedOrders = Order::where('status', 'Completed')->count();
        $orders = DB::connection('mongodb')->getDatabase()->selectCollection('orders');
        $revenue = $orders->aggregate([
            ['$match' => ['status' => 'Completed']],
            ['$group' => ['_id' => null, 'revenue' => ['$sum' => self::REVENUE_AMOUNT]]],
        ])->toArray();
        $totalRevenue = (float) ($revenue[0]['revenue'] ?? 0);

        // Đơn hàng gần đây
        $recentOrders = Order::with('user')->latest()->take(10)->get();
        $recentProducts = Product::with('categoryRecord')->latest()->take(6)->get();

        // Top sản phẩm bán chạy nhất (Tính từ embedded items của orders hoặc CTHD)
        $topSellingProducts = collect();
        try {
            $ordersForStats = Order::where('status', 'Completed')->get();

            $productSales = [];
            foreach ($ordersForStats as $ord) {
                foreach ($ord->items ?? [] as $it) {
                    $pName = $it['product_name'] ?? $it['product_code'] ?? 'Sản phẩm';
                    $qty = (int) ($it['quantity'] ?? 1);
                    $price = (float) ($it['subtotal'] ?? (($it['price'] ?? 0) * $qty));

                    if (! isset($productSales[$pName])) {
                        $productSales[$pName] = [
                            'product_name' => $pName,
                            'quantity' => 0,
                            'total_amount' => 0,
                        ];
                    }
                    $productSales[$pName]['quantity'] += $qty;
                    $productSales[$pName]['total_amount'] += $price;
                }
            }

            $topSellingProducts = collect($productSales)
                ->sortByDesc('total_amount')
                ->take(3)
                ->map(fn ($p) => (object) $p)
                ->values();
        } catch (\Throwable $e) {
            $topSellingProducts = collect();
        }

        $categoriesWithCounts = Category::take(6)->get()->map(function ($cat) {
            $cat->products_count = Product::where('category.code', $cat->code)
                ->orWhere('category.slug', $cat->slug)
                ->orWhere('category_id', (string) $cat->id)
                ->count();

            return $cat;
        });

        $today = CarbonImmutable::today(self::REVENUE_TIMEZONE);

        return view('admin.dashboard', compact(
            'today',
            'totalCategories',
            'totalProducts',
            'totalOrders',
            'totalUsers',
            'totalRevenue',
            'completedOrders',
            'recentOrders',
            'recentProducts',
            'topSellingProducts',
            'categoriesWithCounts'
        ));
    }

    /** Get completed-order revenue by creation date in Vietnam local time. */
    public function getRevenueData(Request $request): JsonResponse
    {
        $dates = $request->validate([
            'fromDate' => ['nullable', 'date_format:Y-m-d'],
            'toDate' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $today = CarbonImmutable::today(self::REVENUE_TIMEZONE);
        $start = isset($dates['fromDate']) ? $today->setDateFrom($dates['fromDate']) : $today->subDays(30);
        $end = isset($dates['toDate']) ? $today->setDateFrom($dates['toDate']) : $today;
        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }
        if ($end->gt($start->addDays(365))) {
            throw ValidationException::withMessages(['toDate' => 'Khoảng thời gian không được vượt quá 365 ngày.']);
        }

        $rows = DB::connection('mongodb')->getDatabase()->selectCollection('orders')->aggregate([
            ['$match' => ['status' => 'Completed', 'created_at' => [
                '$gte' => new UTCDateTime($start),
                '$lt' => new UTCDateTime($end->addDay()),
            ]]],
            ['$group' => [
                '_id' => ['$dateToString' => ['date' => '$created_at', 'format' => '%d/%m/%Y', 'timezone' => self::REVENUE_TIMEZONE]],
                'revenue' => ['$sum' => self::REVENUE_AMOUNT],
            ]],
        ]);
        $revenueByDay = [];
        foreach ($rows as $row) {
            $revenueByDay[$row['_id']] = (float) $row['revenue'];
        }

        $series = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->format('d/m/Y');
            $series[] = ['date' => $date, 'revenue' => $revenueByDay[$date] ?? 0];
        }

        return response()->json(['success' => true, 'data' => $series]);
    }
}
