<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\Customer;
use App\Models\DeviceRegistration;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalesShift;
use App\Models\StockTransferRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AnalyticsRollupService;
use App\Services\GoodsReceivingService;
use App\Support\SalesProfit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Profit takes the cost from the inventory records: what the stock sold on each line was bought
 * for, saved on the line when it is sold.
 */
class ProfitFromStockCostTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $business;

    private Branch $branch;

    private PaymentMethod $cash;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->business = Business::create(['name' => 'Shop', 'owner_id' => $this->owner->id]);
        $this->branch = Branch::create([
            'name' => 'Main', 'code' => 'MAIN', 'business_id' => $this->business->id, 'address' => 'x',
        ]);
        $this->owner->businesses()->attach($this->business->id, ['is_active' => true]);
        $this->givePin($this->owner, $this->business, '111111');

        $permissions = [
            'create sales', 'view sales', 'manage sales', 'view analytics', 'view financial reports',
            'view all shifts', 'manage inventory', 'view inventory', 'sync data', 'override price',
        ];
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api']);
        }
        setPermissionsTeamId($this->business->id);
        $role = Role::create(['name' => 'Owner', 'guard_name' => 'api', 'business_id' => $this->business->id]);
        $role->givePermissionTo($permissions);
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id, 'model_type' => User::class,
            'model_id' => $this->owner->id, 'business_id' => $this->business->id,
        ]);

        $this->cash = PaymentMethod::create([
            'business_id' => $this->business->id, 'name' => 'Cash', 'type' => 'cash', 'is_active' => true,
        ]);
        SalesShift::create([
            'shift_number' => 'SHIFT-1', 'business_id' => $this->business->id, 'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id, 'device_id' => 'device-1', 'start_time' => now()->subHour(),
            'opening_balance' => 0, 'status' => 'open',
        ]);

        $this->rice = $this->product('Rice', 1000);
    }

    /** A product added without a cost price: its branch cost is saved as 0. */
    private function product(string $name, float $price): Product
    {
        $product = Product::create([
            'business_id' => $this->business->id, 'name' => $name, 'sku' => strtoupper($name),
            'base_selling_price' => $price, 'is_active' => true,
        ]);
        BranchProduct::create([
            'branch_id' => $this->branch->id, 'product_id' => $product->id, 'stock_quantity' => 0,
            'shelf_quantity' => 0, 'store_quantity' => 0, 'cost_price' => 0, 'selling_price' => $price,
        ]);

        return $product;
    }

    private function headers(): array
    {
        return ['X-Business-Id' => $this->business->id];
    }

    private function purchase(Product $product, float $quantity, ?float $unitCost, array $extra = []): void
    {
        $this->actingAs($this->owner)->postJson('/api/inventory/transactions', array_filter([
            'branch_id' => $this->branch->id, 'product_id' => $product->id, 'type' => 'purchase',
            'quantity' => $quantity, 'location' => 'shelf', 'unit_cost' => $unitCost, ...$extra,
        ], fn ($v) => $v !== null), $this->headers())->assertCreated();
    }

    private function sell(Product $product, float $quantity, float $pay, array $extra = [], array $item = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/sales', [
            'branch_id' => $this->branch->id,
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, ...$item]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => $pay]],
            ...$extra,
        ], $this->headers())->assertCreated();
    }

    private function lineCost(int $saleId): ?float
    {
        $cost = SaleItem::where('sale_id', $saleId)->value('cost_total');

        return $cost === null ? null : (float) $cost;
    }

    /** Profit on every screen that shows it, which must all agree. */
    private function assertProfitEverywhere(float $profit): void
    {
        $this->actingAs($this->owner);
        $today = now()->format('Y-m-d');
        $range = "start_date={$today}&end_date={$today}";
        $get = fn (string $url) => $this->getJson($url, $this->headers())->assertOk();
        $shiftId = SalesShift::value('id');

        $figures = [
            'dashboard' => $get('/api/dashboard/summary')->json('analytics.current.profit'),
            'analytics' => $get("/api/analytics/organization?period=custom&{$range}")->json('current.profit'),
            'branches' => $get("/api/analytics/organization?period=custom&{$range}")->json('branch_contributions.0.profit'),
            'branch' => $get("/api/analytics/branches?branch_id={$this->branch->id}&period=custom&{$range}")->json('branches.0.current.profit'),
            'products' => $get("/api/analytics/products?period=custom&{$range}")->json('summary.total_profit'),
            'profit and loss' => $get("/api/analytics/profit-loss?period=custom&{$range}")->json('profit.gross_profit'),
            'sections' => $get("/api/analytics/sections?{$range}")->json('sections.0.profit'),
            'shift' => SalesProfit::total(fn ($sales) => $sales->where('sales.shift_id', $shiftId))['profit'],
        ];
        foreach ($figures as $screen => $figure) {
            $this->assertNotNull($figure, $screen);
            $this->assertEqualsWithDelta($profit, (float) $figure, 0.01, $screen);
        }
    }

    public function test_cost_of_a_recorded_purchase_is_taken_off_profit_everywhere(): void
    {
        $this->purchase($this->rice, 10, 600);
        $saleId = $this->sell($this->rice, 2, 2000)->json('sale.id');

        $this->assertSame(1200.0, $this->lineCost($saleId));
        $this->assertProfitEverywhere(800);
        $this->assertEquals(600, (float) BranchProduct::where('product_id', $this->rice->id)->value('cost_price'));
    }

    public function test_a_sale_across_batches_costs_what_each_batch_cost(): void
    {
        $this->purchase($this->rice, 3, 500);
        $this->purchase($this->rice, 10, 700);

        $saleId = $this->sell($this->rice, 5, 5000)->json('sale.id');

        $this->assertSame(3 * 500.0 + 2 * 700.0, $this->lineCost($saleId));
        $this->assertProfitEverywhere(5000 - 2900);
    }

    public function test_later_purchases_do_not_change_the_profit_of_earlier_sales(): void
    {
        $this->purchase($this->rice, 10, 600);
        $this->sell($this->rice, 2, 2000);
        $this->purchase($this->rice, 10, 900);

        $this->assertProfitEverywhere(800);
    }

    public function test_discounts_lower_profit_the_same_on_every_screen(): void
    {
        $this->purchase($this->rice, 10, 600);
        $this->sell($this->rice, 2, 1700, ['discount_amount' => 100], ['discount_percentage' => 10]);

        $this->assertProfitEverywhere(1700 - 1200);
    }

    public function test_stock_without_a_cost_is_reported_and_picks_up_a_cost_entered_later(): void
    {
        $this->purchase($this->rice, 10, null);
        $saleId = $this->sell($this->rice, 1, 1000)->json('sale.id');

        $this->assertNull($this->lineCost($saleId));
        $this->assertSame(1, $this->getJson('/api/dashboard/summary', $this->headers())->json('analytics.current.items_without_cost'));
        $products = $this->getJson('/api/analytics/products?period=today', $this->headers());
        $this->assertTrue($products->json('top_products.0.cost_missing'));
        $this->assertSame(1, $products->json('summary.items_without_cost'));
        $this->assertSame(1, $products->json('stock_valuation.items_without_cost'));

        BranchProduct::where('product_id', $this->rice->id)->update(['cost_price' => 650]);
        $this->assertEquals(350, SalesProfit::total(fn ($sales) => $sales)['profit']);
        $this->assertSame(0, SalesProfit::total(fn ($sales) => $sales)['items_without_cost']);
    }

    public function test_a_return_takes_off_the_cost_its_sale_counted(): void
    {
        $this->purchase($this->rice, 2, 500);
        $saleId = $this->sell($this->rice, 2, 2000)->json('sale.id');
        $this->purchase($this->rice, 5, 900);

        $this->actingAs($this->owner)->postJson('/api/returns', [
            'sale_id' => $saleId,
            'items' => [['sale_item_id' => SaleItem::where('sale_id', $saleId)->value('id'), 'quantity' => 1, 'condition' => 'good']],
            'payment_method_id' => $this->cash->id, 'reason' => 'Not needed', 'manager_pin' => '111111',
        ], $this->headers())->assertCreated();

        $this->assertProfitEverywhere(500);
    }

    public function test_a_deposit_gets_its_cost_when_the_stock_leaves(): void
    {
        $this->business->update(['settings' => ['deposit_stock_mode' => 'deduct_on_complete']]);
        $this->purchase($this->rice, 5, 600);
        $customer = Customer::create(['business_id' => $this->business->id, 'customer_code' => 'C1', 'name' => 'Amina']);
        $saleId = $this->sell($this->rice, 1, 400, ['sale_type' => 'deposit', 'customer_id' => $customer->id])->json('sale.id');
        $this->assertNull($this->lineCost($saleId));

        $this->actingAs($this->owner)->postJson("/api/sales/{$saleId}/complete-deposit", [
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 600]],
        ], $this->headers())->assertOk();

        $this->assertSame(600.0, $this->lineCost($saleId));
        $this->assertProfitEverywhere(400);
    }

    public function test_sales_uploaded_from_an_offline_till_get_their_stock_cost(): void
    {
        $this->purchase($this->rice, 1, 600);
        $device = DeviceRegistration::create([
            'device_id' => 'device-1', 'business_id' => $this->business->id, 'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id, 'device_name' => 'Till', 'device_type' => 'desktop', 'os' => 'macOS', 'app_version' => '1.0.0', 'status' => 'active',
        ]);

        // Two were sold but the records only hold one: the other counts at the last purchase cost
        $this->actingAs($this->owner)->postJson('/api/sync/push', [
            'session_id' => (string) Str::uuid(),
            'changes' => ['sales' => [[
                'client_uuid' => (string) Str::uuid(), 'sale_number' => 'OFF-1', 'branch_id' => $this->branch->id,
                'shift_id' => SalesShift::value('id'), 'sale_type' => 'pos', 'sale_date' => now()->toIso8601String(),
                'items' => [['client_uuid' => (string) Str::uuid(), 'product_id' => $this->rice->id, 'quantity' => 2, 'unit_price' => 1000]],
                'payments' => [['client_uuid' => (string) Str::uuid(), 'payment_method_id' => $this->cash->id, 'amount' => 2000]],
            ]]],
        ], [...$this->headers(), 'X-Device-Id' => $device->device_id])->assertOk()->assertJsonPath('results.sales.accepted', 1);

        $this->assertSame(1200.0, $this->lineCost(Sale::where('sale_number', 'OFF-1')->value('id')));
    }

    public function test_goods_received_at_a_new_cost_keep_their_own_batch(): void
    {
        $this->purchase($this->rice, 1, 500);

        $supplier = Supplier::create(['uuid' => Str::uuid(), 'business_id' => $this->business->id, 'code' => 'S', 'name' => 'S', 'is_active' => true]);
        $receiving = app(GoodsReceivingService::class);
        $grn = $receiving->createDraft([
            'business_id' => $this->business->id, 'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
            'client_uuid' => (string) Str::uuid(), 'received_by' => $this->owner->id,
        ]);
        $receiving->addOrUpdateLine($grn, [
            'product_id' => $this->rice->id, 'branch_product_id' => BranchProduct::where('product_id', $this->rice->id)->value('id'),
            'quantity_received' => 5, 'quantity_accepted' => 5, 'unit_cost' => 800, 'storage_location' => 'shelf',
        ]);
        $receiving->submit($grn, $this->owner->id);
        $receiving->approveAndPost($grn->fresh(), User::factory()->create()->id);

        $this->assertEquals([500, 800], ProductBatch::orderBy('unit_cost')->pluck('unit_cost')->map(fn ($c) => (float) $c)->all());
        $saleId = $this->sell($this->rice, 2, 2000)->json('sale.id');
        $this->assertSame(1300.0, $this->lineCost($saleId));
    }

    public function test_transferred_stock_keeps_its_cost_at_the_receiving_branch(): void
    {
        $this->purchase($this->rice, 10, 600);
        $second = Branch::create(['name' => 'Second', 'code' => 'SEC', 'business_id' => $this->business->id]);
        $request = StockTransferRequest::create([
            'business_id' => $this->business->id, 'branch_id' => $this->branch->id, 'direction' => 'out',
            'branch_from_id' => $this->branch->id, 'branch_to_id' => $second->id,
            'branch_product_id' => BranchProduct::where('product_id', $this->rice->id)->value('id'),
            'quantity_requested' => 4, 'status' => 'pending', 'priority' => 'normal', 'version' => 1,
            'requested_by' => $this->owner->id, 'requested_at' => now(),
        ]);
        $request->approve($this->owner);
        StockTransferRequest::where('direction', 'in')->firstOrFail()->acceptInRequest($this->owner);

        $this->assertEquals(600, (float) ProductBatch::where('branch_id', $second->id)->value('unit_cost'));
    }

    public function test_stock_on_hand_is_valued_at_what_it_was_bought_for(): void
    {
        $this->purchase($this->rice, 1, 500);
        $this->purchase($this->rice, 3, 700);

        $valuation = $this->actingAs($this->owner)
            ->getJson('/api/analytics/products?period=today', $this->headers())->assertOk()->json('stock_valuation');

        $this->assertEquals(2600, (float) $valuation['total_stock_cost']);
        $this->assertEquals(1400, (float) $valuation['total_stock_profit']);
        $this->assertEquals(1400, (float) $valuation['by_branch'][0]['total_stock_profit']);
    }

    public function test_the_cost_is_not_sent_with_sales(): void
    {
        $this->purchase($this->rice, 10, 600);
        $response = $this->sell($this->rice, 1, 1000);

        $this->assertArrayNotHasKey('cost_total', $response->json('sale.items.0'));
        $this->assertArrayNotHasKey('cost_total', $this->getJson('/api/sales/'.$response->json('sale.id'), $this->headers())->json('items.0'));
    }

    public function test_past_sales_are_only_filled_in_when_asked(): void
    {
        $this->purchase($this->rice, 3, 500);
        $this->purchase($this->rice, 10, 700);
        $saleId = $this->sell($this->rice, 5, 5000)->json('sale.id');
        $sold = SaleItem::where('sale_id', $saleId)->first();

        // As it was before costs were saved: nothing on the line, 0 on the movement and the product
        SaleItem::query()->update(['cost_total' => null]);
        DB::table('inventory_transactions')->where('type', 'sale')->update(['unit_cost' => 0, 'total_cost' => null]);
        BranchProduct::query()->update(['cost_price' => 0]);
        $return = Sale::create([
            'sale_number' => 'RET-1', 'business_id' => $this->business->id, 'branch_id' => $this->branch->id,
            'user_id' => $this->owner->id, 'shift_id' => SalesShift::value('id'), 'sale_date' => now(),
            'subtotal' => -1000, 'total_amount' => -1000, 'status' => 'completed', 'payment_status' => 'paid', 'sale_type' => 'return',
        ]);
        $return->items()->create([
            'product_id' => $this->rice->id, 'product_name' => 'Rice', 'quantity' => -1, 'unit_price' => 1000,
            'subtotal' => -1000, 'total' => -1000, 'metadata' => ['returned_sale_item_id' => $sold->id],
        ]);
        $this->assertProfitEverywhere(4000);

        $this->artisan('sales:fill-costs')->assertSuccessful();
        $this->assertNull($this->lineCost($saleId));
        $this->assertProfitEverywhere(4000);

        $this->artisan('sales:fill-costs', ['--apply' => true])->assertSuccessful();
        $this->assertSame(2900.0, $this->lineCost($saleId));
        $this->assertSame(-580.0, $this->lineCost($return->id));
        $this->assertProfitEverywhere(4000 - 2320);
        $this->assertEquals(700, (float) BranchProduct::where('product_id', $this->rice->id)->value('cost_price'));
        $this->assertEquals(5000, (float) Sale::find($saleId)->total_amount);
    }

    public function test_daily_summaries_use_the_same_cost(): void
    {
        $this->purchase($this->rice, 10, 600);
        $this->sell($this->rice, 2, 2000);
        app(AnalyticsRollupService::class)->rollupDateRange(now()->subDay(), now()->addDay(), $this->business->id);

        $this->assertEquals(800, (float) DB::table('analytics_daily_summaries')->sum('profit'));
    }
}
