<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BulkBranchProductMoveRequest;
use App\Http\Requests\BulkBranchProductSellingPriceRequest;
use App\Http\Traits\HasBranchAccess;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\User;
use App\Services\BranchProductService;
use App\Services\TieredPricingService;
use App\Support\BusinessQuantityPolicy;
use App\Support\StockValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BranchProductController extends Controller
{
    use HasBranchAccess;

    public function __construct(
        protected BranchProductService $branchProductService
    ) {}

    /**
     * List all products for a specific branch
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');
        $branchId = $request->input('branch_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        if (! $branchId) {
            return response()->json([
                'message' => 'Branch ID is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('view products', 'api', $businessId) && ! $user->hasPermissionTo('view inventory', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Verify branch belongs to business
        $branch = Branch::where('id', $branchId)
            ->where('business_id', $businessId)
            ->first();

        if (! $branch) {
            return response()->json(['message' => 'Branch not found'], 404);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchId, ['view products', 'view inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        // Get query parameters for filtering
        $isAvailable = $request->input('is_available');
        $isFeatured = $request->input('is_featured');
        $stockStatus = $request->input('stock_status'); // in_stock, low_stock, out_of_stock
        $search = $request->input('search');
        $perPage = $request->input('per_page', 15);

        $query = BranchProduct::where('branch_id', $branchId)
            ->with(['product.category', 'product.business']);

        // Apply filters
        if ($isAvailable !== null) {
            $query->where('is_available', filter_var($isAvailable, FILTER_VALIDATE_BOOLEAN));
        }

        if ($isFeatured !== null) {
            $query->where('is_featured', filter_var($isFeatured, FILTER_VALIDATE_BOOLEAN));
        }

        if ($stockStatus) {
            switch ($stockStatus) {
                case 'in_stock':
                    $query->inStock();
                    break;
                case 'low_stock':
                    $query->lowStock();
                    break;
                case 'out_of_stock':
                    $query->where('stock_quantity', '<=', 0)
                        ->where('allow_backorder', false);
                    break;
            }
        }

        if ($search) {
            $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id')) {
            $category = ProductCategory::where('id', $request->input('category_id'))
                ->where('business_id', $businessId)
                ->first();

            $categoryIds = $category
                ? [$category->id, ...$this->getAllDescendantCategoryIds($category)]
                : [];

            $query->whereHas('product', function ($q) use ($categoryIds) {
                $q->whereIn('category_id', $categoryIds);
            });
        }

        if ($request->filled('section_id')) {
            $query->whereHas('product.category', function ($q) use ($request) {
                $q->where('group_id', $request->input('section_id'));
            });
        }

        $this->applyBranchProductListSort($query, $request);

        $branchProducts = $query->paginate($perPage);

        // Transform data (reuse shared transformer so shape matches other endpoints)
        $data = $branchProducts->map(function (BranchProduct $branchProduct) {
            return $this->transformBranchProduct($branchProduct);
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $branchProducts->currentPage(),
                'last_page' => $branchProducts->lastPage(),
                'per_page' => $branchProducts->perPage(),
                'total' => $branchProducts->total(),
            ],
        ]);
    }

    /**
     * Stock alerts for one branch: low stock, out of stock and shelves to restock from the store.
     */
    public function alerts(Request $request): JsonResponse
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');
        $branchId = $request->input('branch_id');

        if (! $businessId) {
            return response()->json(['message' => 'Business context is required'], 400);
        }

        if (! $branchId || ! is_numeric($branchId)) {
            return response()->json(['message' => 'Branch ID is required'], 400);
        }

        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id
            && ! $user->checkPermissionTo('view inventory', 'api')
            && ! $user->checkPermissionTo('view products', 'api')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchExists = Branch::where('id', $branchId)->where('business_id', $businessId)->exists();
        if (! $branchExists) {
            return response()->json(['message' => 'Branch not found'], 404);
        }

        if (! $this->userHasBranchAccess($user, (int) $businessId, (int) $branchId, ['view inventory', 'view products'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $active = BranchProduct::query()
            ->where('branch_id', $branchId)
            ->where('is_available', true)
            ->whereHas('product', fn ($product) => $product->where('is_active', true))
            ->with('product');

        $lowStock = (clone $active)->lowStock()->get();

        $outOfStock = (clone $active)
            ->where('stock_quantity', '<=', 0)
            ->whereHas('product', function ($product) {
                $product->where(function ($tracking) {
                    $tracking->whereNull('stock_tracking')->orWhere('stock_tracking', '!=', 'none');
                });
            })
            ->get();

        $shelfRestock = (clone $active)
            ->where('store_quantity', '>', 0)
            ->get()
            ->filter(fn (BranchProduct $branchProduct): bool => $branchProduct->shelfNeedsRestocking());

        $toItems = fn ($branchProducts): array => $branchProducts
            ->map(fn (BranchProduct $branchProduct): array => $this->alertItem($branchProduct))
            ->sortBy([['stock_quantity', 'asc'], ['name', 'asc']])
            ->values()
            ->all();

        $data = [
            'low_stock' => $toItems($lowStock),
            'out_of_stock' => $toItems($outOfStock),
            'shelf_restock' => $toItems($shelfRestock),
        ];

        return response()->json([
            'data' => $data,
            'counts' => array_map('count', $data),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array{branch_product_id: int, product_id: int, name: string, sku: string|null, barcode: string|null, stock_quantity: float, shelf_quantity: float, store_quantity: float, low_stock_threshold: int}
     */
    private function alertItem(BranchProduct $branchProduct): array
    {
        return [
            'branch_product_id' => (int) $branchProduct->id,
            'product_id' => (int) $branchProduct->product_id,
            'name' => $branchProduct->product->name,
            'sku' => $branchProduct->product->sku,
            'barcode' => $branchProduct->product->barcode,
            'stock_quantity' => (float) $branchProduct->stock_quantity,
            'shelf_quantity' => (float) $branchProduct->shelf_quantity,
            'store_quantity' => (float) $branchProduct->store_quantity,
            'low_stock_threshold' => (int) ($branchProduct->low_stock_threshold ?? $branchProduct->product->low_stock_threshold ?? 0),
        ];
    }

    /**
     * Add or update a product in a branch
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission. Storekeepers (manage inventory)
        // may also add products to their branch.
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id
            && ! $user->hasPermissionTo('manage branch products', 'api', $businessId)
            && ! $user->checkPermissionTo('manage inventory', 'api')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->all();
        $validator = Validator::make($data, [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            ...BranchProductService::attributeRules(),
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Verify branch belongs to business
        $branch = Branch::where('id', $data['branch_id'])
            ->where('business_id', $businessId)
            ->first();

        if (! $branch) {
            return response()->json(['message' => 'Branch not found'], 404);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $data['branch_id'], ['manage branch products', 'manage inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        // Verify product belongs to business
        $product = Product::where('id', $data['product_id'])
            ->where('business_id', $businessId)
            ->first();

        if (! $product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        // Check if branch product already exists
        $branchProduct = BranchProduct::where('branch_id', $data['branch_id'])
            ->where('product_id', $data['product_id'])
            ->first();

        if ($branchProduct) {
            return response()->json([
                'message' => 'Product already exists in this branch. Use update endpoint to modify.',
            ], 422);
        }

        // A new branch product starts at the product's own price. A discount on top changes it.
        $newBranchProduct = new BranchProduct(['branch_id' => $data['branch_id']]);
        if ($refusal = $this->refusePriceChange($user, (int) $businessId, $newBranchProduct, Arr::except($data, 'selling_price'))) {
            return response()->json(['message' => $refusal], 403);
        }

        $branchProduct = $this->branchProductService->createForBranch($product, (int) $data['branch_id'], $data);

        $branchProduct->load('product.category');

        return response()->json([
            'message' => 'Product added to branch successfully',
            'data' => $this->transformBranchProduct($branchProduct),
        ], 201);
    }

    /**
     * Assign multiple products to a branch using default product data
     */
    public function assignMultiple(Request $request)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('manage branch products', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->all();
        $validator = Validator::make($data, [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Verify branch belongs to business
        $branch = Branch::where('id', $data['branch_id'])
            ->where('business_id', $businessId)
            ->first();

        if (! $branch) {
            return response()->json(['message' => 'Branch not found'], 404);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $data['branch_id'], 'manage branch products')) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        // Get all products that belong to the business
        $products = Product::whereIn('id', $data['product_ids'])
            ->where('business_id', $businessId)
            ->get();

        if ($products->count() !== count($data['product_ids'])) {
            return response()->json([
                'message' => 'Some products not found or do not belong to this business',
            ], 422);
        }

        // Get existing branch products to skip duplicates
        $existingBranchProducts = BranchProduct::where('branch_id', $data['branch_id'])
            ->whereIn('product_id', $data['product_ids'])
            ->pluck('product_id')
            ->toArray();

        $created = [];
        $skipped = [];

        foreach ($products as $product) {
            // Skip if already assigned
            if (in_array($product->id, $existingBranchProducts)) {
                $skipped[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'reason' => 'Product already assigned to this branch',
                ];

                continue;
            }

            // Use default product data
            $branchProduct = BranchProduct::create([
                'branch_id' => $data['branch_id'],
                'product_id' => $product->id,
                'cost_price' => $product->base_cost_price,
                'selling_price' => $product->base_selling_price,
                'compare_price' => $product->base_selling_price,
                'tax_rate' => $product->default_tax_rate,
                'stock_quantity' => 0,
                'shelf_quantity' => 0,
                'store_quantity' => 0,
                'low_stock_threshold' => $product->low_stock_threshold,
                'allow_backorder' => false,
                'is_available' => true,
                'is_featured' => false,
                'display_order' => 0,
            ]);

            $created[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'branch_product_id' => $branchProduct->id,
            ];
        }

        return response()->json([
            'message' => 'Products assigned to branch',
            'data' => [
                'branch_id' => $data['branch_id'],
                'branch_name' => $branch->name,
                'total_requested' => count($data['product_ids']),
                'created' => count($created),
                'skipped' => count($skipped),
                'created_products' => $created,
                'skipped_products' => $skipped,
            ],
        ], 201);
    }

    /**
     * Get a specific branch product
     */
    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('view products', 'api', $businessId) && ! $user->hasPermissionTo('view inventory', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchProduct = BranchProduct::with(['product.category', 'branch'])
            ->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        // Verify branch belongs to business
        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, ['view products', 'view inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        return response()->json([
            'data' => $this->transformBranchProduct($branchProduct),
        ]);
    }

    /**
     * Get tiered price for a branch product and quantity (for POS dynamic total).
     */
    public function getPrice(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');
        $quantity = (float) $request->input('quantity', 1);

        if (! $businessId) {
            return response()->json(['message' => 'Business context is required'], 400);
        }

        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('view products', 'api', $businessId) && ! $user->hasPermissionTo('view inventory', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, ['view products', 'view inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        if ($quantity <= 0) {
            return response()->json(['message' => 'Quantity must be greater than 0'], 422);
        }

        $result = app(TieredPricingService::class)->getUnitPrice($branchProduct, $quantity);

        return response()->json([
            'data' => [
                'unit_price' => $result['unit_price'],
                'total' => $result['total'],
                'tier_type' => $result['tier_type'],
                'product_unit_id' => $result['product_unit_id'],
                'quantity_tier_id' => $result['quantity_tier_id'],
                'cost_per_unit' => $result['cost_per_unit'],
            ],
        ]);
    }

    /**
     * Update a branch product
     */
    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('manage branch products', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        // Verify branch belongs to business
        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, 'manage branch products')) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $data = $request->all();
        $validator = Validator::make($data, [
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'compare_price' => ['nullable', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_type' => ['nullable', 'in:fixed,percentage'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'stock_quantity' => ['nullable', 'numeric', 'min:0'],
            'shelf_quantity' => ['nullable', 'numeric', 'min:0'],
            'store_quantity' => ['nullable', 'numeric', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'allow_backorder' => ['nullable', 'boolean'],
            'reorder_point' => ['nullable', 'integer', 'min:0'],
            'reorder_quantity' => ['nullable', 'numeric', 'min:0'],
            'is_available' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
            'display_order' => ['nullable', 'integer'],
            'bin_location' => ['nullable', 'string', 'max:255'],
            'shelf_location' => ['nullable', 'string', 'max:255'],
            'branch_meta_data' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Update only provided fields (a changed price needs its own permission, checked below)
        $updateData = [];
        $fillableFields = [
            'selling_price',
            'cost_price', 'compare_price',
            'discount_amount', 'discount_type', 'tax_rate',
            'stock_quantity', 'shelf_quantity', 'store_quantity',
            'low_stock_threshold', 'allow_backorder',
            'reorder_point', 'reorder_quantity',
            'is_available', 'is_featured', 'display_order',
            'bin_location', 'shelf_location', 'branch_meta_data',
        ];

        foreach ($fillableFields as $field) {
            if (array_key_exists($field, $data)) {
                $updateData[$field] = $data[$field];
            }
        }

        if ($refusal = $this->refusePriceChange($user, (int) $businessId, $branchProduct, $updateData)) {
            return response()->json(['message' => $refusal], 403);
        }

        // If shelf or store quantities are updated, recalculate total stock
        if (isset($updateData['shelf_quantity']) || isset($updateData['store_quantity'])) {
            $newShelf = $updateData['shelf_quantity'] ?? $branchProduct->shelf_quantity;
            $newStore = $updateData['store_quantity'] ?? $branchProduct->store_quantity;
            $updateData['stock_quantity'] = $newShelf + $newStore;
        }

        $branchProduct->update($updateData);
        $branchProduct->load('product.category');

        return response()->json([
            'message' => 'Branch product updated successfully',
            'data' => $this->transformBranchProduct($branchProduct),
        ]);
    }

    /**
     * Update selling price of a branch product.
     * Requires 'set branch product selling price' permission.
     */
    public function updateSellingPrice(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('set branch product selling price', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'selling_price' => ['required', 'numeric', 'min:0'],
        ]);

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, 'set branch product selling price')) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $branchProduct->selling_price = $validated['selling_price'];
        $branchProduct->save();
        $branchProduct->load('product.category');

        return response()->json([
            'message' => 'Selling price updated successfully',
            'data' => $this->transformBranchProduct($branchProduct),
        ]);
    }

    /**
     * Delete a branch product (remove product from branch)
     */
    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('manage branch products', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        // Verify branch belongs to business
        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, 'manage branch products')) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $branchProduct->delete();

        return response()->json([
            'message' => 'Product removed from branch successfully',
        ]);
    }

    /**
     * Update stock quantity for a branch product
     */
    public function updateStock(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('manage inventory', 'api', $businessId) && ! $user->hasPermissionTo('adjust inventory', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        // Verify branch belongs to business
        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, ['manage inventory', 'adjust inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $stockQtyRules = BusinessQuantityPolicy::stockQuantityRules($business);

        $data = $request->all();
        $validator = Validator::make($data, [
            'quantity' => $stockQtyRules,
            'operation' => ['required', 'in:add,subtract,set'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data['quantity'] = BusinessQuantityPolicy::normalizeForBusiness($business, (float) $data['quantity']);

        $previousQuantity = $branchProduct->stock_quantity;
        $branchProduct->updateStock($data['quantity'], $data['operation']);
        $branchProduct->load('product.category');

        return response()->json([
            'message' => 'Stock updated successfully',
            'data' => [
                'previous_quantity' => $previousQuantity,
                'new_quantity' => $branchProduct->stock_quantity,
                'operation' => $data['operation'],
                'branch_product' => $this->transformBranchProduct($branchProduct),
            ],
        ]);
    }

    /**
     * Get stock summary for a branch
     */
    public function stockSummary(Request $request)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');
        $branchId = $request->input('branch_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        if (! $branchId) {
            return response()->json([
                'message' => 'Branch ID is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('view inventory', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Verify branch belongs to business
        $branch = Branch::where('id', $branchId)
            ->where('business_id', $businessId)
            ->first();

        if (! $branch) {
            return response()->json(['message' => 'Branch not found'], 404);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchId, 'view inventory')) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $totalProducts = BranchProduct::where('branch_id', $branchId)->count();
        $inStockProducts = BranchProduct::where('branch_id', $branchId)
            ->inStock()
            ->count();
        $lowStockProducts = BranchProduct::where('branch_id', $branchId)
            ->lowStock()
            ->count();
        $outOfStockProducts = BranchProduct::where('branch_id', $branchId)
            ->where('stock_quantity', '<=', 0)
            ->where('allow_backorder', false)
            ->count();
        $needsReorderProducts = BranchProduct::where('branch_id', $branchId)
            ->whereNotNull('reorder_point')
            ->whereColumn('stock_quantity', '<=', 'reorder_point')
            ->count();

        $value = StockValue::withBatchCosts(BranchProduct::query())
            ->join('products', 'branch_products.product_id', '=', 'products.id')
            ->where('branch_products.branch_id', $branchId)
            ->selectRaw(
                'COALESCE(SUM(branch_products.stock_quantity * '.StockValue::UNIT_COST.'), 0) as cost,'.
                ' COALESCE(SUM(branch_products.stock_quantity * '.StockValue::UNIT_PRICE.'), 0) as retail,'.
                ' SUM(CASE WHEN branch_products.stock_quantity > 0 AND '.StockValue::UNIT_COST.' <= 0 THEN 1 ELSE 0 END) as without_cost'
            )
            ->toBase()
            ->first();
        $totalInventoryValue = (float) $value->cost;
        $totalRetailValue = (float) $value->retail;

        return response()->json([
            'data' => [
                'branch_id' => $branchId,
                'branch_name' => $branch->name,
                'summary' => [
                    'total_products' => $totalProducts,
                    'in_stock' => $inStockProducts,
                    'low_stock' => $lowStockProducts,
                    'out_of_stock' => $outOfStockProducts,
                    'needs_reorder' => $needsReorderProducts,
                ],
                'valuation' => [
                    'total_inventory_value' => round($totalInventoryValue, 2),
                    'total_retail_value' => round($totalRetailValue, 2),
                    'potential_profit' => round($totalRetailValue - $totalInventoryValue, 2),
                    'items_without_cost' => (int) $value->without_cost,
                ],
            ],
        ]);
    }

    /**
     * Bulk update branch products
     */
    public function bulkUpdate(Request $request)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('manage branch products', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->all();
        $validator = Validator::make($data, [
            'updates' => ['required', 'array'],
            'updates.*.id' => ['required', 'integer', 'exists:branch_products,id'],
            'updates.*.data' => ['required', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $updated = [];
        $failed = [];

        foreach ($data['updates'] as $update) {
            $branchProduct = BranchProduct::with('branch')->find($update['id']);

            if (! $branchProduct || $branchProduct->branch->business_id != $businessId) {
                $failed[] = [
                    'id' => $update['id'],
                    'reason' => 'Not found or access denied',
                ];

                continue;
            }

            // Verify user has access to this branch
            if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, 'manage branch products')) {
                $failed[] = [
                    'id' => $update['id'],
                    'reason' => 'You do not have access to this branch',
                ];

                continue;
            }

            // The row stays the same product in the same branch
            $changes = Arr::except($update['data'], ['branch_id', 'product_id']);
            if ($refusal = $this->refusePriceChange($user, (int) $businessId, $branchProduct, $changes)) {
                $failed[] = [
                    'id' => $update['id'],
                    'reason' => $refusal,
                ];

                continue;
            }

            try {
                $branchProduct->update($changes);
                $updated[] = $update['id'];
            } catch (\Exception $e) {
                $failed[] = [
                    'id' => $update['id'],
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'message' => 'Bulk update completed',
            'data' => [
                'updated' => $updated,
                'failed' => $failed,
                'total_attempted' => count($data['updates']),
                'successful' => count($updated),
                'failed_count' => count($failed),
            ],
        ]);
    }

    /**
     * Get branch products by category ID (includes all child and descendant categories)
     */
    public function getByCategory(Request $request)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');
        $categoryId = $request->input('category_id');
        $branchId = $request->input('branch_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        if (! $categoryId) {
            return response()->json([
                'message' => 'Category ID is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        // Set permission context and check permission
        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('view products', 'api', $businessId) && ! $user->hasPermissionTo('view inventory', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Get the category and verify it belongs to the business
        $category = ProductCategory::where('id', $categoryId)
            ->where('business_id', $businessId)
            ->first();

        if (! $category) {
            return response()->json(['message' => 'Category not found'], 404);
        }

        // Get all descendant category IDs recursively
        $categoryIds = $this->getAllDescendantCategoryIds($category);

        // Include the parent category itself
        array_unshift($categoryIds, $category->id);

        // Query parameters for filtering
        $isAvailable = $request->input('is_available');
        $isFeatured = $request->input('is_featured');
        $stockStatus = $request->input('stock_status');
        $search = $request->input('search');
        $perPage = $request->input('per_page', 15);

        // Build query for branch products
        $query = BranchProduct::with(['product.category', 'product.business'])
            ->whereHas('product', function ($q) use ($categoryIds) {
                $q->whereIn('category_id', $categoryIds);
            });

        // Filter by branch if provided
        if ($branchId) {
            $branch = Branch::where('id', $branchId)
                ->where('business_id', $businessId)
                ->first();

            if (! $branch) {
                return response()->json(['message' => 'Branch not found'], 404);
            }

            // Verify user has access to this branch
            if (! $this->userHasBranchAccess($user, $businessId, $branchId, ['view products', 'view inventory'])) {
                return response()->json(['message' => 'You do not have access to this branch'], 403);
            }

            $query->where('branch_id', $branchId);
        } else {
            // Scope to user's permitted branches
            $permittedBranches = $this->getPermittedBranches($user, $businessId, ['view products', 'view inventory']);
            if ($permittedBranches->isNotEmpty()) {
                $query->whereIn('branch_id', $permittedBranches);
            } else {
                // If no branch restrictions, get products from all branches in the business
                $query->whereHas('branch', function ($q) use ($businessId) {
                    $q->where('business_id', $businessId);
                });
            }
        }

        // Apply filters
        if ($isAvailable !== null) {
            $query->where('is_available', filter_var($isAvailable, FILTER_VALIDATE_BOOLEAN));
        }

        if ($isFeatured !== null) {
            $query->where('is_featured', filter_var($isFeatured, FILTER_VALIDATE_BOOLEAN));
        }

        if ($stockStatus) {
            switch ($stockStatus) {
                case 'in_stock':
                    $query->inStock();
                    break;
                case 'low_stock':
                    $query->lowStock();
                    break;
                case 'out_of_stock':
                    $query->where('stock_quantity', '<=', 0)
                        ->where('allow_backorder', false);
                    break;
            }
        }

        if ($search) {
            $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        $this->applyBranchProductListSort($query, $request);

        $branchProducts = $query->paginate($perPage);

        // Transform data
        $data = $branchProducts->map(function ($branchProduct) {
            return $this->transformBranchProduct($branchProduct);
        });

        return response()->json([
            'message' => 'Branch products retrieved successfully',
            'category' => [
                'id' => $category->id,
                'name' => $category->name,
                'breadcrumb' => $category->getBreadcrumb(),
            ],
            'included_categories' => count($categoryIds),
            'data' => $data,
            'meta' => [
                'current_page' => $branchProducts->currentPage(),
                'last_page' => $branchProducts->lastPage(),
                'per_page' => $branchProducts->perPage(),
                'total' => $branchProducts->total(),
            ],
        ]);
    }

    /**
     * List ordering for {@see index} and {@see getByCategory}.
     * Query:
     * - sort=selling_price_asc|selling_price_desc|lowest_price|highest_price|price_asc|price_desc (optional; default display_order, then created_at).
     * - price_sort_basis=selling|cost (optional; default selling). Controls which column price sorts use.
     *
     * @param  Builder<BranchProduct>  $query
     */
    private function applyBranchProductListSort(Builder $query, Request $request): void
    {
        $sort = $request->input('sort');
        $priceAsc = in_array($sort, ['selling_price_asc', 'lowest_price', 'price_asc'], true);
        $priceDesc = in_array($sort, ['selling_price_desc', 'highest_price', 'price_desc'], true);

        if ($priceAsc) {
            $basis = $request->input('price_sort_basis', 'selling');
            $priceColumn = $basis === 'cost' ? 'cost_price' : 'selling_price';

            $query->orderBy($priceColumn, 'asc')->orderBy('id', 'asc');
        } elseif ($priceDesc) {
            $basis = $request->input('price_sort_basis', 'selling');
            $priceColumn = $basis === 'cost' ? 'cost_price' : 'selling_price';

            $query->orderBy($priceColumn, 'desc')->orderBy('id', 'asc');
        } else {
            $query->orderBy('display_order')
                ->orderBy('created_at', 'desc');
        }
    }

    /**
     * Recursively get all descendant category IDs
     */
    private function getAllDescendantCategoryIds(ProductCategory $category): array
    {
        $categoryIds = [];

        $children = $category->children;

        foreach ($children as $child) {
            $categoryIds[] = $child->id;

            // Recursively get descendants of this child
            $childDescendants = $this->getAllDescendantCategoryIds($child);
            $categoryIds = array_merge($categoryIds, $childDescendants);
        }

        return $categoryIds;
    }

    /**
     * Move stock from store to shelf
     */
    public function moveToShelf(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        if ($this->userCannotDirectShelfStoreMove($user, $business, (int) $businessId)) {
            return response()->json(['message' => 'Unauthorized. Use shelf-store-move-requests to request a move for approval.'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        // Verify branch belongs to business
        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, ['approve shelf store move', 'manage inventory', 'adjust inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $stockQtyRules = BusinessQuantityPolicy::stockQuantityRules($business);

        $data = $request->all();
        $validator = Validator::make($data, [
            'quantity' => $stockQtyRules,
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data['quantity'] = BusinessQuantityPolicy::normalizeForBusiness($business, (float) $data['quantity']);

        if ($data['quantity'] > $branchProduct->store_quantity) {
            return response()->json([
                'message' => 'Insufficient quantity in store',
                'available_in_store' => $branchProduct->store_quantity,
            ], 422);
        }

        $previousShelf = $branchProduct->shelf_quantity;
        $previousStore = $branchProduct->store_quantity;

        $branchProduct->moveToShelf($data['quantity']);
        $branchProduct->load('product.category');

        return response()->json([
            'message' => 'Stock moved to shelf successfully',
            'data' => [
                'quantity_moved' => $data['quantity'],
                'previous_shelf_quantity' => $previousShelf,
                'new_shelf_quantity' => $branchProduct->shelf_quantity,
                'previous_store_quantity' => $previousStore,
                'new_store_quantity' => $branchProduct->store_quantity,
                'branch_product' => $this->transformBranchProduct($branchProduct),
            ],
        ]);
    }

    /**
     * Move stock from shelf to store
     */
    public function moveToStore(Request $request, int $id)
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        // Verify user has access to this business
        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        if ($this->userCannotDirectShelfStoreMove($user, $business, (int) $businessId)) {
            return response()->json(['message' => 'Unauthorized. Use shelf-store-move-requests to request a move for approval.'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($id);

        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        // Verify branch belongs to business
        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        // Verify user has access to this branch
        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, ['approve shelf store move', 'manage inventory', 'adjust inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $stockQtyRules = BusinessQuantityPolicy::stockQuantityRules($business);

        $data = $request->all();
        $validator = Validator::make($data, [
            'quantity' => $stockQtyRules,
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data['quantity'] = BusinessQuantityPolicy::normalizeForBusiness($business, (float) $data['quantity']);

        if ($data['quantity'] > $branchProduct->shelf_quantity) {
            return response()->json([
                'message' => 'Insufficient quantity on shelf',
                'available_on_shelf' => $branchProduct->shelf_quantity,
            ], 422);
        }

        $previousShelf = $branchProduct->shelf_quantity;
        $previousStore = $branchProduct->store_quantity;

        $branchProduct->moveToStore($data['quantity']);
        $branchProduct->load('product.category');

        return response()->json([
            'message' => 'Stock moved to store successfully',
            'data' => [
                'quantity_moved' => $data['quantity'],
                'previous_shelf_quantity' => $previousShelf,
                'new_shelf_quantity' => $branchProduct->shelf_quantity,
                'previous_store_quantity' => $previousStore,
                'new_store_quantity' => $branchProduct->store_quantity,
                'branch_product' => $this->transformBranchProduct($branchProduct),
            ],
        ]);
    }

    /**
     * Bulk move stock between shelf and store for one branch.
     */
    public function bulkMove(BulkBranchProductMoveRequest $request): JsonResponse
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        $businessId = (int) $businessId;

        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        if ($this->userCannotDirectShelfStoreMove($user, $business, $businessId)) {
            return response()->json(['message' => 'Unauthorized. Use shelf-store-move-requests to request a move for approval.'], 403);
        }

        $branchId = (int) $request->validated('branch_id');
        $branch = Branch::query()
            ->where('id', $branchId)
            ->where('business_id', $businessId)
            ->first();

        if (! $branch) {
            return response()->json(['message' => 'Branch not found or does not belong to this business.'], 404);
        }

        if (! $this->userHasBranchAccess($user, $businessId, $branchId, ['approve shelf store move', 'manage inventory', 'adjust inventory'])) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $direction = $request->validated('direction');
        $mode = $request->validated('mode');

        $results = DB::transaction(function () use ($request, $businessId, $branchId, $direction, $mode): array {
            $out = [];

            if ($mode === 'all') {
                $branchProducts = BranchProduct::query()
                    ->where('branch_id', $branchId)
                    ->whereNull('deleted_at')
                    ->whereHas('product', function ($q) use ($businessId): void {
                        $q->where('business_id', $businessId)->whereNull('deleted_at');
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->with('product')
                    ->get();

                foreach ($branchProducts as $branchProduct) {
                    $out[] = $this->applyBulkMoveRow($branchProduct, $direction, null);
                }

                return $out;
            }

            if ($mode === 'fixed_quantity') {
                $quantity = (int) $request->validated('quantity');
                foreach ($request->validated('branch_product_ids') as $bpId) {
                    $branchProduct = BranchProduct::query()
                        ->where('id', $bpId)
                        ->where('branch_id', $branchId)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->with('product')
                        ->first();

                    if (! $branchProduct || $branchProduct->product->business_id !== $businessId) {
                        $out[] = [
                            'branch_product_id' => (int) $bpId,
                            'quantity_requested' => $quantity,
                            'quantity_moved' => 0,
                            'skipped' => true,
                            'reason' => 'not_found_or_wrong_business',
                        ];

                        continue;
                    }

                    $out[] = $this->applyBulkMoveRow($branchProduct, $direction, $quantity);
                }

                return $out;
            }

            foreach ($request->validated('items') as $item) {
                $bpId = (int) $item['branch_product_id'];
                $quantity = (int) $item['quantity'];
                $branchProduct = BranchProduct::query()
                    ->where('id', $bpId)
                    ->where('branch_id', $branchId)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->with('product')
                    ->first();

                if (! $branchProduct || $branchProduct->product->business_id !== $businessId) {
                    $out[] = [
                        'branch_product_id' => $bpId,
                        'quantity_requested' => $quantity,
                        'quantity_moved' => 0,
                        'skipped' => true,
                        'reason' => 'not_found_or_wrong_business',
                    ];

                    continue;
                }

                $out[] = $this->applyBulkMoveRow($branchProduct, $direction, $quantity);
            }

            return $out;
        });

        $processed = count($results);
        $moved = count(array_filter($results, fn (array $r): bool => ($r['quantity_moved'] ?? 0) > 0));
        $skipped = count(array_filter($results, fn (array $r): bool => ($r['skipped'] ?? false) === true));

        return response()->json([
            'message' => 'Bulk move completed.',
            'summary' => [
                'processed' => $processed,
                'moved' => $moved,
                'skipped' => $skipped,
            ],
            'results' => $results,
        ]);
    }

    /**
     * Bulk update selling prices for branch products in one branch.
     * Requires the same permission as updateSellingPrice (owner or set branch product selling price).
     */
    public function bulkSellingPrice(BulkBranchProductSellingPriceRequest $request): JsonResponse
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json([
                'message' => 'Business context is required',
            ], 400);
        }

        $businessId = (int) $businessId;

        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo('set branch product selling price', 'api', $businessId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchId = (int) $request->validated('branch_id');
        $branch = Branch::query()
            ->where('id', $branchId)
            ->where('business_id', $businessId)
            ->first();

        if (! $branch) {
            return response()->json(['message' => 'Branch not found or does not belong to this business.'], 404);
        }

        if (! $this->userHasBranchAccess($user, $businessId, $branchId, 'set branch product selling price')) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        $items = $request->validated('items');

        $results = DB::transaction(function () use ($items, $businessId, $branchId): array {
            $out = [];
            foreach ($items as $item) {
                $bpId = (int) $item['branch_product_id'];
                $newPrice = (float) $item['selling_price'];

                $branchProduct = BranchProduct::query()
                    ->where('id', $bpId)
                    ->where('branch_id', $branchId)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->with(['branch', 'product'])
                    ->first();

                if (! $branchProduct || ! $branchProduct->product || $branchProduct->product->business_id !== $businessId) {
                    $out[] = [
                        'branch_product_id' => $bpId,
                        'previous_selling_price' => null,
                        'selling_price' => $newPrice,
                        'skipped' => true,
                        'reason' => 'not_found_or_wrong_business',
                    ];

                    continue;
                }

                $previous = (float) $branchProduct->selling_price;
                $branchProduct->selling_price = $newPrice;
                $branchProduct->save();

                $out[] = [
                    'branch_product_id' => $bpId,
                    'previous_selling_price' => $previous,
                    'selling_price' => $newPrice,
                    'skipped' => false,
                ];
            }

            return $out;
        });

        $processed = count($results);
        $updated = count(array_filter($results, fn (array $r): bool => ($r['skipped'] ?? false) === false));
        $skipped = count(array_filter($results, fn (array $r): bool => ($r['skipped'] ?? false) === true));

        return response()->json([
            'message' => 'Bulk selling price update completed.',
            'summary' => [
                'processed' => $processed,
                'updated' => $updated,
                'skipped' => $skipped,
            ],
            'results' => $results,
        ]);
    }

    /**
     * List unit prices for a branch product.
     */
    public function indexUnitPrices(Request $request, int $id)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'view products');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $prices = $branchProduct->unitPrices()->with('productUnit')->get();

        return response()->json(['data' => $prices]);
    }

    /**
     * Create a unit price for a branch product.
     */
    public function storeUnitPrice(Request $request, int $id)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'set branch product selling price');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $validated = $request->validate([
            'product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'selling_price' => ['required', 'numeric', 'min:0'],
        ]);

        if ($branchProduct->product_id !== ProductUnit::findOrFail($validated['product_unit_id'])->product_id) {
            return response()->json(['message' => 'Product unit does not belong to this product'], 422);
        }

        $unitPrice = $branchProduct->unitPrices()->create($validated);

        return response()->json(['message' => 'Unit price created', 'data' => $unitPrice->load('productUnit')], 201);
    }

    /**
     * Update a branch product unit price.
     */
    public function updateUnitPrice(Request $request, int $id, int $unitPriceId)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'set branch product selling price');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $unitPrice = $branchProduct->unitPrices()->find($unitPriceId);
        if (! $unitPrice) {
            return response()->json(['message' => 'Unit price not found'], 404);
        }

        $validated = $request->validate([
            'selling_price' => ['required', 'numeric', 'min:0'],
        ]);

        $unitPrice->update($validated);

        return response()->json(['message' => 'Unit price updated', 'data' => $unitPrice->fresh()->load('productUnit')]);
    }

    /**
     * Delete a branch product unit price.
     */
    public function destroyUnitPrice(Request $request, int $id, int $unitPriceId)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'set branch product selling price');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $unitPrice = $branchProduct->unitPrices()->find($unitPriceId);
        if (! $unitPrice) {
            return response()->json(['message' => 'Unit price not found'], 404);
        }

        $unitPrice->delete();

        return response()->json(['message' => 'Unit price deleted']);
    }

    /**
     * List quantity tiers for a branch product.
     */
    public function indexQuantityTiers(Request $request, int $id)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'view products');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $tiers = $branchProduct->quantityTiers()->orderBy('min_quantity')->get();

        return response()->json(['data' => $tiers]);
    }

    /**
     * Create a quantity tier for a branch product.
     */
    public function storeQuantityTier(Request $request, int $id)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'set branch product selling price');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $validated = $request->validate([
            'min_quantity' => ['required', 'integer', 'min:0'],
            'max_quantity' => ['nullable', 'integer', 'min:0'],
            'price_per_unit' => ['required', 'numeric', 'min:0'],
        ]);
        if (isset($validated['max_quantity']) && $validated['max_quantity'] < $validated['min_quantity']) {
            return response()->json(['message' => 'max_quantity must be greater than or equal to min_quantity'], 422);
        }

        $tier = $branchProduct->quantityTiers()->create($validated);

        return response()->json(['message' => 'Quantity tier created', 'data' => $tier], 201);
    }

    /**
     * Update a quantity tier.
     */
    public function updateQuantityTier(Request $request, int $id, int $tierId)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'set branch product selling price');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $tier = $branchProduct->quantityTiers()->find($tierId);
        if (! $tier) {
            return response()->json(['message' => 'Quantity tier not found'], 404);
        }

        $validated = $request->validate([
            'min_quantity' => ['sometimes', 'required', 'integer', 'min:0'],
            'max_quantity' => ['nullable', 'integer', 'min:0'],
            'price_per_unit' => ['sometimes', 'required', 'numeric', 'min:0'],
        ]);

        $tier->update($validated);

        return response()->json(['message' => 'Quantity tier updated', 'data' => $tier->fresh()]);
    }

    /**
     * Delete a quantity tier.
     */
    public function destroyQuantityTier(Request $request, int $id, int $tierId)
    {
        $branchProduct = $this->getBranchProductForRequest($request, $id, 'set branch product selling price');
        if ($branchProduct instanceof JsonResponse) {
            return $branchProduct;
        }

        $tier = $branchProduct->quantityTiers()->find($tierId);
        if (! $tier) {
            return response()->json(['message' => 'Quantity tier not found'], 404);
        }

        $tier->delete();

        return response()->json(['message' => 'Quantity tier deleted']);
    }

    /**
     * Get branch product for request; return JSON error or BranchProduct.
     */
    private function getBranchProductForRequest(Request $request, int $branchProductId, string $permission): BranchProduct|JsonResponse
    {
        $user = $request->user();
        $businessId = $request->header('X-Business-Id') ?? $request->input('business_id') ?? $request->input('current_business_id');

        if (! $businessId) {
            return response()->json(['message' => 'Business context is required'], 400);
        }

        $business = $user->businesses()
            ->where('businesses.id', $businessId)
            ->wherePivot('is_active', true)
            ->first();

        if (! $business) {
            return response()->json(['message' => 'Business not found or access denied'], 404);
        }

        setPermissionsTeamId($businessId);
        if ($business->owner_id !== $user->id && ! $user->hasPermissionTo($permission)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchProduct = BranchProduct::with('branch')->find($branchProductId);
        if (! $branchProduct) {
            return response()->json(['message' => 'Branch product not found'], 404);
        }

        if ($branchProduct->branch->business_id != $businessId) {
            return response()->json(['message' => 'Access denied'], 403);
        }

        if (! $this->userHasBranchAccess($user, $businessId, $branchProduct->branch_id, $permission)) {
            return response()->json(['message' => 'You do not have access to this branch'], 403);
        }

        return $branchProduct;
    }

    /**
     * Transform branch product for response
     */
    private function userCannotDirectShelfStoreMove(User $user, Business $business, int $businessId): bool
    {
        setPermissionsTeamId($businessId);

        return $business->owner_id !== $user->id
            && ! $user->hasPermissionTo('manage inventory', 'api', $businessId)
            && ! $user->hasPermissionTo('adjust inventory', 'api', $businessId)
            && ! $user->hasPermissionTo('approve shelf store move', 'api', $businessId);
    }

    /**
     * @return array{branch_product_id: int, quantity_requested?: int, quantity_moved: int, skipped: bool, reason?: string}
     */
    private function applyBulkMoveRow(BranchProduct $branchProduct, string $direction, ?int $requestedQuantity): array
    {
        $branchProduct->loadMissing('product');

        if ($branchProduct->product->stock_tracking === 'none') {
            return [
                'branch_product_id' => $branchProduct->id,
                'quantity_requested' => $requestedQuantity ?? 0,
                'quantity_moved' => 0,
                'skipped' => true,
                'reason' => 'stock_tracking_none',
            ];
        }

        $available = $direction === 'to_shelf'
            ? (int) $branchProduct->store_quantity
            : (int) $branchProduct->shelf_quantity;

        $requested = $requestedQuantity === null ? $available : $requestedQuantity;
        $toMove = min($requested, $available);

        if ($toMove <= 0) {
            return [
                'branch_product_id' => $branchProduct->id,
                'quantity_requested' => $requested,
                'quantity_moved' => 0,
                'skipped' => true,
                'reason' => 'no_stock_in_source',
            ];
        }

        $ok = $direction === 'to_shelf'
            ? $branchProduct->moveToShelf($toMove)
            : $branchProduct->moveToStore($toMove);

        if (! $ok) {
            return [
                'branch_product_id' => $branchProduct->id,
                'quantity_requested' => $requested,
                'quantity_moved' => 0,
                'skipped' => true,
                'reason' => 'move_failed',
            ];
        }

        return [
            'branch_product_id' => $branchProduct->id,
            'quantity_requested' => $requested,
            'quantity_moved' => $toMove,
            'skipped' => false,
        ];
    }

    private function transformBranchProduct(BranchProduct $branchProduct): array
    {
        return $this->branchProductService->transform($branchProduct);
    }
}
