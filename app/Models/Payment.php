<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'sale_id',
        'shift_id',
        'payment_method_id',
        'payment_method_option_id',
        'amount',
        'reference_number',
        'payment_date',
        'status',
        'notes',
        'metadata',
    ];

    /** Loaded with every payment, so wherever a method is shown its option can be too. */
    protected $with = ['paymentMethodOption'];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'datetime',
        'metadata' => 'array',
    ];

    // Relationships
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(SalesShift::class, 'shift_id');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** Kept on old payments after the option is removed. */
    public function paymentMethodOption(): BelongsTo
    {
        return $this->belongsTo(PaymentMethodOption::class)->withTrashed();
    }

    /** "Cash", or "Card · Moniepoint" when an option was used. */
    public function methodLabel(): ?string
    {
        $method = $this->paymentMethod?->name;
        $option = $this->paymentMethodOption?->name;

        return $method !== null && $option !== null ? "{$method} · {$option}" : $method;
    }

    // Scopes
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeForSale($query, $saleId)
    {
        return $query->where('sale_id', $saleId);
    }

    public function scopeDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('payment_date', [$startDate, $endDate]);
    }
}
