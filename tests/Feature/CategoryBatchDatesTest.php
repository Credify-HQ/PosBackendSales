<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\GoodsReceivedNote;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CategoryBatchDatesTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->business = Business::create(['name' => 'Shop', 'email' => 'shop@test.com', 'owner_id' => $owner->id]);
        $owner->businesses()->attach($this->business->id, ['is_active' => true]);
        $this->branch = Branch::create(['business_id' => $this->business->id, 'name' => 'Main', 'code' => 'MAIN']);
        $this->supplier = Supplier::create([
            'business_id' => $this->business->id, 'code' => 'S1', 'name' => 'Supplier', 'is_active' => true,
        ]);

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', (string) $this->business->id);
    }

    private function category(string $name, bool $production = false, ?int $parentId = null, ?bool $expiry = null): int
    {
        return $this->postJson('/api/categories', [
            'name' => $name, 'parent_id' => $parentId,
            'requires_production_date' => $production, 'requires_expiry_date' => $expiry ?? $production,
        ])->assertCreated()->json('data.id');
    }

    private function product(string $name, ?int $categoryId): BranchProduct
    {
        $product = Product::create([
            'business_id' => $this->business->id, 'name' => $name, 'base_selling_price' => 5, 'category_id' => $categoryId,
        ]);

        return BranchProduct::create([
            'branch_id' => $this->branch->id, 'product_id' => $product->id, 'selling_price' => 5, 'is_available' => true,
        ]);
    }

    private function purchase(BranchProduct $item, array $extra = [])
    {
        return $this->postJson('/api/inventory/transactions', [
            'branch_id' => $this->branch->id, 'product_id' => $item->product_id, 'type' => 'purchase', 'quantity' => 5, ...$extra,
        ]);
    }

    private function grnWith(BranchProduct $item, array $extra = [], array $header = []): int
    {
        $id = $this->postJson('/api/goods-received-notes', [
            'branch_id' => $this->branch->id, 'supplier_id' => $this->supplier->id, ...$header,
        ])->assertCreated()->json('grn.id');
        $this->postJson("/api/goods-received-notes/{$id}/lines", [
            'product_id' => $item->product_id, 'branch_product_id' => $item->id,
            'quantity_received' => 5, 'quantity_accepted' => 5, ...$extra,
        ])->assertSuccessful();

        return $id;
    }

    public function test_a_new_category_does_not_require_dates_unless_told_to(): void
    {
        $this->postJson('/api/categories', ['name' => 'Soap'])
            ->assertCreated()->assertJsonPath('data.requires_production_date', false)
            ->assertJsonPath('data.requires_expiry_date', false);
        $this->postJson('/api/categories', ['name' => 'Dairy', 'requires_expiry_date' => true])
            ->assertCreated()->assertJsonPath('data.requires_production_date', false)
            ->assertJsonPath('data.requires_expiry_date', true);
    }

    public function test_subcategories_follow_the_date_rule_of_their_parent(): void
    {
        $food = $this->category('Food', true);
        $dairy = $this->category('Dairy', false, $food);
        $milk = $this->category('Milk', false, $dairy);
        $this->assertTrue(ProductCategory::find($milk)->requires_expiry_date);

        // An update that does not mention the rule leaves it alone
        $this->putJson("/api/categories/{$food}", ['name' => 'All food'])
            ->assertOk()->assertJsonPath('data.requires_expiry_date', true);

        // Each date is switched on its own
        $this->putJson("/api/categories/{$food}", ['requires_production_date' => false])->assertOk();
        $this->assertFalse(ProductCategory::find($milk)->requires_production_date);
        $this->assertTrue(ProductCategory::find($milk)->requires_expiry_date);

        $this->putJson("/api/categories/{$food}", ['requires_expiry_date' => false])->assertOk();
        $this->assertFalse(ProductCategory::find($milk)->requires_expiry_date);

        // Moving a category under another takes that one's rule
        $frozen = $this->category('Frozen', true);
        $this->putJson("/api/categories/{$dairy}", ['parent_id' => $frozen])->assertOk();
        $this->assertTrue(ProductCategory::find($milk)->requires_expiry_date);
    }

    public function test_purchase_needs_both_dates_only_when_the_category_does(): void
    {
        $milk = $this->product('Milk', $this->category('Dairy', true));
        $soap = $this->product('Soap', $this->category('Household'));
        $loose = $this->product('Loose item', null);

        $this->purchase($milk)->assertStatus(422)->assertJsonValidationErrors(['manufacturing_date', 'expiry_date']);
        $this->purchase($milk, ['expiry_date' => '2030-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors(['manufacturing_date']);
        $this->purchase($milk, ['manufacturing_date' => '2029-01-01', 'expiry_date' => '2030-01-01'])->assertCreated();

        $this->purchase($soap)->assertCreated();
        $this->purchase($loose)->assertCreated();
        // Still allowed for products that do not need them, together or alone
        $this->purchase($soap, ['expiry_date' => '2030-01-01'])->assertCreated();
    }

    public function test_a_category_can_need_only_one_of_the_dates(): void
    {
        $bread = $this->product('Bread', $this->category('Bakery', false, null, true));
        $this->purchase($bread)->assertStatus(422)
            ->assertJsonValidationErrors(['expiry_date'])->assertJsonMissingValidationErrors(['manufacturing_date']);
        $this->purchase($bread, ['expiry_date' => '2030-01-01'])->assertCreated();
        $grn = $this->grnWith($bread);
        $this->postJson("/api/goods-received-notes/{$grn}/submit")
            ->assertStatus(422)->assertJsonPath('message', 'Some dates are missing. Add them for: Bread (expiry date)');

        $paint = $this->product('Paint', $this->category('Paints', true, null, false));
        $this->purchase($paint, ['expiry_date' => '2030-01-01'])->assertStatus(422)
            ->assertJsonValidationErrors(['manufacturing_date'])->assertJsonMissingValidationErrors(['expiry_date']);
        $this->purchase($paint, ['manufacturing_date' => '2026-01-01'])->assertCreated();
    }

    public function test_categories_that_needed_both_dates_still_do_after_the_split(): void
    {
        $dairy = $this->category('Dairy', true);
        $soap = $this->category('Soap');
        $migration = require database_path('migrations/2026_12_22_170000_split_requires_batch_dates_on_product_categories_table.php');

        $migration->down();
        $this->assertEquals([1, 0], DB::table('product_categories')->orderBy('id')->pluck('requires_batch_dates')->all());
        $migration->up();

        $this->assertTrue(ProductCategory::find($dairy)->requires_production_date);
        $this->assertTrue(ProductCategory::find($dairy)->requires_expiry_date);
        $this->assertFalse(ProductCategory::find($soap)->requires_expiry_date);
    }

    public function test_only_received_stock_needs_dates(): void
    {
        $milk = $this->product('Milk', $this->category('Dairy', true));
        $adjust = ['branch_id' => $this->branch->id, 'product_id' => $milk->product_id, 'type' => 'adjustment'];

        $this->postJson('/api/inventory/transactions', [...$adjust, 'quantity' => 5])->assertCreated();
        $this->postJson('/api/inventory/transactions', [...$adjust, 'quantity' => -2])->assertCreated();
    }

    public function test_grn_cannot_be_submitted_without_the_dates_its_products_need(): void
    {
        $dairy = $this->category('Dairy', true);
        $milk = $this->product('Milk', $dairy);
        $grn = $this->grnWith($milk);

        $this->postJson("/api/goods-received-notes/{$grn}/submit")
            ->assertStatus(422)->assertJsonPath('message', 'Some dates are missing. Add them for: Milk (production date and expiry date)');
        $this->assertSame('draft', GoodsReceivedNote::find($grn)->status);

        // Turning the rule off for the category lifts it at once
        $this->putJson("/api/categories/{$dairy}", ['requires_production_date' => false, 'requires_expiry_date' => false])->assertOk();
        $this->postJson("/api/goods-received-notes/{$grn}/submit")->assertOk();
    }

    public function test_received_dates_are_kept_when_older_stock_is_still_there(): void
    {
        $milk = $this->product('Milk', $this->category('Dairy', true));
        $this->purchase($milk, ['manufacturing_date' => '2029-01-01', 'expiry_date' => '2030-01-01'])->assertCreated();

        $dates = ['manufacturing_date' => '2029-06-01', 'expiry_date' => '2030-06-01'];
        foreach ([1, 2] as $time) {
            $grn = $this->grnWith($milk, $dates);
            $this->postJson("/api/goods-received-notes/{$grn}/submit")->assertOk();
            $this->postJson("/api/goods-received-notes/{$grn}/approve")->assertOk();
        }

        $batches = ProductBatch::where('product_id', $milk->product_id)->orderBy('expiry_date')->get();
        $this->assertCount(2, $batches);
        $this->assertSame(['2030-01-01', '2030-06-01'], $batches->map(fn ($b) => $b->expiry_date->format('Y-m-d'))->all());
        $this->assertEquals([5, 10], $batches->map(fn ($b) => (float) $b->current_quantity)->all());
    }

    public function test_goods_received_offline_still_sync_without_dates(): void
    {
        $milk = $this->product('Milk', $this->category('Dairy', true));

        // The cashier app uploads through the normal endpoints
        $grn = $this->grnWith($milk, [], ['client_uuid' => '11111111-1111-4111-8111-111111111111']);
        $this->postJson("/api/goods-received-notes/{$grn}/submit")->assertOk();
        $this->assertSame('pending_approval', GoodsReceivedNote::sole()->status);
    }

    public function test_the_rule_is_sent_with_products(): void
    {
        $milk = $this->product('Milk', $this->category('Dairy', true));
        $this->getJson('/api/products')->assertOk()->assertJsonPath('data.0.requires_expiry_date', true);
        $this->getJson("/api/branch-products?branch_id={$this->branch->id}")
            ->assertOk()->assertJsonPath('data.0.product.requires_expiry_date', true);
        $this->getJson("/api/inventory/stock-summary?branch_id={$this->branch->id}")
            ->assertOk()->assertJsonPath('data.0.requires_expiry_date', true);

        $po = PurchaseOrder::create([
            'business_id' => $this->business->id, 'branch_id' => $this->branch->id,
            'supplier_id' => $this->supplier->id, 'po_number' => 'PO-1', 'status' => 'sent',
        ]);
        PurchaseOrderLine::create([
            'purchase_order_id' => $po->id, 'product_id' => $milk->product_id,
            'branch_product_id' => $milk->id, 'quantity_ordered' => 5,
        ]);
        $this->getJson("/api/purchase-orders/{$po->id}/receivable")
            ->assertOk()->assertJsonPath('lines.0.requires_expiry_date', true);
    }
}
