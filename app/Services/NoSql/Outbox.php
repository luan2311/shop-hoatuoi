<?php

namespace App\Services\NoSql;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Operation\FindOneAndUpdate;
use Throwable;

class Outbox
{
    public function collection(): Collection
    {
        return DB::connection('mongodb')->getDatabase()->nosql_outbox;
    }

    public function record(string $id, string $kind, array $data, ?int $at = null): void
    {
        if (! config('nosql.enabled')) {
            return;
        }
        $connection = DB::connection('mongodb');
        $options = ['upsert' => true];
        if ($connection->transactionLevel() > 0) {
            $options['session'] = $connection->getSession();
        }

        $this->collection()->updateOne(['_id' => $id], ['$setOnInsert' => [
            'kind' => $kind, 'data' => $data, 'at' => $at ?? now()->getTimestampMs(),
            'pending' => true, 'due' => new UTCDateTime, 'attempts' => 0, 'done' => [],
            'state' => 'pending',
            'priority' => match ($kind) {
                'order.created', 'order.status', 'wishlist.changed' => 1,
                'search.recorded' => -1,
                default => 0,
            },
        ]], $options);
    }

    public function order(Order $order, string $kind, ?int $at = null): void
    {
        $this->record($kind.':'.$order->getKey().':'.$order->status, $kind, [
            'order' => $order->order_code,
            'status' => $order->status,
            'user' => (string) $order->user_id,
            'items' => array_map(fn (array $item) => [
                'code' => $item['product_code'], 'quantity' => (int) $item['quantity'],
            ], $order->items ?? []),
        ], $at);
    }

    public function bestEffort(callable $fn): void
    {
        if (! config('nosql.enabled')) {
            return;
        }

        try {
            $fn();
        } catch (Throwable $error) {
            logger()->warning('NoSQL optional event could not be recorded', ['type' => $error::class]);
        }
    }

    public function wishlist(string $user, string $product, bool $active): void
    {
        if (! config('nosql.strict_srs')) {
            return;
        }
        $connection = DB::connection('mongodb');
        $key = hash('sha256', $user."\0".$product);
        $snapshot = $connection->getDatabase()->wishlist_projections->findOneAndUpdate(
            ['_id' => $key],
            ['$inc' => ['revision' => 1], '$set' => ['user' => $user, 'product' => $product, 'active' => $active]],
            ['session' => $connection->getSession(), 'upsert' => true,
                'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );
        $this->record('wishlist:'.$key.':'.$snapshot['revision'], 'wishlist.changed', [
            'key' => $key, 'revision' => $snapshot['revision'], 'active' => $active, 'user' => $user, 'product' => $product,
        ]);
    }

    public function process(int $limit, Projections $projections): array
    {
        $processed = $failed = $exhausted = 0;
        $cutoff = new UTCDateTime;
        for ($i = 0; $i < $limit; $i++) {
            $token = bin2hex(random_bytes(16));
            $event = $this->collection()->findOneAndUpdate(
                ['pending' => true, 'due' => ['$lte' => $cutoff]],
                ['$set' => ['due' => new UTCDateTime(now()->addSeconds(120)), 'lease' => $token, 'state' => 'processing'], '$inc' => ['attempts' => 1]],
                ['sort' => ['priority' => -1, 'due' => 1, '_id' => 1], 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER,
                    'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
            );
            if ($event === null) {
                break;
            }

            $filter = ['_id' => $event['_id'], 'lease' => $token];
            $errors = [];
            foreach (array_diff($projections->targets($event['kind']), $event['done']) as $target) {
                try {
                    $projections->apply($target, $event);
                    $this->collection()->updateOne($filter, [
                        '$addToSet' => ['done' => $target], '$set' => ['delivered_at.'.$target => new UTCDateTime],
                    ]);
                } catch (Throwable $error) {
                    $errors[] = $target;
                    logger()->warning('NoSQL projection failed', [
                        'event_id' => $event['_id'], 'target' => $target, 'type' => $error::class,
                    ]);
                }
            }
            $delay = min(300, 2 ** min(8, $event['attempts']));
            $terminal = $errors !== [] && $event['attempts'] >= 10;
            $state = $errors === [] ? 'completed' : ($terminal ? 'failed' : 'retry');
            $this->collection()->updateOne($filter, [
                '$set' => [
                    'pending' => $state === 'retry', 'state' => $state,
                    'errors' => $errors, 'due' => new UTCDateTime(now()->addSeconds($delay)),
                ],
                '$unset' => ['lease' => 1],
            ]);
            $errors === [] ? $processed++ : $failed++;
            $exhausted += (int) $terminal;
        }

        return compact('processed', 'failed', 'exhausted');
    }

    public function retry(string $id): bool
    {
        return $this->collection()->updateOne(['_id' => $id, 'state' => 'failed'], [
            '$set' => ['pending' => true, 'state' => 'retry', 'attempts' => 0, 'due' => new UTCDateTime],
        ])->getModifiedCount() === 1;
    }
}
