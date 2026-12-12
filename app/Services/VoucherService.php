<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use App\Services\NoSql\ReadCache;
use App\Services\NoSql\SecureState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoucherService
{
    public function totals(int $subtotal, ?string $code = null, ?User $buyer = null): array
    {
        $code = strtoupper(trim($code ?? ''));
        if ($code !== '' && config('nosql.strict_srs')) {
            return $this->quote($subtotal, $code, $buyer);
        }
        // Preserve the existing checkout offers. Shipping is already free.
        $discount = match ($code) {
            '', 'FREESHIP' => 0,
            'HOATUOI2026' => min(50000, $subtotal),
            default => throw ValidationException::withMessages([
                'voucher_code' => 'Mã ưu đãi không hợp lệ.',
            ]),
        };

        return [
            'subtotal_amount' => $subtotal,
            'discount_amount' => $discount,
            'total_amount' => $subtotal - $discount,
            'voucher_code' => $code !== '' ? $code : null,
        ];
    }

    private function quote(int $subtotal, string $code, ?User $buyer): array
    {
        $db = DB::connection('mongodb');
        $options = $db->transactionLevel() > 0 ? ['session' => $db->getSession()] : [];
        $document = $db->getDatabase()->vouchers->findOne(['code' => $code, 'active' => true], $options + ['typeMap' => ['root' => 'array']]);
        $now = time();
        if (! $document || ($document['starts_at'] ?? 0) > $now || ($document['ends_at'] ?? PHP_INT_MAX) <= $now
            || $subtotal < ($document['minimum'] ?? 0) || $document['used'] >= ($document['total_limit'] ?? PHP_INT_MAX)) {
            throw ValidationException::withMessages(['voucher_code' => 'Mã ưu đãi không hợp lệ hoặc đã hết lượt.']);
        }

        $discount = match ($document['kind']) {
            'FIXED' => $document['value'],
            'PERCENT' => intdiv($subtotal * $document['value'], 100),
            'FREESHIP' => 0,
        };
        $discount = min($subtotal, $discount, $document['maximum_discount'] ?? PHP_INT_MAX);
        if ($buyer) {
            $this->useVoucher($code, (string) $buyer->getKey(), $document, $options);
        }

        return [
            'subtotal_amount' => $subtotal, 'discount_amount' => $discount, 'total_amount' => $subtotal - $discount,
            'voucher_code' => $code, 'voucher_reserved' => $buyer !== null,
        ];
    }

    private function useVoucher(string $code, string $customer, array $voucher, array $options): void
    {
        $db = DB::connection('mongodb')->getDatabase();
        $id = hash('sha256', $code."\0".$customer);
        $customerUsed = $db->voucher_customers->findOne(['_id' => $id], $options)['used'] ?? 0;
        if ($customerUsed >= ($voucher['customer_limit'] ?? PHP_INT_MAX)) {
            throw ValidationException::withMessages(['voucher_code' => 'Đã đạt giới hạn ưu đãi của tài khoản.']);
        }
        $db->vouchers->updateOne(['code' => $code], ['$inc' => ['used' => 1]], $options);
        $db->voucher_customers->updateOne(['_id' => $id], [
            '$inc' => ['used' => 1], '$setOnInsert' => ['code' => $code, 'customer' => $customer],
        ], $options + ['upsert' => true]);
    }

    public function release(Order $order): void
    {
        if (! $order->voucher_reserved) {
            return;
        }
        $db = DB::connection('mongodb');
        $options = ['session' => $db->getSession()];
        $code = $order->voucher_code;
        $db->getDatabase()->vouchers->updateOne(['code' => $code, 'used' => ['$gt' => 0]], ['$inc' => ['used' => -1]], $options);
        $id = hash('sha256', $code."\0".(string) $order->user_id);
        $db->getDatabase()->voucher_customers->updateOne(['_id' => $id, 'used' => ['$gt' => 0]], ['$inc' => ['used' => -1]], $options);
    }

    public function reserve(string $voucher, string $owner): ?string
    {
        $code = strtoupper(trim($voucher));
        if ($code === '') {
            return null;
        }
        $limit = DB::connection('mongodb')->getDatabase()->vouchers->findOne(['code' => $code], ['projection' => ['total_limit' => 1]])['total_limit'] ?? PHP_INT_MAX;
        $key = 'voucher:reservations:'.hash('sha256', $code);
        $state = app(SecureState::class);
        $acquired = $state->execute(fn () => $state->redis()->eval(<<<'LUA'
local clock = redis.call('TIME')
local now = tonumber(clock[1])
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
if redis.call('ZCARD', KEYS[1]) >= tonumber(ARGV[2]) then return 0 end
redis.call('ZADD', KEYS[1], now + 30, ARGV[1])
redis.call('EXPIRE', KEYS[1], 30)
return 1
LUA, 1, $key, $owner, $limit));
        if (! $acquired) {
            throw ValidationException::withMessages(['voucher_code' => 'Mã ưu đãi đang được giữ cho đơn khác. Vui lòng thử lại.']);
        }

        return $key;
    }

    public function dropReservation(?string $key, string $owner): void
    {
        if ($key !== null) {
            $cache = app(ReadCache::class);
            $cache->soft(fn () => $cache->redis()->zrem($key, $owner));
        }
    }
}
