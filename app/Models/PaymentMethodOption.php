<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One way of taking a payment method, such as the Moniepoint machine under Card.
 */
class PaymentMethodOption extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'payment_method_id',
        'name',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * Whether the option is one of the method's. Removed options count too: a till that was
     * offline may still send a payment taken with one.
     */
    public static function belongsToMethod(int|string|null $optionId, int|string|null $methodId): bool
    {
        return is_numeric($optionId) && is_numeric($methodId) && static::withTrashed()
            ->whereKey($optionId)
            ->where('payment_method_id', $methodId)
            ->exists();
    }
}
