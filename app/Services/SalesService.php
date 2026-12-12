<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\NoSql\Outbox;
use App\Services\NoSql\ReadCache;
use App\Services\NoSql\SecureState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;

class SalesService
{
    // The supplied initializer uses ObjectId; earlier documents may use strings.
    public function owned(Builder $query, User $user): Builder
    {
        return $query->whereIn('user_id', [(string) $user->id, new ObjectId($user->id)]);
    }

    public function cart(User $user): ?Cart
    {
        return $this->owned(Cart::query(), $user)->first();
    }

    public function readCart(User $user): ?Cart
    {
        return app(ReadCache::class)->cart((string) $user->id, fn () => $this->cart($user));
    }

    public function summary(?Cart $cart, ?string $voucherCode = null): array
    {
        $items = $cart?->items ?? [];
        $codes = array_column($items, 'product_code');
        $products = Product::whereIn('code', $codes)->get();
        $productsMap = [];
        foreach ($products as $p) {
            $productsMap[$p->code] = $p;
            $productsMap[strtolower($p->code)] = $p;
        }

        $lines = [];
        foreach ($items as $item) {
            $code = $item['product_code'];
            $product = $productsMap[$code] ?? $productsMap[strtolower($code)] ?? Product::where('code', 'regex', '/^'.preg_quote($code, '/').'$/i')->first();
            $price = $product ? $this->price($product) : null;
            $lines[] = [
                'code' => $item['product_code'],
                'product' => $product,
                'quantity' => $item['quantity'],
                'unit_price' => $price,
                'subtotal' => $price !== null ? $price * $item['quantity'] : 0,
            ];
        }

        $totals = app(VoucherService::class)->totals(array_sum(array_column($lines, 'subtotal')), $voucherCode);

        return ['lines' => $lines, 'total' => $totals['total_amount']] + $totals;
    }

    public function change(User $user, string $action, ?string $key = null, int $quantity = 1, bool $removeFromWishlist = false): void
    {
        // Create outside the transaction so a concurrent first add uses the unique owner index.
        $cart = $this->cart($user) ?? Cart::firstOrCreate(['user_id' => new ObjectId($user->id)], ['items' => []]);

        $eventId = 'cart:'.Str::ulid();
        $this->runTransaction(function () use ($cart, $action, $key, $quantity, $user, $eventId, $removeFromWishlist): void {
            $cart = Cart::findOrFail($cart->id);
            $items = collect($cart->items ?? [])->keyBy('product_code');
            if ($action === 'clear') {
                $items = collect();
            } elseif ($action === 'remove') {
                $matchedKey = $items->keys()->first(fn ($k) => strcasecmp((string) $k, (string) $key) === 0);
                abort_unless($matchedKey !== null, 404);
                $items->forget($matchedKey);
            } else {
                $product = $action === 'add'
                    ? Product::findOrFail($key)
                    : (Product::where('code', $key)->first() ?? Product::where('code', 'regex', '/^'.preg_quote($key, '/').'$/i')->firstOrFail());
                if ($action === 'update') {
                    $matchedKey = $items->keys()->first(fn ($k) => strcasecmp((string) $k, (string) $product->code) === 0);
                    abort_unless($matchedKey !== null, 404);
                }
                $amount = $quantity + ($action === 'add' ? ($items->get($product->code)['quantity'] ?? 0) : 0);
                app(ProductLifecycle::class)->lock($product);
                $this->available($product, $amount);
                $items->put($product->code, ['product_code' => $product->code, 'quantity' => $amount]);
                if ($action === 'add' && $removeFromWishlist) {
                    if (Wishlist::ofUser($user)->where('product_code', $product->code)->delete() > 0) {
                        app(Outbox::class)->wishlist((string) $user->getKey(), $product->code, false);
                    }
                }
            }
            $cart->items = $items->values()->all();
            $cart->save();
            app(Outbox::class)->record($eventId, 'cart.changed', ['user' => (string) $user->id]);
        });
        $this->invalidateCart((string) $user->id);
    }

    public function checkout(User $user, array $data): Order
    {
        if (! config('nosql.strict_srs')) {
            return $this->placeOrder($user, $data);
        }
        $state = app(SecureState::class);
        $cache = app(ReadCache::class);
        $voucher = app(VoucherService::class);
        $owner = (string) Str::ulid();
        $lock = 'lock:checkout:'.$user->getKey();
        $acquired = $state->execute(fn () => $state->redis()->set($lock, $owner, 'PX', 10000, 'NX'));
        abort_unless($acquired, 409, 'Đơn hàng của bạn đang được xử lý. Vui lòng thử lại.');
        $reservation = null;
        try {
            $checkoutKey = hash('sha256', $user->id.':'.$data['checkout_token']);
            $previous = $this->owned(Order::query(), $user)->where('checkout_key', $checkoutKey)->first();
            if ($previous) {
                return $previous;
            }
            $reservation = $voucher->reserve($data['voucher_code'] ?? '', $owner);

            return $this->placeOrder($user, $data);
        } finally {
            $voucher->dropReservation($reservation, $owner);
            $cache->soft(fn () => $cache->redis()->eval(<<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA, 1, $lock, $owner));
        }
    }

    private function placeOrder(User $user, array $data): Order
    {
        $order = $this->runTransaction(function () use ($user, $data): Order {
            $key = hash('sha256', $user->id.':'.$data['checkout_token']);
            $previous = $this->owned(Order::query(), $user)->where('checkout_key', $key)->first();
            if ($previous) {
                // A retried form must never purchase items added after the original checkout.
                return $previous;
            }

            if (config('nosql.strict_srs')) {
                $active = User::whereKey($user->getKey())->where('is_active', '!=', false)
                    ->where('auth_revision', $user->auth_revision)->increment('checkout_revision');
                abort_unless($active === 1, 403, 'Tài khoản hoặc quyền của phiên đã thay đổi.');
            }
            $cart = $this->cart($user);
            if (! $cart || empty($cart->items)) {
                throw ValidationException::withMessages(['cart' => 'Giỏ hàng đang trống.']);
            }

            // Reject unknown codes before any stock write; never accept client money fields.
            if (! config('nosql.strict_srs')) {
                app(VoucherService::class)->totals(0, $data['voucher_code'] ?? null);
            }
            $snapshots = [];
            foreach ($cart->items as $item) {
                $product = Product::where('code', $item['product_code'])->first();
                if (! $product) {
                    throw ValidationException::withMessages(['cart' => 'Sản phẩm trong giỏ không còn tồn tại.']);
                }
                $quantity = $item['quantity'];
                $this->available($product, $quantity);
                $price = $this->price($product);
                // Conditional decrement also protects stock when two customers buy together.
                $changed = Product::whereKey($product->id)->where('stock', '>=', $quantity)
                    ->selling()->where('status', 'Còn hàng')->decrement('stock', $quantity);
                if ($changed !== 1) {
                    throw ValidationException::withMessages(['cart' => 'Tồn kho vừa thay đổi. Vui lòng thử lại.']);
                }
                $snapshots[] = [
                    'product_code' => $product->code,
                    'product_name' => $product->name,
                    'product_slug' => $product->slug,
                    'image' => $product->image,
                    'price' => $price,
                    'quantity' => $quantity,
                    'subtotal' => $price * $quantity,
                ];
            }

            $totals = app(VoucherService::class)->totals(
                array_sum(array_column($snapshots, 'subtotal')), $data['voucher_code'] ?? null,
                config('nosql.strict_srs') ? $user : null,
            );
            $order = Order::create([
                'order_code' => 'HD-'.Str::ulid(),
                'checkout_key' => $key,
                'user_id' => new ObjectId($user->id),
                'customer' => [
                    'name' => $data['receiver_name'],
                    'phone' => $data['receiver_phone'],
                    'address' => $data['receiver_address'],
                    'email' => $data['email'] ?? $user->email,
                    'note' => $data['note'] ?? null,
                ],
                'items' => $snapshots,
                'payment_method' => $data['payment_method'],
                'status' => 'Pending',
                'order_date' => now(),
            ] + $totals);
            // Updating the same document makes concurrent checkout/cart edits conflict and retry.
            $cart->items = [];
            $cart->save();

            app(Outbox::class)->order($order, 'order.created');

            return $order;
        });

        $this->invalidateCart((string) $user->id, $order->items);

        return $order;
    }

    public function transition(string $id, string $status, bool $allowEarlyCompletion = false): void
    {
        $order = $this->runTransaction(function () use ($id, $status, $allowEarlyCompletion): Order {
            $order = Order::findOrFail($id);
            $completeFromList = $allowEarlyCompletion && $status === 'Completed' && ! config('nosql.strict_srs');
            if ($completeFromList && $order->status === 'Completed') {
                return $order;
            }

            $allowed = Order::TRANSITIONS[$order->status] ?? [];
            if ($completeFromList && in_array($order->status, ['Pending', 'Processing'], true)) {
                $allowed[] = 'Completed';
            }
            if (! in_array($status, $allowed, true)) {
                throw ValidationException::withMessages(['status' => 'Không thể chuyển sang trạng thái này.']);
            }
            if ($status === 'Cancelled') {
                app(VoucherService::class)->release($order);
                foreach ($order->items as $item) {
                    // Never restore stock to a different or missing product silently.
                    $changed = Product::where('code', $item['product_code'])->increment('stock', $item['quantity']);
                    if ($changed !== 1) {
                        throw ValidationException::withMessages(['status' => 'Không thể hoàn tồn kho: sản phẩm không còn tồn tại.']);
                    }
                }
            }
            $order->status = $status;
            $changedAt = now('UTC');
            if ($status === 'Completed') {
                $order->completed_at = $changedAt;
            }
            $order->save();
            app(Outbox::class)->order($order, 'order.status', $changedAt->getTimestampMs());

            return $order;
        });

        if (in_array($status, ['Cancelled', 'Completed'], true)) {
            $this->invalidateCart(null, $order->items);
        }
    }

    private function invalidateCart(?string $user, array $items = []): void
    {
        if (config('nosql.enabled')) {
            $keys = array_map(fn ($code) => 'cache:product:'.$code, array_column($items, 'product_code'));
            if ($user !== null) {
                $keys[] = 'cart:'.$user;
            }
            $cache = app(ReadCache::class);
            $cache->soft(fn () => $cache->invalidate(...$keys));
            if ($items !== []) {
                $cache->soft(fn () => $cache->invalidateCatalog());
            }
        }
    }

    protected function runTransaction(callable $callback)
    {
        return DB::connection('mongodb')->transaction($callback, attempts: 5);
    }

    private function available(Product $product, mixed $quantity): void
    {
        if (! is_int($quantity) || $quantity < 1 || $quantity > 999
            || ! $product->is_selling || $product->status !== 'Còn hàng' || $quantity > ($product->stock ?? 0)) {
            throw ValidationException::withMessages(['quantity' => 'Số lượng không hợp lệ hoặc vượt tồn kho.']);
        }
    }

    private function price(Product $product): int
    {
        $price = (string) $product->price;
        if (! is_numeric($price) || (float) $price < 0 || (float) $price > 1000000000
            || floor((float) $price) != (float) $price) {
            throw ValidationException::withMessages(['cart' => 'Giá sản phẩm không hợp lệ. Vui lòng liên hệ cửa hàng.']);
        }

        return (int) $price;
    }
}
