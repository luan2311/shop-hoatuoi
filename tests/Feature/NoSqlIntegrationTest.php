<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Models\Cart;
use App\Models\Order;
use App\Services\NoSql\Bridge;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use App\Services\SalesService;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\Process\Process;
use Tests\Concerns\SalesFixtures;
use Tests\Concerns\UsesMongoDatabase;
use Tests\TestCase;

class NoSqlIntegrationTest extends TestCase
{
    use SalesFixtures, UsesMongoDatabase;

    public function test_real_checkout_and_projection_replay(): void
    {
        if (! env('NOSQL_INTEGRATION_TEST')) {
            $this->markTestSkipped('Set NOSQL_INTEGRATION_TEST=1 with the isolated Compose services running.');
        }

        config(['nosql.enabled' => true]);
        $bridge = app(Bridge::class);
        $bridge->call('neo4j.init');
        $health = app(Projections::class)->health();
        $this->assertNotContains('Unavailable', $health);

        $first = $this->product();
        $other = $this->product(['category' => ['code' => 'LH002', 'name' => 'Hoa cưới', 'slug' => 'hoa-cuoi']]);
        $user = $this->customer();
        $redis = app(ReadCache::class)->redis();
        $route = route('products.show', $first->slug);
        $this->get('/admin/nosql')->assertRedirect('/login');
        $this->get('/admin/nosql/export')->assertRedirect('/login');
        $this->post('/admin/nosql/backup')->assertRedirect('/login');
        $this->actingAs($user)->get('/admin/nosql')->assertForbidden();
        $this->get('/admin/nosql/export')->assertForbidden();
        $this->post('/admin/nosql/retry')->assertForbidden();
        $this->get($route)->assertOk();
        $this->get($route)->assertOk();
        $this->assertSame(1, app(Outbox::class)->collection()->countDocuments(['kind' => 'product.viewed']));

        $url = action([ProductController::class, 'getProductInfo'], ['id' => $first->code]);
        $this->getJson($url)->assertOk()->assertJsonPath('product.id', $first->id);
        $this->getJson($url)->assertOk()->assertJsonPath('product.id', $first->id);
        $this->assertNotNull($redis->get('cache:product:'.$first->code));
        $this->assertGreaterThan(0, (int) $redis->hget('metrics:cache', 'product_hit'));

        $this->get('/cart')->assertOk();
        $this->assertNotNull($redis->get('cart:'.$user->id));
        foreach ([$first, $other] as $product) {
            $this->post('/cart/add', ['product_id' => $product->id, 'quantity' => 2])->assertRedirect();
        }
        $this->assertNull($redis->get('cart:'.$user->id));
        $this->get('/cart')->assertOk()->assertSee('1.400.000');

        $payload = $this->delivery(['total_amount' => 1]);
        $this->post('/checkout', $payload)->assertRedirect('/orders/success');
        $this->post('/checkout', $payload)->assertRedirect('/orders/success');
        $this->assertSame(1, Order::count());
        $order = Order::first();
        $this->assertSame(1400000, $order->total_amount);
        $this->assertSame(8, $first->fresh()->stock);
        $this->assertSame([], Cart::first()->items);
        $this->assertNull($redis->get('cache:product:'.$first->code));

        $sales = app(SalesService::class);
        foreach (['Processing', 'Shipped'] as $status) {
            $sales->transition($order->id, $status);
        }
        $admin = $this->customer('Admin');
        $this->actingAs($admin)->post(route('admin.orders.complete', $order->id))->assertRedirect();
        $this->post(route('admin.orders.complete', $order->id))->assertRedirect();
        $this->artisan('nosql:reconcile')->assertExitCode(0);
        $this->artisan('nosql:reconcile', ['--replay' => true, '--backfill' => true])->assertExitCode(0);

        $this->assertSame(1, (int) $redis->get('views:product:'.$first->code));
        $day = now('UTC')->format('Ymd');
        $this->assertSame(2.0, (float) $redis->zscore('bestseller:'.$day, $first->code));
        $events = $bridge->call('cassandra.order', ['order' => $order->order_code]);
        $this->assertCount(4, $events);
        $this->assertEqualsCanonicalizing(['Pending', 'Processing', 'Shipped', 'Completed'], array_column($events, 'status'));
        $activity = $bridge->call('cassandra.activity', ['user' => $user->id, 'bucket' => now('UTC')->format('Y-m')]);
        $this->assertCount(5, $activity);
        $productViews = $bridge->call('cassandra.product-views', ['product' => $first->code, 'bucket' => now('UTC')->toDateString()]);
        $this->assertSame([$user->id], array_column($productViews, 'user_id'));
        $graph = $bridge->call('neo4j.recommend', ['code' => $first->code, 'user' => null]);
        $this->assertContains($other->code, array_column($graph, 'code'));

        $this->get(route('admin.nosql', [
            'product' => $first->code, 'user' => $user->id, 'order' => $order->order_code,
        ]))->assertOk()->assertSee('NoSQL Analytics')->assertSee('Completed')->assertSee($other->code)
            ->assertViewHas('completed', fn ($count) => $count > 0)
            ->assertViewHas('productViews', $productViews);

        $this->actingAs($user)->post('/cart/add', ['product_id' => $first->id, 'quantity' => 1]);
        DB::connection('mongodb')->getDatabase()->modifyCollection('orders', [
            'validator' => ['$jsonSchema' => ['required' => ['never_present']]],
        ]);
        $this->postJson('/checkout', $this->delivery())->assertStatus(503);
        $this->assertSame(8, $first->fresh()->stock);
        $this->assertSame(1, Cart::first()->items[0]['quantity']);
        $this->assertSame(1, app(Outbox::class)->collection()->countDocuments(['kind' => 'order.created']));

        $this->getJson($url)->assertOk();
        $this->assertNotNull($redis->get('cache:product:'.$first->code));
        $this->actingAs($admin)->post(route('admin.products.stop-selling', $first->id))->assertRedirect();
        $this->assertNull($redis->get('cache:product:'.$first->code));

        $this->post(route('admin.categories.store'), ['name' => 'Sync category fixture'])->assertRedirect();
        $this->assertSame(1, app(Outbox::class)->collection()->countDocuments(['kind' => 'category.changed', 'pending' => true]));
        $this->artisan('nosql:sync')->assertExitCode(0);
        $this->assertSame(1, app(Outbox::class)->collection()->countDocuments(['kind' => 'category.changed', 'done' => 'neo4j']));
    }

    public function test_live_secondary_outages_fall_back_and_retry_committed_events(): void
    {
        if (! env('NOSQL_OUTAGE_TEST')) {
            $this->markTestSkipped('Set NOSQL_OUTAGE_TEST=1 to stop and restore the three isolated Compose services.');
        }

        config(['nosql.enabled' => true]);
        $product = $this->product();
        $related = $this->product();
        $user = $this->customer();
        $outbox = app(Outbox::class);
        $projections = app(Projections::class);
        $this->assertNotContains('Unavailable', $projections->health());
        $this->actingAs($user);
        try {
            $this->compose(['stop', 'redis', 'cassandra', 'neo4j']);
            $this->assertSame('Unavailable', $projections->health()['Cassandra']);
            $this->get(route('products.show', $product->slug))->assertOk()
                ->assertViewHas('relatedProducts', fn ($products) => $products->contains('code', $related->code));
            $this->getJson(action([ProductController::class, 'getProductInfo'], ['id' => $product->code]))
                ->assertOk()->assertJsonPath('product.id', $product->id);
            $this->post('/cart/add', ['product_id' => $product->id, 'quantity' => 2])->assertRedirect();
            $this->get('/cart')->assertOk()->assertSee('700.000');
            $delivery = $this->delivery();
            $this->post('/checkout', $delivery)->assertRedirect('/orders/success');
            $this->post('/checkout', $delivery)->assertRedirect('/orders/success');
            $order = Order::first();
            $this->assertSame(1, Order::count());
            $this->assertSame(8, $product->fresh()->stock);
            $this->artisan('nosql:sync')->assertExitCode(1);
            $this->assertSame(1, $outbox->collection()->countDocuments(['kind' => 'order.created', 'pending' => true, 'errors' => 'cassandra']));
        } finally {
            $this->compose(['start', '--wait', 'redis', 'cassandra', 'neo4j']);
            app('redis')->purge('flower');
        }

        app(SalesService::class)->transition($order->id, 'Cancelled');
        $this->assertSame(10, $product->fresh()->stock);
        $outbox->collection()->updateMany(['pending' => true], ['$set' => ['due' => new UTCDateTime]]);
        $this->artisan('nosql:sync')->assertExitCode(0);
        $this->assertSame(0, $outbox->collection()->countDocuments(['pending' => true]));
        $history = app(Bridge::class)->call('cassandra.order', ['order' => $order->order_code]);
        $this->assertEqualsCanonicalizing(['Pending', 'Cancelled'], array_column($history, 'status'));
        $this->assertNull(app(ReadCache::class)->redis()->zscore('bestseller:'.now('UTC')->format('Ymd'), $product->code));
    }

    private function compose(array $arguments): void
    {
        $project = (string) config('nosql.compose_project');
        $this->assertMatchesRegularExpression('/^(?:flower-nosql[a-z0-9-]*-lab|flower-handoff-[a-z0-9-]+qa[0-9]*)$/D', $project);
        $envFile = env('NOSQL_TEST_COMPOSE_ENV_FILE', '.env.nosql.local');
        $command = ['docker', 'compose', '-p', $project, '--env-file', $envFile, '-f', 'compose.nosql.yml'];
        if (str_starts_with($project, 'flower-handoff-')) {
            $command = array_merge($command, ['-f', 'compose.nosql.academic.yml', '--profile', 'academic']);
        }
        if ($override = env('NOSQL_TEST_COMPOSE_OVERRIDE')) {
            $command = array_merge($command, ['-f', $override]);
        }
        (new Process(array_merge($command, $arguments), base_path()))
            ->setTimeout(150)->mustRun();
    }
}
