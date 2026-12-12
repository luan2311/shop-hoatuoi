<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;
use Tests\Concerns\UsesMongoDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use UsesMongoDatabase;

    public function test_admin_can_view_dashboard(): void
    {
        $adminRole = Role::create(['name' => 'Admin', 'description' => 'Quản trị']);
        $admin = User::factory()->create();
        $admin->roles()->attach($adminRole->id);

        $category = Category::create(['code' => 'LH001', 'name' => 'Hoa Tươi', 'slug' => 'hoa-tuoi']);
        Product::create([
            'code' => 'SP001',
            'name' => 'Hoa Hồng',
            'price' => 100000,
            'stock' => 10,
            'category_id' => $category->id,
            'category' => ['code' => 'LH001', 'name' => 'Hoa Tươi', 'slug' => 'hoa-tuoi'],
        ]);

        $response = $this->actingAs($admin)->get('/admin/dashboard');
        $response->assertStatus(200);
        $response->assertSee('Tổng quan quản trị');
    }

    public function test_admin_dashboard_displays_statistic_counts(): void
    {
        $adminRole = Role::create(['name' => 'Admin', 'description' => 'Quản trị']);
        $admin = User::factory()->create();
        $admin->roles()->attach($adminRole->id);

        Category::create(['name' => 'Hoa Tươi', 'slug' => 'hoa-tuoi']);
        $this->recordOrder('A', 'Completed', '2026-12-08T17:00:00Z', 700000);
        $this->recordOrder('B', 'Cancelled', '2026-12-08T18:00:00Z', 100000);

        $response = $this->actingAs($admin)->get('/admin/dashboard');
        $response->assertStatus(200);
        $response->assertViewHas(['totalCategories', 'totalProducts', 'totalUsers']);
        $response->assertViewHas('totalOrders', 2)->assertViewHas('completedOrders', 1)->assertViewHas('totalRevenue', 700000.0);
    }

    public function test_admin_can_fetch_revenue_chart_data(): void
    {
        $adminRole = Role::create(['name' => 'Admin', 'description' => 'Quản trị']);
        $admin = User::factory()->create();
        $admin->roles()->attach($adminRole->id);

        $response = $this->actingAs($admin)->get('/admin/dashboard/revenue-data');
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data' => [
                '*' => ['date', 'revenue'],
            ],
        ]);
    }

    public function test_revenue_buckets_completed_orders_by_vietnam_day(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::create(['name' => 'Admin', 'description' => 'Quản trị'])->id);
        $this->recordOrder('A', 'Completed', '2026-12-08T16:59:59Z', 100000);
        $this->recordOrder('B', 'Completed', '2026-12-08T17:00:00Z', 700000);
        $this->recordOrder('C', 'Cancelled', '2026-12-08T17:00:00Z', 500000);

        $this->actingAs($admin)->getJson('/admin/dashboard/revenue-data?fromDate=2026-12-08&toDate=2026-12-10')
            ->assertOk()->assertExactJson(['success' => true, 'data' => [
                ['date' => '08/12/2026', 'revenue' => 100000],
                ['date' => '09/12/2026', 'revenue' => 700000],
                ['date' => '10/12/2026', 'revenue' => 0],
            ]]);
    }

    private function recordOrder(string $suffix, string $status, string $createdAt, int $amount): void
    {
        DB::connection('mongodb')->getDatabase()->orders->insertOne([
            'order_code' => 'HD-DASH-'.$suffix,
            'customer' => ['name' => 'Test Customer', 'phone' => '0901234567', 'address' => 'Test address'],
            'items' => [],
            'created_at' => new UTCDateTime(new \DateTimeImmutable($createdAt)),
            'total_amount' => $amount,
            'status' => $status,
        ]);
    }

    public function test_non_admin_cannot_fetch_revenue_chart_data(): void
    {
        $userRole = Role::create(['name' => 'User', 'description' => 'Khách hàng']);
        $user = User::factory()->create();
        $user->roles()->attach($userRole->id);

        $response = $this->actingAs($user)->get('/admin/dashboard/revenue-data');
        $response->assertStatus(403);
    }
}
