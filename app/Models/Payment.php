<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $bill_id
 * @property string $method
 * @property string|null $external_reference_number
 * @property string|null $provider
 * @property bool $is_test
 * @property string $applied_amount
 * @property Carbon $created_at
 * @property Carbon|null $paid_at
 */
#[Fillable([
    'bill_id',
    'transaction_id',
    'amount',
    'applied_amount',
    'change_amount',
    'method',
    'external_reference_number',
    'provider',
    'provider_transaction_id',
    'provider_checkout_session_id',
    'is_test',
    'paid_at',
    'processed_by',
])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'applied_amount' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'is_test' => 'boolean',
            'paid_at' => 'datetime',
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class);
    }
}
