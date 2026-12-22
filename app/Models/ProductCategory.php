<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ProductCategory extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'uuid',
        'business_id',
        'parent_id',
        'name',
        'slug',
        'description',
        'image',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'group_id' => 'integer',
        'requires_production_date' => 'boolean',
        'requires_expiry_date' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($category) {
            if (empty($category->uuid)) {
                $category->uuid = Str::uuid();
            }
            if (empty($category->slug)) {
                $category->slug = Str::slug($category->name);
            }
        });
    }

    /**
     * Get the business that owns the category
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Get the parent category
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'parent_id');
    }

    /**
     * Get the section (device group) this category is sold from.
     * Set through the category controller only, so it is not mass assignable.
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class, 'group_id');
    }

    /**
     * Give this category the settings every subcategory shares with its parent:
     * the section, and which dates received stock needs
     */
    public function inheritSettingsFrom(ProductCategory $parent): void
    {
        $this->group_id = $parent->group_id;
        $this->requires_production_date = $parent->requires_production_date;
        $this->requires_expiry_date = $parent->requires_expiry_date;
    }

    /**
     * Pass this category's inherited settings on to every subcategory, at any level
     */
    public function applySettingsToDescendants(): void
    {
        foreach ($this->children()->get() as $child) {
            $child->inheritSettingsFrom($this);
            if ($child->isDirty()) {
                $child->save();
            }
            $child->applySettingsToDescendants();
        }
    }

    /**
     * Get all child categories (subcategories)
     */
    public function children(): HasMany
    {
        return $this->hasMany(ProductCategory::class, 'parent_id')
            ->orderBy('sort_order');
    }

    /**
     * Get all active child categories
     */
    public function activeChildren(): HasMany
    {
        return $this->children()->where('is_active', true);
    }

    /**
     * Get all descendants (children, grandchildren, etc.) recursively
     */
    public function descendants(): HasMany
    {
        return $this->children()->with('descendants');
    }

    /**
     * Get all products in this category
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }

    /**
     * Get all active products in this category
     */
    public function activeProducts(): HasMany
    {
        return $this->products()->where('is_active', true);
    }

    /**
     * Get all ancestor categories (parent, grandparent, etc.)
     */
    public function ancestors()
    {
        $ancestors = collect([]);
        $parent = $this->parent;

        while ($parent) {
            $ancestors->push($parent);
            $parent = $parent->parent;
        }

        return $ancestors;
    }

    /**
     * Get the breadcrumb path (array of category names from root to current)
     */
    public function getBreadcrumb(): array
    {
        $breadcrumb = [$this->name];
        $parent = $this->parent;

        while ($parent) {
            array_unshift($breadcrumb, $parent->name);
            $parent = $parent->parent;
        }

        return $breadcrumb;
    }

    /**
     * Get the depth/level of this category (0 for root categories)
     */
    public function getDepth(): int
    {
        return $this->ancestors()->count();
    }

    /**
     * Check if this category is a root category (has no parent)
     */
    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * Check if this category has children
     */
    public function hasChildren(): bool
    {
        return $this->children()->exists();
    }

    /**
     * Check if this category is a descendant of another category
     */
    public function isDescendantOf(ProductCategory $category): bool
    {
        return $this->ancestors()->contains('id', $category->id);
    }

    /**
     * Scope to get only root categories (no parent)
     */
    public function scopeRoots($query)
    {
        return $query->whereNull('parent_id');
    }

    /**
     * Scope to get only active categories
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to filter by business
     */
    public function scopeForBusiness($query, int $businessId)
    {
        return $query->where('business_id', $businessId);
    }
}
