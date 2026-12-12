<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use Illuminate\Http\Client\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MongoDB\BSON\UTCDateTime;
use RuntimeException;
use Tests\Concerns\SalesFixtures;
use Tests\Concerns\UsesMongoDatabase;
use Tests\TestCase;

class NoSqlSrsTest extends TestCase
{
    use SalesFixtures, UsesMongoDatabase;

    public function test_order_and_stream_denials_record_route_without_exposing_order_identity(): void
    {
        $order = $this->placedOrder($this->customer());
        $viewer = $this->customer();
        config(['nosql.enabled' => true, 'nosql.strict_srs' => true]);

        $this->actingAs($viewer)->withSession(['auth_revision' => '']);
        $this->get(route('orders.show', $order))->assertNotFound();
        $this->get(route('orders.events', $order))->assertNotFound();

        $entries = app(Outbox::class)->collection()->find([
            'kind' => 'audit.recorded', 'data.action' => 'ACCESS_DENIED',
            'data.user' => (string) $viewer->getKey(), 'data.outcome' => 'FAILED',
        ])->toArray();
        $this->assertEqualsCanonicalizing(['orders.show', 'orders.events'], array_map(
            fn ($event): string => $event['data']['subject'], $entries,
        ));
    }

    public function test_selling_projection_invalidates_recommendations_after_the_graph_write(): void
    {
        config(['nosql.strict_srs' => true]);
        Http::fake(fn () => Http::response(['data' => []]));
        $cache = $this->mock(ReadCache::class);
        $redis = $this->mock(Connection::class);
        $cache->shouldReceive('soft')->once()->andReturnUsing(function (callable $operation) {
            Http::assertSent(fn (Request $request): bool => $request['action'] === 'neo4j.write');

            return $operation();
        });
        $cache->shouldReceive('redis')->once()->andReturn($redis);
        $redis->shouldReceive('set')->once()->with('revision:recommend', \Mockery::type('string'));

        app(Projections::class)->apply('neo4j', ['kind' => 'admin.product.resumed', 'data' => ['product' => 'FIXTURE']]);
    }

    public function test_analytics_ranks_seven_utc_days_of_views_when_cassandra_is_unavailable(): void
    {
        config(['nosql.strict_srs' => true]);
        $admin = User::factory()->create(['roles' => ['Admin']]);
        Http::fake(fn () => Http::response([], 503));
        $views = app(Outbox::class)->collection();
        foreach ([
            ['A', '2026-12-05T00:00:00Z'], ['A', '2026-12-11T23:59:59Z'],
            ['B', '2026-12-11T12:00:00Z'], ['OUT', '2026-12-04T23:59:59Z'],
            ['OUT', '2026-12-12T00:00:00Z'],
        ] as $id => [$product, $at]) {
            $views->insertOne([
                '_id' => 'view-'.$id, 'kind' => 'product.viewed',
                'data' => ['product' => $product], 'at' => strtotime($at) * 1000,
            ]);
        }

        $this->actingAs($admin)->withSession(['auth_revision' => ''])
            ->get(route('admin.nosql', ['day' => '2026-12-11']))
            ->assertOk()
            ->assertSee('Chưa tải được thống kê Cassandra.')
            ->assertSeeInOrder(['A · 2 lượt xem', 'B · 1 lượt xem'])
            ->assertDontSee('OUT ·');
    }

    public function test_order_graph_combines_quantities_for_repeated_product_codes(): void
    {
        Http::fake(fn () => Http::response(['data' => []]));
        $items = [['code' => 'SKU1', 'quantity' => 2], ['code' => 'SKU1', 'quantity' => 3]];
        $projections = app(Projections::class);

        $projections->orderGraph('ORDER', 'fixture-user', 'Completed', $items);
        $projections->orderGraph('ORDER', 'fixture-user', 'Cancelled', $items);

        Http::assertSentCount(2);
        $payloads = Http::recorded()->map(fn (array $entry): array => $entry[0]['data']);
        $this->assertSame([['code' => 'SKU1', 'quantity' => 5]], $payloads[0]['items']);
        $this->assertSame([], $payloads[1]['items']);
    }

    public function test_graph_rebuild_keeps_wishlist_revisions_and_inactive_snapshots(): void
    {
        $db = DB::connection('mongodb')->getDatabase();
        $key = fn (string $code): string => hash('sha256', "fixture-user\0".$code);
        foreach (['CURRENT', 'LEGACY'] as $code) {
            $db->wishlists->insertOne(['user_id' => 'fixture-user', 'product_code' => $code]);
        }
        $db->wishlist_projections->insertMany([
            ['_id' => $key('CURRENT'), 'user' => 'fixture-user', 'product' => 'CURRENT', 'revision' => 7, 'active' => true],
            ['_id' => $key('REMOVED'), 'user' => 'fixture-user', 'product' => 'REMOVED', 'revision' => 9, 'active' => false],
        ]);
        Http::fake(fn () => Http::response(['data' => []]));

        $this->artisan('graph:rebuild')->assertExitCode(0);

        $writes = Http::recorded(fn (Request $request): bool => $request['action'] === 'neo4j.wishlist')
            ->mapWithKeys(fn (array $entry): array => [$entry[0]['data']['product'] => $entry[0]['data']]);
        Http::assertSentCount(4);
        $this->assertEquals([
            'CURRENT' => ['key' => $key('CURRENT'), 'user' => 'fixture-user', 'product' => 'CURRENT', 'revision' => 7, 'active' => true],
            'REMOVED' => ['key' => $key('REMOVED'), 'user' => 'fixture-user', 'product' => 'REMOVED', 'revision' => 9, 'active' => false],
            'LEGACY' => ['key' => $key('LEGACY'), 'user' => 'fixture-user', 'product' => 'LEGACY', 'revision' => 0, 'active' => true],
        ], $writes->all());
    }

    public function test_outbox_retains_delivered_targets_when_an_event_exhausts_its_retries(): void
    {
        config(['nosql.enabled' => true]);
        $outbox = app(Outbox::class);
        $outbox->record('srs-fixture', 'fixture', []);
        $projection = $this->mock(Projections::class);
        $projection->shouldReceive('targets')->with('fixture')->times(10)->andReturn(['redis', 'cassandra']);
        $projection->shouldReceive('apply')->with('redis', \Mockery::type('array'))->once();
        $projection->shouldReceive('apply')->with('cassandra', \Mockery::type('array'))->times(10)->andThrow(new RuntimeException('Unavailable'));

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $outbox->collection()->updateOne(['_id' => 'srs-fixture'], ['$set' => ['due' => new UTCDateTime]]);
            $outbox->process(1, $projection);
        }

        $event = $outbox->collection()->findOne(['_id' => 'srs-fixture']);
        $this->assertSame('failed', $event['state']);
        $this->assertFalse($event['pending']);
        $this->assertSame(10, $event['attempts']);
        $this->assertSame(['redis'], $event['done']->getArrayCopy());
        $this->assertSame(['cassandra'], $event['errors']->getArrayCopy());
        $this->assertTrue($outbox->retry('srs-fixture'));
        $this->assertFalse($outbox->retry('srs-fixture'));

        $recovered = new class extends Projections
        {
            public array $delivered = [];

            public function __construct() {}

            public function targets(string $kind): array
            {
                return ['redis', 'cassandra'];
            }

            public function apply(string $target, array $event): void
            {
                $this->delivered[] = $target;
            }
        };
        $this->assertSame(1, $outbox->process(1, $recovered)['processed']);
        $this->assertSame(['cassandra'], $recovered->delivered);
        $this->assertSame('completed', $outbox->collection()->findOne(['_id' => 'srs-fixture'])['state']);
    }
}
