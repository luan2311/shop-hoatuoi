<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\Post;
use App\Models\Product;
use App\Models\User;
use Symfony\Component\Process\Process;
use Tests\Concerns\SalesFixtures;
use Tests\Concerns\UsesMongoDatabase;
use Tests\TestCase;

class AcceptanceBoundaryTest extends TestCase
{
    use SalesFixtures, UsesMongoDatabase;

    public function test_last_admin_cannot_lock_demote_or_delete_self(): void
    {
        $admin = $this->customer('Admin');
        $this->actingAs($admin)->post("/admin/users/{$admin->id}/toggle-active")->assertSessionHas('error');
        $this->patchJson("/admin/users/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'roles' => ['User'],
        ])->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->delete('/profile', ['password' => 'password'])->assertForbidden();
        $this->assertTrue(User::sole()->isActive());
        $this->assertTrue(User::sole()->isAdmin());
    }

    public function test_two_admins_cannot_concurrently_disable_each_other(): void
    {
        $first = $this->customer('Admin');
        $second = $this->customer('Admin');
        $start = microtime(true) + 2;
        $workers = [];
        foreach ([[$first, $second], [$second, $first]] as [$actor, $target]) {
            $worker = new Process([
                PHP_BINARY, base_path('tests/Fixtures/admin-roster-worker.php'), $actor->id, $target->id, (string) $start,
            ], base_path(), ['MONGODB_DATABASE' => config('database.connections.mongodb.database'),
                'MONGODB_URI' => config('database.connections.mongodb.dsn'), 'APP_ENV' => 'testing']);
            $worker->start();
            $workers[] = $worker;
        }
        foreach ($workers as $worker) {
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $results[] = trim($worker->getOutput());
        }
        $this->assertEqualsCanonicalizing(['302', '403'], $results);
        $this->assertSame(1, User::where('roles', 'Admin')->where('is_active', true)->count());
    }

    public function test_structured_inputs_and_unlisted_filters_are_rejected_before_queries(): void
    {
        $operator = ['$eq' => 'fixture'];
        $this->postJson('/login', ['email' => $operator, 'password' => ['wrong']])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'password']);
        foreach (['q' => $operator, 'category_id' => 'bad-id', 'sort' => 'unlisted',
            'category_slug' => ['flowers'], 'min_price' => -1, 'max_price' => 1000000001] as $field => $value) {
            $this->getJson('/products?'.http_build_query([$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->getJson('/api/products/search?'.http_build_query(['q' => str_repeat('a', 101)]))->assertUnprocessable();
        $this->actingAs($this->customer('Admin'));
        foreach (['users', 'orders', 'contacts', 'posts'] as $resource) {
            $this->getJson("/admin/$resource?".http_build_query(['q' => $operator, 'searchString' => ['flower']]))
                ->assertUnprocessable()->assertJsonValidationErrors(['q', 'searchString']);
        }
        $this->getJson('/admin/users?role=unlisted')->assertUnprocessable();
        $this->getJson('/admin/orders?status=unknown')->assertUnprocessable();
        $this->getJson('/admin/nosql?user=bad-id')->assertUnprocessable();
    }

    public function test_catalog_and_cart_enforce_numeric_and_identifier_boundaries(): void
    {
        $this->actingAs($this->customer('Admin'));
        config(['nosql.strict_srs' => true]);
        $this->withSession(['auth_revision' => '']);
        foreach ([-1, 1.25, 1000000001, ['bad']] as $amount) {
            $this->postJson('/admin/products', ['price' => $amount, 'stock' => $amount === 1000000001 ? 2147483648 : $amount])
                ->assertUnprocessable()->assertJsonValidationErrors(['price', 'stock']);
        }
        $this->assertSame(0, Product::count());
        config(['nosql.strict_srs' => false]);
        $user = $this->customer();
        $product = $this->product();
        $this->actingAs($user);
        foreach ([0, -1, 1.5, 1000, ['bad']] as $quantity) {
            $this->postJson('/cart/add', ['product_id' => $product->id, 'quantity' => $quantity])
                ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        }
        $this->postJson('/cart/add', ['product_id' => ['$eq' => $product->id], 'quantity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->assertSame(0, Cart::count());
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_academic_contact_requires_ten_to_two_thousand_characters(): void
    {
        config(['nosql.strict_srs' => true]);
        foreach ([9, 2001] as $length) {
            $this->postJson('/contact', [
                'email' => 'contact@example.test', 'phone' => '0900000000',
                'name' => 'QA', 'message' => str_repeat('a', $length),
            ])->assertUnprocessable()->assertJsonValidationErrors('message');
        }
        $this->assertDatabaseCount('contacts', 0, 'mongodb');
    }

    public function test_public_post_preserves_safe_formatting_without_raw_markup_or_attributes(): void
    {
        $post = Post::create(['title' => 'Hoa tháng tư', 'content' => '<p data-qa="discard"><strong>Hoa hồng</strong></p><script>discardText</script><iframe></iframe>']);
        $this->get('/posts/'.$post->slug)->assertOk()->assertSee('<strong>Hoa hồng</strong>', false)
            ->assertDontSee('data-qa="discard"', false)->assertDontSee('discardText')->assertDontSee('<iframe></iframe>', false);
    }
}
