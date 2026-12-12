<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Contact;
use App\Models\Order;
use App\Models\Post;
use App\Models\Product;
use App\Models\User;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\Bridge;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use App\Services\SalesService;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\Process\Process;
use Tests\Concerns\SalesFixtures;
use Tests\Concerns\UsesMongoDatabase;
use Tests\TestCase;

class NoSqlClosureTest extends TestCase
{
    use SalesFixtures, UsesMongoDatabase;

    private function requireQa(): string
    {
        if (! env('NOSQL_CLOSURE_TEST')) {
            $this->markTestSkipped('Requires a separate handoff QA project with strict SRS enabled.');
        }
        app('hash')->driver('bcrypt')->setRounds(12);
        $project = config('nosql.compose_project');
        $this->assertMatchesRegularExpression('/^flower-handoff-[a-z0-9-]*qa[0-9]*$/D', $project);
        $this->assertTrue(config('nosql.strict_srs') && config('nosql.enabled'));
        $this->assertStringStartsWith('closure:', env('NOSQL_REDIS_PREFIX'));
        $this->assertNotContains('Unavailable', app(Projections::class)->health());

        return $project;
    }

    private function admin(): User
    {
        $admin = $this->customer('Admin');
        $this->actingAs($admin)->withSession(['auth_revision' => (string) $admin->auth_revision]);

        return $admin;
    }

    private function drain(): void
    {
        $box = app(Outbox::class);
        $result = $box->process(300, app(Projections::class));
        $this->assertSame(0, $result['failed']);
        $this->assertSame(0, $box->collection()->countDocuments(['pending' => true]));
        $this->assertSame(0, $box->collection()->countDocuments(['state' => 'failed']));
    }

    private function audit(array $filters): array
    {
        $page = $this->get(route('admin.nosql.audit', $filters))->assertOk();
        $this->assertIsArray($page->viewData('rows'));

        return $page->viewData('rows');
    }

    public function test_registration_login_rotation_password_otp_and_private_audit(): void
    {
        $project = $this->requireQa();
        config(['hashing.bcrypt.rounds' => 12, 'mail.default' => 'smtp']);
        $email = Str::lower(Str::random(14)).'@example.test';
        $password = Str::random(24);
        $changed = Str::random(24);
        $new = Str::random(24);
        $this->post('/register', ['name' => 'QA', 'email' => $email, 'password' => $password,
            'password_confirmation' => $password])->assertRedirect('/');
        $user = User::sole();
        $this->assertTrue(password_verify($password, $user->password));
        $this->assertSame('2y', password_get_info($user->password)['algo']);
        $this->assertSame(12, password_get_info($user->password)['options']['cost']);
        $this->post('/logout')->assertRedirect();
        $unknown = 'unknown-'.$email;
        $this->postJson('/login', ['email' => $unknown, 'password' => $new])->assertUnprocessable();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/login', ['email' => $email, 'password' => $new])->assertUnprocessable();
        }
        $before = session()->getId();
        $this->post('/login', compact('email', 'password'))->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $session = session()->getId();
        $token = session()->token();
        $this->assertTrue($session !== $before && strlen($token) >= 32);
        $this->get('/admin/users')->assertForbidden();
        $this->put('/password', ['current_password' => $password, 'password' => $changed,
            'password_confirmation' => $changed])->assertSessionHas('status', 'password-updated');
        $this->assertTrue(password_verify($changed, $user->fresh()->password));
        $this->post('/logout')->assertRedirect();
        $otp = null;
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$otp) {
            preg_match('/\b\d{6}\b/', $event->message->getTextBody(), $matches);
            $otp = $matches[0] ?? null;
        });
        $this->post('/forgot-password', compact('email'))->assertRedirect();
        $this->assertTrue(is_string($otp) && strlen($otp) === 6);
        $key = 'otp:reset:'.hash_hmac('sha256', $email, config('app.key'));
        $redis = app(ReadCache::class)->redis();
        $digest = hash_hmac('sha256', "password-reset\0{$email}\0{$otp}", config('app.key'));
        $this->assertTrue(hash_equals($digest, (string) $redis->hget($key, 'digest')));
        $this->assertFalse(in_array($otp, $redis->hgetall($key), true));
        $this->assertGreaterThan(270, $redis->ttl($key));
        $reset = compact('email', 'otp') + ['password' => $new, 'password_confirmation' => $new];
        $this->post('/reset-password-otp', $reset)->assertRedirect('/login');
        $this->assertTrue(password_verify($new, $user->fresh()->password));
        $this->assertSame(-2, $redis->ttl($key));
        $this->postJson('/reset-password-otp', $reset)->assertUnprocessable();
        $this->post('/login', ['email' => $email, 'password' => $new])->assertRedirect();
        $this->delete('/profile', ['password' => $new])->assertRedirect('/');
        $this->assertSame(0, User::count());
        $this->drain();
        $this->admin();
        $rows = $this->audit(['user' => $user->id, 'month' => now('UTC')->format('Y-m')]);
        $this->assertSame(['USER_DELETED', 'LOGIN', 'PASSWORD_RESET', 'PASSWORD_OTP_SENT', 'LOGOUT',
            'PASSWORD_CHANGED', 'ACCESS_DENIED', 'LOGIN', 'LOGIN_FAILED', 'LOGIN_FAILED', 'LOGOUT',
            'USER_REGISTERED'], array_column($rows, 'action'));
        $this->assertSame(['SUCCESS', 'FAILED', 'FAILED'], array_column(array_slice($rows, 7, 3), 'outcome'));
        $this->assertSame([$user->id], array_values(array_unique(array_column($rows, 'user_id'))));
        $anonymous = app(Bridge::class)->call('cassandra.audit', [
            'bucket' => now('UTC')->format('Y-m'), 'user' => 'anonymous:'.hash('sha256', $unknown),
        ]);
        $this->assertSame(['LOGIN_FAILED'], array_column($anonymous['rows'], 'action'));
        $this->checkCanaries($project, [$password, $new, $changed, $otp, $before, $session, $token, $digest, $email]);
    }

    private function checkCanaries(string $project, array $needles): void
    {
        $this->assertNotEmpty(glob(storage_path('logs/*.log')));
        $scan = new Process(['docker', 'exec', '-i', "$project-bridge-1", 'python', '-']);
        $scan->setInput(<<<'PY'
import json,server
session=server.cassandra()
for table in ('audit_by_user_month','audit_by_day','audit_action_by_user_month','audit_action_by_day',
              'activity_by_user_month','views_by_user_month','views_by_product_day','order_events_by_order',
              'search_log_by_day','sales_events_by_day'):
    print(json.dumps([r._asdict() for r in session.execute("SELECT * FROM "+table)],default=str))
print(json.dumps(server.graph("MATCH (n) RETURN properties(n) AS properties"),default=str))
print(json.dumps(server.graph("MATCH ()-[r]->() RETURN properties(r) AS properties"),default=str))
PY);
        $this->assertSame(0, $scan->run(), 'Read-only QA scan failed');
        $sources = [
            'Cassandra and graph' => $scan->getOutput(),
            'outbox' => json_encode(app(Outbox::class)->collection()->find()->toArray(), JSON_THROW_ON_ERROR),
        ];
        foreach (glob(storage_path('logs/*.log')) as $path) {
            $sources[basename($path)] = file_get_contents($path);
        }
        foreach (['bridge', 'cassandra', 'neo4j', 'redis', 'mongo'] as $service) {
            $logs = (new Process(['docker', 'logs', '--since', '5m', "$project-$service-1"]))->mustRun();
            $sources[$service] = $logs->getOutput().$logs->getErrorOutput();
        }
        foreach ($sources as $label => $source) {
            foreach ($needles as $index => $needle) {
                $found = strlen($needle) === 6 ? preg_match('/(?<![a-z0-9])'.$needle.'(?![a-z0-9])/i', $source) : str_contains($source, $needle);
                $this->assertFalse((bool) $found, "Unexpected canary $index in $label");
            }
        }
    }

    public function test_admin_actions_day_month_paging_and_expiry(): void
    {
        $project = $this->requireQa();
        Storage::fake('public');
        $admin = $this->admin();
        $email = Str::lower(Str::random(12)).'@example.test';
        $password = Str::random(24);
        $data = ['name' => 'QA', 'username' => 'qaaccount', 'email' => $email, 'password' => $password, 'roles' => ['User']];
        $this->post('/admin/users', $data)->assertRedirect('/admin/users');
        $user = User::where('email', $email)->firstOrFail();
        $this->patch("/admin/users/$user->id", ['name' => 'New QA', 'email' => $email, 'roles' => ['User']])->assertRedirect('/admin/users');
        foreach ([false, true] as $active) {
            $this->post("/admin/users/$user->id/toggle-active")->assertRedirect('/admin/users');
            $this->assertSame($active, $user->fresh()->isActive());
        }
        $this->post('/admin/categories', ['name' => 'QA Category'])->assertRedirect('/admin/categories');
        $category = Category::sole();
        $this->put("/admin/categories/$category->id", ['name' => 'QA Revised'])->assertRedirect('/admin/categories');
        $product = ['name' => 'QA Flowers', 'code' => 'QA'.Str::random(10), 'price' => 100000,
            'category_id' => $category->id, 'stock' => 10, 'status' => 'Còn hàng'];
        $this->post('/admin/products', $product + ['image' => UploadedFile::fake()->image('qa.jpg')])->assertRedirect('/admin/products');
        $id = Product::sole()->id;
        $this->put("/admin/products/$id", ['price' => 120000] + $product)->assertRedirect('/admin/products');
        foreach (['stop', 'resume'] as $action) {
            $this->post("/admin/products/$id/$action-selling")->assertRedirect('/admin/products');
        }
        $this->delete("/admin/products/$id")->assertRedirect('/admin/products');
        $this->delete("/admin/categories/$category->id")->assertRedirect('/admin/categories');
        $voucher = ['code' => 'FLOWERS', 'kind' => 'FIXED', 'value' => 1000, 'active' => true];
        $this->post('/admin/vouchers', $voucher)->assertRedirect('/admin/vouchers');
        $this->put('/admin/vouchers/FLOWERS', ['active' => false] + $voucher)->assertRedirect('/admin/vouchers');
        $order = $this->placedOrder($user->fresh());
        $this->patch("/admin/orders/$order->id/status", ['status' => 'Processing'])->assertRedirect("/admin/orders/$order->id");
        $post = ['title' => 'QA', 'content' => 'Flower'];
        $this->post('/admin/posts', $post)->assertRedirect('/admin/posts');
        $id = Post::sole()->id;
        $this->put("/admin/posts/$id", ['title' => 'Updated'] + $post)->assertRedirect('/admin/posts');
        $this->delete("/admin/posts/$id")->assertRedirect('/admin/posts');
        $message = Str::random(36);
        $this->post('/contact', compact('email', 'message') + ['name' => 'QA', 'phone' => '0900000000'])->assertRedirect('/contact');
        $id = Contact::sole()->id;
        $this->patch("/admin/contacts/$id/resolve")->assertRedirect("/admin/contacts/$id");
        $this->delete("/admin/contacts/$id")->assertRedirect('/admin/contacts');
        $this->drain();
        $filters = ['user' => $admin->id, 'month' => now('UTC')->format('Y-m')];
        $rows = $this->audit($filters);
        $expected = ['USER_CREATED', 'USER_UPDATED', 'USER_LOCKED', 'USER_UNLOCKED',
            'CATEGORY_CREATED', 'CATEGORY_UPDATED', 'PRODUCT_CREATED', 'PRODUCT_UPDATED', 'PRODUCT_STOPPED',
            'PRODUCT_RESUMED', 'PRODUCT_DELETED', 'CATEGORY_DELETED', 'VOUCHER_CREATED', 'VOUCHER_UPDATED',
            'ORDER_STATUS_CHANGED', 'POST_CREATED', 'POST_UPDATED', 'POST_DELETED', 'CONTACT_CREATED',
            'CONTACT_RESOLVED', 'CONTACT_DELETED'];
        $this->assertEqualsCanonicalizing($expected, array_column($rows, 'action'));
        $this->assertSame(['SUCCESS'], array_values(array_unique(array_column($rows, 'outcome'))));
        $this->assertSame([$admin->id], array_values(array_unique(array_column($rows, 'user_id'))));
        $this->assertSame([], $this->audit(['month' => now('UTC')->subMonthNoOverflow()->format('Y-m')] + $filters));
        $day = ['day' => now('UTC')->toDateString(), 'action' => 'USER_LOCKED'];
        $this->assertContains($user->id, array_column($this->audit($day), 'subject'));
        $this->assertSame([$user->id], array_column($this->audit($filters + $day), 'subject'));
        $this->checkCanaries($project, [$password, $email, $message]);

        $trail = app(AuditTrail::class);
        for ($i = 0; $i < 55; $i++) {
            $trail->record('USER_UPDATED', $admin, 'row-'.$i);
        }
        $this->drain();
        $filters['action'] = 'USER_UPDATED';
        $first = $this->get(route('admin.nosql.audit', $filters))->assertOk();
        $this->assertCount(50, $first->viewData('rows'));
        $filters['page_token'] = $first->viewData('next');
        $second = $this->audit($filters);
        $this->assertCount(6, $second);
        $this->assertCount(56, array_unique(array_column(array_merge($first->viewData('rows'), $second), 'subject')));
        $this->get(route('admin.nosql.audit', ['action' => 'LOGIN'] + $filters))->assertBadRequest();

        $this->assertSame(180 * 86400, config('nosql.audit_retention'));
        $probe = new Process(['docker', 'exec', '-i', "$project-bridge-1", 'python', '-', $admin->id, $filters['month']]);
        $probe->setInput(<<<'PY'
import sys,server
db=server.cassandra()
statement=db.prepare('SELECT TTL(action) FROM audit_by_user_month WHERE user_id=? AND bucket=? LIMIT 1')
print(db.execute(statement,tuple(sys.argv[1:])).one()[0])
PY);
        $remaining = (int) trim($probe->mustRun()->getOutput());
        $this->assertGreaterThan(180 * 86400 - 120, $remaining);
        $this->assertLessThanOrEqual(180 * 86400, $remaining);
        config(['nosql.audit_retention' => 4]);
        $trail->record('LOGOUT', $admin);
        $this->drain();
        $expiry = ['user' => $admin->id, 'action' => 'LOGOUT'];
        $this->assertCount(1, $this->audit($expiry));
        sleep(5);
        $this->assertSame([], $this->audit($expiry));
        $box = app(Outbox::class)->collection();
        $box->updateMany(['data.action' => 'LOGOUT'], ['$set' => ['pending' => true, 'done' => [], 'due' => new UTCDateTime]]);
        $this->drain();
        $this->assertSame([], $this->audit($expiry));
    }

    public function test_bound_cql_and_cypher_treat_punctuation_as_literal_data(): void
    {
        $this->requireQa();
        $bridge = app(Bridge::class);
        $value = "D'Artagnan (hoa) ".Str::random(10);
        $this->assertSame([], $bridge->call('cassandra.order', ['order' => $value]));
        $this->assertSame([], $bridge->call('neo4j.co-purchase', ['code' => $value]));
    }

    public function test_completed_revenue_rankings_and_audit_survive_sequential_outages_and_replay(): void
    {
        $project = $this->requireQa();
        $user = $this->customer();
        $product = $this->product();
        $admin = $this->admin();
        $box = app(Outbox::class);
        $events = $box->collection();
        $sales = app(SalesService::class);
        $day = now('UTC')->startOfMonth()->subDay();
        $tomorrow = $day->copy()->addDay();
        $term = 'hoa '.strtolower(Str::random(9));
        $delivery = $this->delivery();
        $sales->change($user, 'add', $product->id, 3);
        $order = $sales->checkout($user, $delivery);
        $order->created_at = $day->copy()->setTime(17, 0);
        $order->save();
        foreach (['Processing', 'Shipped', 'Completed'] as $status) {
            $this->patch("/admin/orders/$order->id/status", compact('status'))->assertRedirect("/admin/orders/$order->id");
        }
        $this->assertSame(1050000, (int) $order->fresh()->total_amount);
        $this->assertSame(1, $events->updateOne(['data.status' => 'Completed'], [
            '$set' => ['at' => $day->copy()->setTime(23, 59, 59)->getTimestampMs()],
        ])->getModifiedCount());
        $at = $day->copy()->setTime(23, 59)->getTimestampMs();
        for ($i = 0; $i < 3; $i++) {
            $box->record('search:'.Str::ulid(), 'search.recorded', ['term' => $term, 'matches' => 0], $at + $i);
            $box->record('view:'.Str::ulid(), 'product.viewed', ['product' => $product->code, 'user' => $user->id], $at + $i);
        }
        $this->drain();
        $query = ['day' => $day->toDateString(), 'month' => $day->format('Y-m'), 'product' => $product->code];
        $revenue = function () use ($day, $tomorrow) {
            $this->getJson(route('admin.dashboard.revenue', [
                'fromDate' => $tomorrow->toDateString(), 'toDate' => $day->toDateString(),
            ]))->assertOk()->assertJsonPath('data.0.revenue', 0)->assertJsonPath('data.1.revenue',
                (int) Order::where('status', 'Completed')->sum('total_amount'));
        };
        $verify = function () use ($query, $term, $product, $tomorrow, $revenue) {
            $revenue();
            $page = $this->get(route('admin.nosql', $query))->assertOk();
            $this->assertSame(3, (int) $page->viewData('bestsellers')[$product->code]);
            $this->assertSame(3, (int) $page->viewData('monthlyBestsellers')[$product->code]);
            $this->assertSame(3, $page->viewData('views'));
            $this->assertSame(3, $page->viewData('topViewed')[0]['views']);
            $this->assertSame($product->code, $page->viewData('topViewed')[0]['_id']);
            $stats = $page->viewData('statistics');
            $this->assertSame(3, $stats['terms'][$term]);
            $this->assertSame(3, $stats['sales'][$query['day']]['products'][$product->code]);
            $this->assertCount(7, $stats['sales']);
            $redis = app(ReadCache::class)->redis();
            $this->assertNull($redis->zscore('bestseller:'.$tomorrow->format('Ymd'), $product->code));
            $this->assertNull($redis->zscore('bestseller:month:'.$tomorrow->format('Ym'), $product->code));
        };
        $verify();
        $this->getJson('/admin/dashboard/revenue-data?fromDate=2025-01-01&toDate=2026-01-02')->assertUnprocessable();
        $this->getJson('/admin/dashboard/revenue-data?fromDate=2025-01-01&toDate=2026-01-01')->assertOk()->assertJsonCount(366, 'data');
        foreach (['redis', 'cassandra'] as $service) {
            $container = "$project-$service-1";
            $this->assertSame($project, trim((new Process(['docker', 'inspect', '--format',
                '{{index .Config.Labels "com.docker.compose.project"}}', $container]))->mustRun()->getOutput()));
            try {
                (new Process(['docker', 'stop', $container]))->mustRun();
                $health = app(Projections::class)->health();
                $this->assertSame('Unavailable', $health[ucfirst($service)]);
                $revenue();
                $events->updateMany(['data.status' => 'Completed'], ['$set' => [
                    'pending' => true, 'done' => [], 'due' => new UTCDateTime,
                ]]);
                if ($service === 'cassandra') {
                    $this->post('/admin/posts', ['title' => 'Offline', 'content' => 'QA'])->assertRedirect('/admin/posts');
                    $this->assertSame('Offline', Post::sole()->title);
                }
                $result = $box->process(10, app(Projections::class));
                $this->assertSame($service === 'redis' ? 1 : 2, $result['failed']);
                $this->assertSame($result['failed'], $events->countDocuments(['errors' => $service, 'state' => 'retry']));
                $page = $this->get(route('admin.nosql', $query))->assertOk();
                $this->assertSame($result['failed'], $page->viewData('retry'));
                $this->assertNull($page->viewData($service === 'redis' ? 'bestsellers' : 'statistics'));
                if ($service === 'cassandra') {
                    $event = $events->findOne(['data.action' => 'POST_CREATED']);
                    $this->assertTrue(str_contains(file_get_contents(storage_path('logs/laravel.log')), $event['_id']));
                    $this->get('/admin/nosql/audit')->assertOk()->assertViewHas('rows', fn ($rows) => $rows === null);
                }
            } finally {
                (new Process(['docker', 'start', $container]))->mustRun();
                for ($i = 0; $i < 60; $i++) {
                    app('redis')->purge('flower');
                    if (! in_array('Unavailable', app(Projections::class)->health(), true)) {
                        break;
                    }
                    sleep(2);
                }
            }
            $this->assertNotContains('Unavailable', app(Projections::class)->health());
            $this->post('/admin/nosql/retry')->assertRedirect();
            $this->drain();
            $verify();
        }
        $events->updateMany([], ['$set' => ['pending' => true, 'done' => [], 'due' => new UTCDateTime]]);
        $this->drain();
        $verify();
        $rows = $this->audit(['user' => $admin->id]);
        $this->assertEqualsCanonicalizing(['ORDER_STATUS_CHANGED', 'ORDER_STATUS_CHANGED', 'ORDER_STATUS_CHANGED', 'POST_CREATED'],
            array_column($rows, 'action'));
        $this->assertFalse(str_contains(json_encode($events->find()->toArray()), $delivery['checkout_token']));
    }
}
