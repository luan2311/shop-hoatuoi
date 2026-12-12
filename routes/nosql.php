<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\NoSql\Bridge;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\Projections;
use App\Services\NoSql\ReadCache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use MongoDB\BSON\UTCDateTime;
use Predis\Client;
use Symfony\Component\Process\Process;

Artisan::command('nosql:health', function (Projections $projections) {
    $health = $projections->health();
    foreach ($health as $database => $status) {
        $this->line($database.' | '.$status);
    }

    return in_array('Unavailable', $health, true) ? 1 : 0;
})->purpose('Check the four NoSQL databases and MongoDB replica topology');

Artisan::command('nosql:sync {--limit=100}', function (Outbox $outbox, Projections $projections) {
    if (! config('nosql.enabled')) {
        $this->warn('Set NOSQL_ENABLED=true to process the outbox.');

        return 1;
    }

    $result = $outbox->process(max(1, min(1000, (int) $this->option('limit'))), $projections);
    $this->info(sprintf('Processed %d; retry scheduled %d; exhausted %d', $result['processed'], $result['failed'] - $result['exhausted'], $result['exhausted']));

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Deliver durable MongoDB events to the secondary stores');

Artisan::command('nosql:retry {id}', function (Outbox $outbox) {
    if (! $outbox->retry($this->argument('id'))) {
        $this->error('No failed event matched that ID.');

        return 1;
    }
    $this->info('Queued the unfinished projections.');

    return 0;
})->purpose('Retry one exhausted outbox event without repeating completed targets');

Artisan::command('stack:status', function (Outbox $outbox, Projections $projections) {
    $health = $projections->healthSnapshot();
    foreach ($health as $check) {
        $this->line(sprintf('%s | %s | %.2f ms', $check['database'], $check['status'], $check['elapsed_ms']));
    }
    try {
        $this->line('Pending: '.$outbox->collection()->countDocuments(['pending' => true]));
        $this->line('Failed: '.$outbox->collection()->countDocuments(['state' => 'failed']));
    } catch (Throwable) {
        $this->error('Outbox counts unavailable.');

        return 1;
    }

    return in_array('Unavailable', array_column($health, 'status'), true) ? 1 : 0;
})->purpose('Check all four databases and the MongoDB outbox');

foreach (['backup-all', 'export-all', 'restore-check'] as $command) {
    Artisan::command($command.' {--academic} {--compose-override=}', function () use ($command) {
        $project = config('nosql.compose_project');
        if (! app()->isLocal() || ! preg_match('/^flower-nosql[a-z0-9]*(?:-[a-z0-9]+)*$/D', $project)) {
            $this->error('Use a configured local NoSQL project.');

            return 1;
        }
        $arguments = ['pwsh', '-NoProfile', '-File', base_path('scripts/rehearse-nosql-restore.ps1'), '-ProjectName', $project];
        if ($this->option('academic')) {
            $arguments[] = '-Academic';
        }
        if ($override = $this->option('compose-override')) {
            $arguments = array_merge($arguments, ['-ComposeOverride', $override]);
        }
        if ($command !== 'restore-check') {
            $arguments[] = '-BackupOnly';
        }
        $process = new Process($arguments, base_path(), timeout: 900);

        return $process->run(fn ($type, $output) => $this->output->write($output));
    })->purpose('Write or rehearse the four-store native backup formats on the local lab');
}

Artisan::command('import-all {manifest} {--academic}', function () {
    if (! app()->isLocal()) {
        return 1;
    }
    $arguments = ['pwsh', '-NoProfile', '-File', base_path('scripts/import-nosql-backup.ps1'),
        '-Manifest', $this->argument('manifest')];
    if ($this->option('academic')) {
        $arguments[] = '-Academic';
    }
    $process = new Process($arguments, base_path(), timeout: 900);

    return $process->run(fn ($type, $output) => $this->output->write($output));
})->purpose('Verify a four-store manifest and load its archives into new local containers');

Artisan::command('cache:warm-catalog', function () {
    if (! config('nosql.strict_srs') || ! app()->isLocal()) {
        return 1;
    }
    foreach (['/', '/products'] as $path) {
        $response = Http::timeout(10)->get(rtrim(config('app.url'), '/').$path);
        if (! $response->successful()) {
            $this->error('The configured local app did not serve '.$path);

            return 1;
        }
    }
    $this->info('Homepage and catalog requested successfully.');

    return 0;
})->purpose('Warm the default homepage and catalog cache families over HTTP');

Artisan::command('redis:rebuild-derived', function (Outbox $outbox, Projections $projections) {
    if (! app()->isLocal() || ! config('nosql.strict_srs')
        || ! str_starts_with((string) config('database.redis.flower.prefix'), 'flower:rebuild:')) {
        $this->error('Configure a local flower:rebuild: namespace on an isolated Redis target.');

        return 1;
    }

    $cutoff = now('UTC')->startOfDay()->subDays(config('nosql.ranking_days') + 31)->getTimestampMs();
    $events = $outbox->collection()->find([
        'at' => ['$gte' => $cutoff],
        '$or' => [
            ['kind' => 'product.viewed'],
            ['kind' => 'order.status', 'data.status' => 'Completed'],
        ],
    ], ['sort' => ['at' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    $count = 0;
    foreach ($events as $event) {
        $projections->apply('redis', $event);
        $count++;
    }
    $this->info("Replayed {$count} events from MongoDB for views and ranking.");

    return 0;
})->purpose('Rebuild Redis projections from retained MongoDB events without restoring sessions');

Artisan::command('graph:rebuild', function (Projections $projections, Bridge $bridge) {
    $retryConnection = fn (callable $operation) => retry(3, $operation, 150,
        fn (Throwable $error) => $error instanceof ConnectionException);
    $bridge->call('neo4j.init');
    foreach (Product::query()->cursor()->chunk(100) as $products) {
        $retryConnection(fn () => $projections->graph($products->pluck('code')->all()));
    }
    $orders = $wishlists = 0;
    foreach (Order::query()->cursor() as $order) {
        $items = array_map(fn (array $item) => ['code' => $item['product_code'], 'quantity' => $item['quantity']], $order->items ?? []);
        $retryConnection(fn () => $projections->orderGraph($order->order_code, (string) $order->user_id, $order->status, $items));
        if ($order->status === 'Completed') {
            $retryConnection(fn () => $projections->graph([], (string) $order->user_id,
                bought: array_column($items, 'code')));
        }
        $orders++;
    }
    $snapshots = DB::connection('mongodb')->getDatabase()->wishlist_projections;
    foreach ($snapshots->find() as $snapshot) {
        $retryConnection(fn () => $bridge->call('neo4j.wishlist', [
            'key' => $snapshot['_id'], 'revision' => (int) $snapshot['revision'], 'active' => (bool) $snapshot['active'],
            'user' => $snapshot['user'], 'product' => $snapshot['product'],
        ]));
        $wishlists++;
    }
    foreach (Wishlist::query()->cursor()->chunk(100) as $rows) {
        $legacy = $rows->mapWithKeys(function (Wishlist $row): array {
            $user = (string) $row->user_id;
            $product = $row->product_code;

            return [hash('sha256', $user."\0".$product) => ['user' => $user, 'product' => $product]];
        });
        $known = $snapshots->distinct('_id', ['_id' => ['$in' => $legacy->keys()->all()]]);
        foreach ($legacy->except($known) as $key => $row) {
            $retryConnection(fn () => $bridge->call('neo4j.wishlist', $row + [
                'key' => $key, 'revision' => 0, 'active' => true,
            ]));
            $wishlists++;
        }
    }
    $this->info("Reconciled {$orders} orders and {$wishlists} wishlists from MongoDB.");

    return 0;
})->purpose('Reconcile order and wishlist projections without deleting the existing graph');

Artisan::command('nosql:reconcile {--backfill} {--replay}', function (Outbox $outbox, Projections $projections, Bridge $bridge) {
    if (! config('nosql.enabled')) {
        $this->warn('Set NOSQL_ENABLED=true to reconcile the projections.');

        return 1;
    }

    $failed = false;
    if ($this->option('backfill')) {
        foreach (Order::query()->cursor() as $order) {
            $kind = $order->status === 'Pending' ? 'order.created' : 'order.status';
            $at = match ($order->status) {
                'Pending' => $order->order_date,
                'Completed' => $order->completed_at ?? $order->updated_at,
                default => $order->updated_at,
            };
            $outbox->order($order, $kind, ($at ?? $order->order_date ?? now())->getTimestampMs());
        }
        $this->info('Queued initial/current states for pre-existing orders.');
    }
    if ($this->option('replay')) {
        $requeued = $outbox->collection()->updateMany(['pending' => false, 'state' => ['$ne' => 'failed']], [
            '$set' => ['pending' => true, 'state' => 'pending', 'done' => [], 'attempts' => 0, 'due' => new UTCDateTime],
        ])->getModifiedCount();
        $this->info('Requeued '.$requeued.' previously delivered events.');
    }

    try {
        $bridge->call('neo4j.init');
        foreach (Product::query()->cursor()->chunk(100) as $chunk) {
            $projections->graph($chunk->pluck('code')->all());
        }
        foreach (User::query()->cursor()->chunk(100) as $chunk) {
            $bridge->call('neo4j.identities', ['users' => $chunk->map(fn ($user) => (string) $user->getKey())->values()->all()]);
        }
        foreach (Category::query()->cursor()->chunk(100) as $chunk) {
            $bridge->call('neo4j.identities', ['categories' => $chunk->pluck('code')->filter()->values()->all()]);
        }
    } catch (Throwable $error) {
        $this->error('Graph reconciliation failed ('.$error::class.'). Rerun when Neo4j is reachable.');
        $failed = true;
    }

    return max((int) $failed, $this->call('nosql:sync', ['--limit' => 1000]));
})->purpose('Rebuild catalog projections and optionally backfill or replay events');

Artisan::command('nosql:retain-views', function (Outbox $outbox) {
    if (! config('nosql.enabled')) {
        return 1;
    }

    $config = config('database.redis.flower');
    $redis = new Client($config);
    $cursor = '0';
    $retired = 0;
    do {
        [$cursor, $keys] = $redis->executeRaw(['SCAN', $cursor, 'MATCH', $config['prefix'].'view-events:*', 'COUNT', 200]);
        foreach ($keys as $key) {
            $retired += (int) $redis->executeRaw(['EXPIRE', $key, 7776000, 'NX']);
        }
    } while ((string) $cursor !== '0');

    $cutoff = now('UTC')->startOfDay()->subDays(89)->getTimestampMs();
    $pruned = $outbox->collection()->deleteMany(['kind' => 'product.viewed', 'pending' => false, 'at' => ['$lt' => $cutoff]])->getDeletedCount();
    $this->info("Legacy sets scheduled for expiration: $retired. Delivered expired view events removed: $pruned.");

    return 0;
})->purpose('Apply the 90-day product-view replay and marker retention policy');

Artisan::command('nosql:benchmark {code} {--samples=100}', function (ReadCache $cache) {
    if (! config('nosql.enabled')) {
        $this->error('Enable the NoSQL read model first.');

        return 1;
    }

    $code = $this->argument('code');
    $samples = max(10, min(5000, (int) $this->option('samples')));
    $load = fn () => Product::where('code', $code)->first();
    if (! $load() || ! $cache->redis()->ping()) {
        $this->error('An existing product and working Redis are required.');

        return 1;
    }

    $key = 'cache:product:'.$code;
    $modes = [
        'mongo' => $load,
        'miss' => fn () => $cache->product($code, $load),
        'hit' => fn () => $cache->product($code, fn () => throw new RuntimeException('Cache hit was not served')),
    ];
    $results = [];
    foreach ($modes as $mode => $read) {
        $durations = [];
        $cache->product($code, $load);
        for ($i = 0; $i < $samples; $i++) {
            if ($mode === 'miss') {
                $cache->invalidate($key);
            }
            $start = hrtime(true);
            $read();
            $durations[] = (hrtime(true) - $start) / 1_000_000;
        }
        sort($durations);
        $results[$mode] = [
            'mean_ms' => round(array_sum($durations) / $samples, 4),
            'median_ms' => round($durations[(int) ceil($samples * 0.5) - 1], 4),
            'p95_ms' => round($durations[(int) ceil($samples * 0.95) - 1], 4),
        ];
    }

    $this->line(json_encode([
        'command' => 'php artisan nosql:benchmark '.$code.' --samples='.$samples,
        'os' => PHP_OS_FAMILY, 'php' => PHP_VERSION, 'catalog_size' => Product::count(), 'samples_per_mode' => $samples,
        'interpretation' => 'One process and one warm product. Lookup includes version fencing and cache metrics; invalidation before cold reads is excluded. No HTTP rendering or parallel load.',
        'latency' => $results,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
})->purpose('Measure real MongoDB and Redis product lookup latency');

if (config('nosql.enabled')) {
    if (config('nosql.strict_srs')) {
        Schedule::command('nosql:sync --limit=200')->everyTenSeconds()->withoutOverlapping(3);
    } else {
        Schedule::command('nosql:sync')->everyMinute()->withoutOverlapping();
    }
    if (app()->isLocal() && config('database.connections.mongodb.database') === 'shop_hoatuoi_nosql_demo') {
        Schedule::command('nosql:backup-work')->everyMinute()->withoutOverlapping();
    }
}
