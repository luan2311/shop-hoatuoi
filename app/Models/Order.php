<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Order extends Model
{
    protected $connection = 'mongodb';

    protected $fillable = [
        'order_code', 'checkout_key', 'user_id', 'customer', 'items', 'total_amount',
        'status', 'payment_method', 'order_date', 'subtotal_amount', 'discount_amount', 'voucher_code', 'voucher_reserved',
    ];

    const STATUSES = ['Pending', 'Processing', 'Shipped', 'Completed', 'Cancelled'];

    public const STATUS_LABELS = [
        'Pending' => 'Chờ xử lý',
        'Processing' => 'Đang đóng gói',
        'Shipped' => 'Đang giao hàng',
        'Completed' => 'Hoàn thành',
        'Cancelled' => 'Đã hủy',
    ];

    public const TRANSITIONS = [
        'Pending' => ['Processing', 'Cancelled'],
        'Processing' => ['Shipped', 'Cancelled'],
        'Shipped' => ['Completed'],
        'Completed' => [],
        'Cancelled' => [],
    ];

    protected function casts(): array
    {
        return ['order_date' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function getTotalAttribute(): int|float
    {
        return $this->attributes['total'] ?? $this->attributes['total_amount'] ?? 0;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusBadgeAttribute(): string
    {
        return match ($this->status) {
            'Pending' => 'warning',
            'Processing' => 'info',
            'Shipped' => 'primary',
            'Completed' => 'success',
            'Cancelled' => 'danger',
            default => 'secondary',
        };
    }
}
