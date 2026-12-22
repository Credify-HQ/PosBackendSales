<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentMethod extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'business_id',
        'name',
        'type',
        'description',
        'account_details',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'account_details' => 'array',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    // Relationships
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    // Scopes
    public function scopeForBusiness($query, $businessId)
    {
        return $query->where('business_id', $businessId);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Give a business the default payment methods, unless it already has any, active or not.
     *
     * @return bool Whether the defaults were added.
     */
    public static function ensureDefaultsForBusiness(int $businessId): bool
    {
        if (static::forBusiness($businessId)->exists()) {
            return false;
        }

        $defaults = [
            ['name' => 'Cash', 'type' => 'cash', 'sort_order' => 1],
            ['name' => 'Credit/Debit Card', 'type' => 'card', 'sort_order' => 2],
            ['name' => 'Mobile Money', 'type' => 'mobile_money', 'sort_order' => 3],
        ];

        foreach ($defaults as $method) {
            static::create([
                ...$method,
                'business_id' => $businessId,
                'is_active' => true,
            ]);
        }

        return true;
    }
}
