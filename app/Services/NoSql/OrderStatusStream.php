<?php

namespace App\Services\NoSql;

use App\Models\Order;
use App\Models\User;
use Predis\Client;
use Predis\CommunicationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderStatusStream
{
    public static function channel(string $code): string
    {
        return 'order-status:'.hash('sha256', $code);
    }

    public function response(Order $order, User $viewer): StreamedResponse
    {
        return response()->stream(function () use ($order, $viewer): void {
            $redis = new Client(array_replace(config('database.redis.flower'), ['read_write_timeout' => 4]));
            try {
                $subscription = $redis->pubSubLoop();
                $subscription->subscribe(config('database.redis.flower.prefix').self::channel($order->order_code));
                foreach ($subscription as $message) {
                    if (connection_aborted()) {
                        return;
                    }

                    if ($message->kind === 'subscribe' || $message->kind === 'message') {
                        $current = $order->fresh();
                        $currentViewer = $viewer->fresh();
                        if (! $current || ! $currentViewer?->isActive()
                            || (config('nosql.strict_srs') && $currentViewer->auth_revision !== $viewer->auth_revision)
                            || ((string) $current->user_id !== (string) $currentViewer->id && ! $currentViewer->isAdmin())) {
                            echo "event: forbidden\ndata: {}\n\n";

                            return;
                        }

                        echo 'event: '.($message->kind === 'subscribe' ? 'snapshot' : 'status')."\n";
                        echo 'data: '.json_encode(['status' => $current->status], JSON_THROW_ON_ERROR)."\n\n";
                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                        flush();
                    }
                    if ($message->kind === 'message') {
                        return;
                    }
                }
            } catch (CommunicationException) {
                // EventSource reconnects and reloads the authoritative MongoDB snapshot.
            } finally {
                $redis->disconnect();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'private, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
