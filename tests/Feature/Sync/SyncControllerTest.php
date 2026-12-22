<?php

namespace Tests\Feature\Sync;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductPriceChange;
use App\Models\Business;
use App\Models\Customer;
use App\Models\DeviceRegistration;
use App\Models\InventoryTransaction;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Models\QuickSale;
use App\Models\Sale;
use App\Models\SalesShift;
use App\Models\SyncSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Tests\Traits\SeedsPermissions;

class SyncControllerTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPermissions;

    protected User $user;

    protected Business $business;

    protected Branch $branch;

    protected string $deviceId;

    protected function setUp(): void
    {
        parent::setUp();

        // Create user first
        $this->user = User::factory()->create();

        // Create business with user as owner
        $this->business = Business::factory()->create([
            'owner_id' => $this->user->id,
        ]);
        $this->branch = Branch::factory()->create([
            'business_id' => $this->business->id,
            'is_main' => true,
        ]);

        $this->user->businesses()->attach($this->business->id, [
            'is_active' => true,
        ]);

        $this->seedSyncPermissions();
        setPermissionsTeamId($this->business->id);
        $this->user->givePermissionTo('sync data');

        $this->deviceId = 'TEST-DEVICE-'.Str::random(8);

        // Authenticate user
        Sanctum::actingAs($this->user);
    }

    /** @test */
    public function it_can_register_a_new_device()
    {
        $response = $this->postJson('/api/sync/register-device', [
            'device_id' => $this->deviceId,
            'device_name' => 'Test POS Terminal',
            'device_type' => 'desktop',
            'os' => 'Windows 11',
            'app_version' => '1.0.0',
            'branch_id' => $this->branch->id,
            'business_id' => $this->business->id,
            'capabilities' => [
                'offline_mode' => true,
                'auto_sync' => true,
                'max_offline_days' => 30,
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'device' => [
                    'id',
                    'device_id',
                    'business_id',
                    'branch_id',
                    'status',
                    'created_at',
                ],
                'sync_token',
            ]);

        $this->assertDatabaseHas('device_registrations', [
            'device_id' => $this->deviceId,
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'status' => 'active',
        ]);
    }

    /** @test */
    public function it_prevents_duplicate_device_registration()
    {
        DeviceRegistration::create([
            'device_id' => $this->deviceId,
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'device_name' => 'Existing Device',
            'device_type' => 'desktop',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/sync/register-device', [
            'device_id' => $this->deviceId,
            'device_name' => 'Test POS Terminal',
            'device_type' => 'desktop',
            'os' => 'Windows 11',
            'app_version' => '1.0.0',
            'branch_id' => $this->branch->id,
            'business_id' => $this->business->id,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['device_id']);
    }

    /** @test */
    public function it_can_bootstrap_initial_data()
    {
        $this->createTestData();
        $device = $this->registerDevice();

        $response = $this->postJson('/api/sync/bootstrap', [
            'branch_id' => $this->branch->id,
            'entities' => ['products', 'categories', 'payment_methods', 'customers'],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'session_id',
                'server_timestamp',
                'business_settings' => [
                    'allow_decimal_quantities',
                ],
                'data' => [
                    'products',
                    'categories',
                    'payment_methods',
                    'customers',
                ],
                'metadata' => [
                    'total_records',
                    'checksum',
                ],
            ]);

        $data = $response->json('data');
        $this->assertNotEmpty($data['products']);
        $this->assertNotEmpty($data['categories']);
        $this->assertNotEmpty($data['payment_methods']);
        $this->assertFalse($response->json('business_settings.allow_decimal_quantities'));

        $firstProduct = $data['products'][0];
        $this->assertIsInt($firstProduct['stock_quantity']);
        $this->assertIsInt($firstProduct['shelf_quantity']);
        $this->assertIsInt($firstProduct['store_quantity']);
    }

    /** @test */
    public function it_can_pull_changes_since_last_sync()
    {
        $device = $this->registerDevice();
        $this->createTestData();

        // Branch product must exist before last_sync_at to appear in "updated" (created_at <= since, updated_at > since)
        $branchProduct = BranchProduct::where('branch_id', $this->branch->id)->first();
        $this->assertNotNull($branchProduct);
        DB::table('branch_products')->where('id', $branchProduct->id)->update([
            'created_at' => now()->subHours(2),
        ]);
        $branchProduct->refresh();
        $branchProduct->update([
            'selling_price' => 199.99,
        ]);

        $response = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subHour()->toIso8601String(),
            'entities' => ['products'],
            'limit' => 100,
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'session_id',
                'server_timestamp',
                'changes' => [
                    'products' => [
                        'created',
                        'updated',
                        'deleted',
                    ],
                ],
                'has_more',
            ]);

        $updated = $response->json('changes.products.updated');
        $created = $response->json('changes.products.created');
        $productId = $branchProduct->product_id;
        $productInUpdated = collect($updated)->contains('product_id', $productId);
        $productInCreated = collect($created)->contains('product_id', $productId);
        $this->assertTrue($productInUpdated || $productInCreated, 'Branch product should appear in pull changes (created or updated)');
        $this->assertFalse($response->json('has_more'));
    }

    /** @test */
    public function it_pages_product_pulls_instead_of_dropping_the_rest(): void
    {
        $device = $this->registerDevice();
        $this->createTestData();

        $first = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subYear()->toIso8601String(),
            'entities' => ['products'],
            'limit' => 2,
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $first->assertOk();
        $this->assertTrue($first->json('has_more'));
        $cursor = $first->json('next_cursor');
        $this->assertNotNull($cursor);

        $firstIds = collect($first->json('changes.products.created'))
            ->merge($first->json('changes.products.updated'))
            ->pluck('product_id');
        $this->assertCount(2, $firstIds);

        $second = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subYear()->toIso8601String(),
            'entities' => ['products'],
            'limit' => 2,
            'cursor' => $cursor,
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $second->assertOk();
        $secondIds = collect($second->json('changes.products.created'))
            ->merge($second->json('changes.products.updated'))
            ->pluck('product_id');
        $this->assertCount(2, $secondIds);
        $this->assertEmpty($firstIds->intersect($secondIds));
    }

    /** @test */
    public function it_pulls_a_change_saved_just_before_the_last_sync_time(): void
    {
        // A stock change saved inside a transaction that was still open when
        // the previous pull ran has an updated_at a little before that pull's
        // timestamp. It must still reach the till on the next pull.
        $device = $this->registerDevice();
        $this->createTestData();

        $branchProduct = BranchProduct::where('branch_id', $this->branch->id)->first();
        $this->ageCatalog();
        DB::table('branch_products')->where('id', $branchProduct->id)->update([
            'shelf_quantity' => 42,
            'updated_at' => now()->subSeconds(20),
        ]);

        $response = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->toIso8601String(),
            'entities' => ['products'],
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertOk();
        $rows = collect($response->json('changes.products.updated'))
            ->merge($response->json('changes.products.created'));
        $this->assertSame([$branchProduct->product_id], $rows->pluck('product_id')->all());
    }

    /** @test */
    public function it_pulls_items_whose_category_was_renamed(): void
    {
        $device = $this->registerDevice();
        $this->createTestData();

        $branchProduct = BranchProduct::where('branch_id', $this->branch->id)->first();
        $category = ProductCategory::where('business_id', $this->business->id)->first();
        $this->ageCatalog();
        DB::table('products')->update(['category_id' => null]);
        DB::table('products')->where('id', $branchProduct->product_id)->update([
            'category_id' => $category->id,
        ]);
        DB::table('product_categories')->where('id', $category->id)->update([
            'name' => 'Drinks',
            'updated_at' => now(),
        ]);

        $rows = $this->pullProductsSince(now()->subHour(), $device);

        $this->assertSame([$branchProduct->product_id], $rows['changed']->pluck('product_id')->all());
        $this->assertSame('Drinks', $rows['changed']->first()['category']['name']);
    }

    /** @test */
    public function it_tells_tills_about_deleted_items_but_not_restored_ones(): void
    {
        $device = $this->registerDevice();
        $this->createTestData();

        [$removedFromBranch, $productDeleted, $restored] = BranchProduct::where('branch_id', $this->branch->id)
            ->orderBy('id')->take(3)->get()->all();
        $this->ageCatalog();

        $removedFromBranch->delete();
        Product::find($productDeleted->product_id)->delete();
        $restored->delete();
        $restored->restore();

        $rows = $this->pullProductsSince(now()->subHour(), $device);

        $this->assertEqualsCanonicalizing(
            [$removedFromBranch->product_id, $productDeleted->product_id],
            $rows['deleted']->pluck('product_id')->all()
        );
        $this->assertContains($restored->product_id, $rows['changed']->pluck('product_id')->all());

        // Old removals are not sent again
        $later = $this->pullProductsSince(now()->addHour(), $device);
        $this->assertEmpty($later['deleted']);
    }

    /** @test */
    public function pulled_items_carry_the_promotion_price(): void
    {
        $device = $this->registerDevice();
        $this->createTestData();

        $branchProduct = BranchProduct::where('branch_id', $this->branch->id)->first();
        $this->ageCatalog();
        $branchProduct->update(['discount_type' => 'percentage', 'discount_amount' => 20]);

        $rows = $this->pullProductsSince(now()->subHour(), $device);

        $row = $rows['changed']->firstWhere('product_id', $branchProduct->product_id);
        $this->assertEquals(40, $row['pricing']['final_price']);
        $this->assertEquals(50, $row['pricing']['selling_price']);
    }

    /** @test */
    public function paged_pulls_return_the_time_the_first_page_started(): void
    {
        $device = $this->registerDevice();
        $this->createTestData();

        $start = now()->startOfSecond();
        Carbon::setTestNow($start);
        $first = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subYear()->toIso8601String(),
            'entities' => ['products'],
            'limit' => 2,
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);
        $first->assertOk();
        $this->assertTrue($first->json('has_more'));

        // Later pages run minutes after the first one started
        $page = $first;
        Carbon::setTestNow($start->copy()->addMinutes(5));
        while ($page->json('has_more')) {
            $page = $this->postJson('/api/sync/pull', [
                'last_sync_at' => $start->copy()->subYear()->toIso8601String(),
                'entities' => ['products'],
                'limit' => 2,
                'cursor' => $page->json('next_cursor'),
                'branch_id' => $this->branch->id,
            ], [
                'X-Business-Id' => $this->business->id,
                'X-Device-Id' => $device->device_id,
            ]);
            $page->assertOk();
        }
        Carbon::setTestNow();

        $this->assertSame($start->toIso8601String(), $page->json('server_timestamp'));
    }

    /** @test */
    public function it_pulls_a_product_when_only_the_barcode_changed(): void
    {
        $device = $this->registerDevice();
        $this->createTestData();

        $branchProduct = BranchProduct::where('branch_id', $this->branch->id)->first();
        $this->assertNotNull($branchProduct);

        DB::table('branch_products')->where('id', $branchProduct->id)->update([
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
        DB::table('products')->where('id', $branchProduct->product_id)->update([
            'barcode' => '5901234123457',
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subDay()->toIso8601String(),
            'entities' => ['products'],
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertOk();
        $rows = collect($response->json('changes.products.updated'))
            ->merge($response->json('changes.products.created'));
        $match = $rows->firstWhere('product_id', $branchProduct->product_id);
        $this->assertNotNull($match);
        $this->assertSame('5901234123457', $match['barcode']);
    }

    /** @test */
    public function an_offline_sale_uploaded_after_a_price_change_keeps_the_till_price(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id]);
        $paymentMethod = PaymentMethod::factory()->create(['business_id' => $this->business->id]);

        // Item added yesterday at 50; the price went up to 60 an hour ago
        Carbon::setTestNow(now()->subDay());
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'cost_price' => 25.00,
            'selling_price' => 50.00,
        ]);
        Carbon::setTestNow(now()->addDay()->subHour());
        $branchProduct->update(['selling_price' => 60.00]);
        Carbon::setTestNow();

        $push = function (float $tillPrice, string $soldAt) use ($device, $shift, $product, $paymentMethod) {
            $saleNumber = 'SALE-OFFLINE-'.Str::random(6);
            $this->postJson('/api/sync/push', [
                'session_id' => Str::uuid()->toString(),
                'changes' => ['sales' => [[
                    'client_uuid' => Str::uuid()->toString(),
                    'sale_number' => $saleNumber,
                    'branch_id' => $this->branch->id,
                    'shift_id' => $shift->id,
                    'sale_type' => 'pos',
                    'sale_date' => $soldAt,
                    'status' => 'completed',
                    'version' => 1,
                    'items' => [[
                        'client_uuid' => Str::uuid()->toString(),
                        'product_id' => $product->id,
                        'quantity' => 2,
                        'unit_price' => $tillPrice,
                    ]],
                    'payments' => [[
                        'client_uuid' => Str::uuid()->toString(),
                        'payment_method_id' => $paymentMethod->id,
                        'amount' => $tillPrice * 2,
                        'payment_date' => $soldAt,
                    ]],
                ]]],
            ], [
                'X-Business-Id' => $this->business->id,
                'X-Device-Id' => $device->device_id,
            ])->assertOk();

            return Sale::where('sale_number', $saleNumber)->firstOrFail()->items()->first();
        };

        // Sold offline 2 hours ago at the old price: recorded at what the customer paid
        $offline = $push(50.00, now()->subHours(2)->toIso8601String());
        $this->assertEquals(50, (float) $offline->unit_price);
        $this->assertTrue($offline->metadata['priced_at_sale_time'] ?? false);

        // A price the item never had falls back to today's price
        $unknown = $push(41.00, now()->subHours(2)->toIso8601String());
        $this->assertEquals(60, (float) $unknown->unit_price);
        $this->assertArrayNotHasKey('priced_at_sale_time', $unknown->metadata ?? []);

        // An old price from long before the sale is not accepted either
        BranchProductPriceChange::where('branch_product_id', $branchProduct->id)
            ->where('price', 50)
            ->update(['effective_from' => now()->subDays(10)]);
        BranchProductPriceChange::where('branch_product_id', $branchProduct->id)
            ->where('price', 60)
            ->update(['effective_from' => now()->subDays(5)]);
        $tooOld = $push(50.00, now()->subMinutes(10)->toIso8601String());
        $this->assertEquals(60, (float) $tooOld->unit_price);
    }

    /** @test */
    public function price_changes_are_recorded_for_items_using_the_product_price(): void
    {
        $product = Product::factory()->create([
            'business_id' => $this->business->id,
            'base_selling_price' => 30,
        ]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'selling_price' => null,
        ]);

        $branchProduct->update(['stock_quantity' => 8]);
        $product->update(['base_selling_price' => 35]);
        $branchProduct->fresh()->update(['discount_type' => 'fixed', 'discount_amount' => 5]);

        $prices = BranchProductPriceChange::where('branch_product_id', $branchProduct->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => [(float) $row->price, (float) $row->full_price])
            ->all();

        $this->assertSame([[30.0, 30.0], [35.0, 35.0], [30.0, 35.0]], $prices);
    }

    /** @test */
    public function it_can_push_offline_sales()
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create([
            'business_id' => $this->business->id,
        ]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'cost_price' => 25.00,
            'selling_price' => 50.00,
        ]);
        $paymentMethod = PaymentMethod::factory()->create([
            'business_id' => $this->business->id,
        ]);

        $clientUuid = Str::uuid()->toString();
        $saleNumber = 'SALE-TEST-'.time();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => $clientUuid,
                        'sale_number' => $saleNumber,
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'sale_type' => 'pos',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 100.00,
                        'tax_amount' => 15.00,
                        'total_amount' => 115.00,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'version' => 1,
                        'origin' => 'offline',
                        'items' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'product_id' => $product->id,
                                'quantity' => 2,
                                'unit_price' => 50.00,
                                'subtotal' => 100.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 115.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'session_id',
                'status',
                'results' => [
                    'sales' => [
                        'accepted',
                        'rejected',
                        'conflicts',
                        'mappings',
                    ],
                ],
                'server_timestamp',
            ]);

        $this->assertEquals(1, $response->json('results.sales.accepted'));
        $this->assertDatabaseHas('sales', [
            'client_uuid' => $clientUuid,
            'sale_number' => $saleNumber,
            'origin' => 'offline',
        ]);

        $this->assertDatabaseHas('inventory_transactions', [
            'reference_number' => $saleNumber,
            'type' => 'sale',
            'quantity' => -2,
        ]);
        $branchProduct->refresh();
        $this->assertEqualsWithDelta(8.0, (float) $branchProduct->stock_quantity, 0.001, 'Stock should be decremented by 2');
    }

    /** @test */
    public function it_deducts_fractional_quantity_on_offline_sale_push()
    {
        $this->enableDecimalQuantities($this->business);
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create([
            'business_id' => $this->business->id,
        ]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 20,
            'shelf_quantity' => 20,
            'cost_price' => 25.00,
            'selling_price' => 50.00,
        ]);
        $paymentMethod = PaymentMethod::factory()->create([
            'business_id' => $this->business->id,
        ]);

        $clientUuid = Str::uuid()->toString();
        $saleNumber = 'SALE-FRAC-'.time();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => $clientUuid,
                        'sale_number' => $saleNumber,
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'sale_type' => 'pos',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 525.00,
                        'tax_amount' => 0,
                        'total_amount' => 525.00,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'version' => 1,
                        'origin' => 'offline',
                        'items' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'product_id' => $product->id,
                                'quantity' => 10.5,
                                'unit_price' => 50.00,
                                'subtotal' => 525.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 525.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('results.sales.accepted'));

        $this->assertDatabaseHas('sale_items', [
            'product_id' => $product->id,
            'quantity' => 10.5,
        ]);

        $this->assertDatabaseHas('inventory_transactions', [
            'reference_number' => $saleNumber,
            'type' => 'sale',
            'quantity' => -10.5,
        ]);

        $branchProduct->refresh();
        $this->assertEqualsWithDelta(9.5, (float) $branchProduct->stock_quantity, 0.001, 'Stock should be decremented by 10.5');
    }

    /** @test */
    public function it_deducts_shelf_stock_when_the_ledger_total_is_behind_the_shelf(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create([
            'business_id' => $this->business->id,
        ]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 2,
            'shelf_quantity' => 10,
            'store_quantity' => 0,
            'cost_price' => 25.00,
            'selling_price' => 50.00,
        ]);
        $paymentMethod = PaymentMethod::factory()->create([
            'business_id' => $this->business->id,
        ]);

        $saleNumber = 'SALE-SHELF-'.time();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => Str::uuid()->toString(),
                        'sale_number' => $saleNumber,
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'sale_type' => 'pos',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 150.00,
                        'tax_amount' => 0,
                        'total_amount' => 150.00,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'version' => 1,
                        'origin' => 'offline',
                        'items' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'product_id' => $product->id,
                                'quantity' => 3,
                                'unit_price' => 50.00,
                                'subtotal' => 150.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 150.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('results.sales.accepted'));

        $branchProduct->refresh();
        $this->assertEqualsWithDelta(7.0, (float) $branchProduct->shelf_quantity, 0.001);
        $this->assertEqualsWithDelta(7.0, (float) $branchProduct->stock_quantity, 0.001);
    }

    /** @test */
    public function it_can_push_offline_deposit_sales_without_deducting_stock_when_configured()
    {
        $this->business->settings = ['deposit_stock_mode' => 'deduct_on_complete'];
        $this->business->save();

        $device = $this->registerDevice();
        $shift = $this->openShift();

        $customer = Customer::factory()->create([
            'business_id' => $this->business->id,
        ]);

        $product = Product::factory()->create([
            'business_id' => $this->business->id,
        ]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'cost_price' => 25.00,
            'selling_price' => 50.00,
        ]);

        $paymentMethod = PaymentMethod::factory()->create([
            'business_id' => $this->business->id,
        ]);

        $clientUuid = Str::uuid()->toString();
        $saleNumber = 'DEP-OFFLINE-'.time();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => $clientUuid,
                        'sale_number' => $saleNumber,
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'customer_id' => $customer->id,
                        'sale_type' => 'deposit',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 100.00,
                        'tax_amount' => 0,
                        'total_amount' => 100.00,
                        'payment_status' => 'unpaid',
                        'origin' => 'offline',
                        'items' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'product_id' => $product->id,
                                'quantity' => 2,
                                'unit_price' => 50.00,
                                'subtotal' => 100.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 20.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);

        $serverSaleId = $response->json("results.sales.mappings.$clientUuid.server_id");
        $this->assertNotEmpty($serverSaleId);

        $this->assertDatabaseHas('sales', [
            'id' => $serverSaleId,
            'sale_number' => $saleNumber,
            'sale_type' => 'deposit',
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('inventory_transactions', [
            'reference_number' => $saleNumber,
            'type' => 'sale',
        ]);

        $branchProduct->refresh();
        $this->assertEquals(10, (int) $branchProduct->stock_quantity, 'Stock should not be decremented for deferred deposit sales');

        $sale = Sale::findOrFail($serverSaleId);
        $this->assertIsArray($sale->metadata);
        $this->assertEquals('deduct_on_complete', $sale->metadata['deposit_stock_mode'] ?? null);
        $sale->refresh();
        $this->assertSame('partial', $sale->payment_status);
        $this->assertEquals(20.0, (float) $sale->paid_amount);
    }

    /** @test */
    public function it_accepts_an_offline_deposit_with_no_item_chosen_yet()
    {
        // Even a business that reserves stock takes an item-less deposit as deduct_on_complete
        $this->business->settings = ['deposit_stock_mode' => 'reserve_on_create'];
        $this->business->save();

        $device = $this->registerDevice();
        $shift = $this->openShift();
        $customer = Customer::factory()->create(['business_id' => $this->business->id]);
        $paymentMethod = PaymentMethod::factory()->create(['business_id' => $this->business->id]);
        $clientUuid = Str::uuid()->toString();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [[
                    'client_uuid' => $clientUuid,
                    'sale_number' => 'DEP-NOITEM-'.time(),
                    'branch_id' => $this->branch->id,
                    'shift_id' => $shift->id,
                    'customer_id' => $customer->id,
                    'sale_type' => 'deposit',
                    'sale_date' => now()->toIso8601String(),
                    'origin' => 'offline',
                    'items' => [],
                    'payments' => [[
                        'client_uuid' => Str::uuid()->toString(),
                        'payment_method_id' => $paymentMethod->id,
                        'amount' => 50000,
                        'payment_date' => now()->toIso8601String(),
                    ]],
                ]],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        $sale = Sale::findOrFail($response->json("results.sales.mappings.$clientUuid.server_id"));
        $this->assertSame('pending', $sale->status);
        $this->assertSame('partial', $sale->payment_status);
        $this->assertEquals(0.0, (float) $sale->total_amount);
        $this->assertEquals(50000.0, (float) $sale->paid_amount);
        $this->assertSame('deduct_on_complete', $sale->metadata['deposit_stock_mode']);
    }

    /** @test */
    public function it_rejects_push_sale_when_product_has_no_branch_product()
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create([
            'business_id' => $this->business->id,
        ]);
        $paymentMethod = PaymentMethod::factory()->create([
            'business_id' => $this->business->id,
        ]);
        $clientUuid = Str::uuid()->toString();
        $saleNumber = 'SALE-REJECT-'.time();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => $clientUuid,
                        'sale_number' => $saleNumber,
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'sale_type' => 'pos',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 100.00,
                        'total_amount' => 115.00,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'items' => [
                            [
                                'product_id' => $product->id,
                                'quantity' => 2,
                                'unit_price' => 50.00,
                                'subtotal' => 100.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 115.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('results.sales.rejected'));
        $this->assertDatabaseMissing('sales', ['client_uuid' => $clientUuid]);
    }

    /** @test */
    public function it_deducts_from_active_quick_sale_batch_when_pushing_sale()
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 20,
            'cost_price' => 25.00,
            'selling_price' => 50.00,
        ]);
        $batch = ProductBatch::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'current_quantity' => 15,
            'received_quantity' => 15,
            'status' => 'active',
            'expiry_date' => now()->addMonths(1),
        ]);
        QuickSale::create([
            'product_id' => $product->id,
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'batch_id' => $batch->id,
            'requested_by' => $this->user->id,
            'reason' => 'Test quick sale for sync batch deduction',
            'expiry_date' => now()->addDays(7),
            'status' => QuickSale::STATUS_ACTIVE,
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'start_time' => now()->subHour(),
            'end_time' => now()->addDays(1),
        ]);
        $paymentMethod = PaymentMethod::factory()->create(['business_id' => $this->business->id]);

        $clientUuid = Str::uuid()->toString();
        $saleNumber = 'SALE-QS-'.time();
        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => $clientUuid,
                        'sale_number' => $saleNumber,
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'sale_type' => 'pos',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 135.00,
                        'total_amount' => 135.00,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'items' => [
                            [
                                'product_id' => $product->id,
                                'quantity' => 3,
                                'unit_price' => 45.00,
                                'subtotal' => 135.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 135.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('results.sales.accepted'));
        $sale = Sale::where('client_uuid', $clientUuid)->first();
        $this->assertNotNull($sale);
        $saleItem = $sale->items()->first();
        $this->assertEquals($batch->id, $saleItem->batch_id);
        $this->assertDatabaseHas('inventory_transactions', [
            'reference_number' => $saleNumber,
            'type' => 'sale',
            'batch_id' => $batch->id,
            'quantity' => -3,
        ]);
        $batch->refresh();
        $this->assertEquals(12, $batch->current_quantity);
    }

    /** @test */
    public function it_can_push_offline_customers()
    {
        $device = $this->registerDevice();
        $clientUuid = Str::uuid()->toString();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'customers' => [
                    [
                        'client_uuid' => $clientUuid,
                        'customer_code' => 'CUST-'.time(),
                        'name' => 'Test Customer',
                        'email' => 'test@example.com',
                        'phone' => '1234567890',
                        'type' => 'walk-in',
                        'version' => 1,
                        'origin' => 'offline',
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        $this->assertEquals(1, $response->json('results.customers.accepted'));
        $this->assertDatabaseHas('customers', [
            'client_uuid' => $clientUuid,
            'name' => 'Test Customer',
        ]);
    }

    /** @test */
    public function it_detects_duplicate_push_via_client_uuid()
    {
        $device = $this->registerDevice();
        $clientUuid = Str::uuid()->toString();

        // Create existing customer with same client_uuid
        Customer::factory()->create([
            'business_id' => $this->business->id,
            'client_uuid' => $clientUuid,
            'customer_code' => 'CUST-EXISTING',
        ]);

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'customers' => [
                    [
                        'client_uuid' => $clientUuid,
                        'customer_code' => 'CUST-NEW',
                        'name' => 'Duplicate Customer',
                        'type' => 'walk-in',
                        'version' => 1,
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200);
        // Should skip duplicate, not create new
        $this->assertEquals(1, Customer::where('client_uuid', $clientUuid)->count());
    }

    /** @test */
    public function it_can_check_sync_status()
    {
        $device = $this->registerDevice();

        $response = $this->getJson('/api/sync/status?include_pending=true', [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'device' => [
                    'device_id',
                    'status',
                    'last_sync_at',
                    'total_syncs',
                ],
                'pending_changes',
                'server_timestamp',
            ]);
    }

    /** @test */
    public function it_can_send_heartbeat()
    {
        $device = $this->registerDevice();
        $oldLastSeen = $device->last_seen_at;

        sleep(1);

        $response = $this->postJson('/api/sync/heartbeat', [], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'server_timestamp',
                'has_pending_changes',
                'should_sync',
            ]);

        $device->refresh();
        $this->assertNotEquals($oldLastSeen, $device->last_seen_at);
    }

    /** @test */
    public function heartbeat_updates_the_devices_app_version()
    {
        $device = $this->registerDevice();
        $device->update(['app_version' => '0.1.15']);

        $this->postJson('/api/sync/heartbeat', [], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
            'X-App-Version' => '0.1.22',
        ])->assertStatus(200);

        $this->assertSame('0.1.22', $device->fresh()->app_version);
    }

    /** @test */
    public function heartbeat_without_a_valid_app_version_keeps_the_old_one()
    {
        $device = $this->registerDevice();
        $device->update(['app_version' => '0.1.15']);

        $this->postJson('/api/sync/heartbeat', [], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ])->assertStatus(200);
        $this->postJson('/api/sync/heartbeat', [], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
            'X-App-Version' => 'not-a-version',
        ])->assertStatus(200);

        $this->assertSame('0.1.15', $device->fresh()->app_version);
    }

    /** @test */
    public function it_requires_authentication_for_sync_endpoints()
    {
        $response = $this->postJson('/api/sync/bootstrap', [
            'branch_id' => 1,
            'entities' => ['products'],
        ]);

        $this->assertContains($response->getStatusCode(), [401, 400]);
    }

    /** @test */
    public function it_validates_device_registration_input()
    {
        $response = $this->postJson('/api/sync/register-device', [
            'device_id' => '', // Empty device_id
            'device_type' => 'invalid_type', // Invalid type
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['device_id', 'device_type']);
    }

    /** @test */
    public function it_tracks_sync_session_statistics()
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id]);
        BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
        ]);
        $paymentMethod = PaymentMethod::factory()->create(['business_id' => $this->business->id]);

        $this->postJson('/api/sync/push', [
            'session_id' => $sessionId = Str::uuid()->toString(),
            'changes' => [
                'sales' => [
                    [
                        'client_uuid' => Str::uuid()->toString(),
                        'sale_number' => 'SALE-'.time(),
                        'branch_id' => $this->branch->id,
                        'shift_id' => $shift->id,
                        'sale_type' => 'pos',
                        'sale_date' => now()->toIso8601String(),
                        'subtotal' => 100.00,
                        'tax_amount' => 15.00,
                        'total_amount' => 115.00,
                        'payment_status' => 'paid',
                        'status' => 'completed',
                        'items' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'product_id' => $product->id,
                                'quantity' => 1,
                                'unit_price' => 100.00,
                                'subtotal' => 100.00,
                            ],
                        ],
                        'payments' => [
                            [
                                'client_uuid' => Str::uuid()->toString(),
                                'payment_method_id' => $paymentMethod->id,
                                'amount' => 115.00,
                                'payment_date' => now()->toIso8601String(),
                            ],
                        ],
                    ],
                ],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $this->assertDatabaseHas('sync_sessions', [
            'session_id' => $sessionId,
            'device_id' => $device->id,
            'status' => 'completed',
        ]);

        $session = SyncSession::where('session_id', $sessionId)->first();
        $this->assertEquals(1, $session->records_pushed);
    }

    /** @test */
    public function it_returns_online_devices_last_seen_within_five_minutes()
    {
        DeviceRegistration::create([
            'device_id' => 'ONLINE-DEVICE-1',
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->user->id,
            'device_name' => 'Online Device',
            'device_type' => 'desktop',
            'status' => 'active',
            'last_seen_at' => now(),
        ]);

        DeviceRegistration::create([
            'device_id' => 'OFFLINE-DEVICE-1',
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->user->id,
            'device_name' => 'Offline Device',
            'device_type' => 'mobile',
            'status' => 'active',
            'last_seen_at' => now()->subMinutes(10),
        ]);

        $response = $this->getJson('/api/sync/online-devices', [
            'X-Business-Id' => $this->business->id,
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'device_id', 'device_name', 'last_seen_at', 'branch', 'user']]]);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('ONLINE-DEVICE-1', $response->json('data.0.device_id'));
    }

    /** @test */
    public function it_requires_sync_data_permission_for_online_devices()
    {
        // The owner always has access, so check someone who isn't the owner.
        $this->business->update(['owner_id' => User::factory()->create()->id]);

        $this->user->revokePermissionTo('sync data');

        $response = $this->getJson('/api/sync/online-devices', [
            'X-Business-Id' => $this->business->id,
        ]);

        $response->assertStatus(403);
    }

    /** @test */
    public function it_returns_400_when_business_context_missing_for_online_devices()
    {
        $response = $this->getJson('/api/sync/online-devices');

        $response->assertStatus(400)
            ->assertJsonPath('message', 'Business context is required');
    }

    public function test_pull_includes_current_business_settings(): void
    {
        $device = $this->registerDevice();
        $this->business->settings = ['deposit_stock_mode' => 'reserve_on_create', 'allow_decimal_quantities' => true];
        $this->business->save();

        $response = $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subHour()->toIso8601String(),
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertOk()
            ->assertJsonPath('business_settings.deposit_stock_mode', 'reserve_on_create')
            ->assertJsonPath('business_settings.allow_decimal_quantities', true);
    }

    public function test_sync_settings_and_deposits_default_to_deduct_on_complete(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $customer = Customer::factory()->create(['business_id' => $this->business->id]);
        $product = Product::factory()->create(['business_id' => $this->business->id]);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'shelf_quantity' => 10,
            'selling_price' => 50.00,
        ]);
        $paymentMethod = PaymentMethod::factory()->create(['business_id' => $this->business->id]);
        $headers = ['X-Business-Id' => $this->business->id, 'X-Device-Id' => $device->device_id];

        $this->postJson('/api/sync/pull', [
            'last_sync_at' => now()->subHour()->toIso8601String(),
            'branch_id' => $this->branch->id,
        ], $headers)->assertOk()->assertJsonPath('business_settings.deposit_stock_mode', 'deduct_on_complete');
        $this->postJson('/api/sync/bootstrap', ['branch_id' => $this->branch->id], $headers)
            ->assertOk()->assertJsonPath('business_settings.deposit_stock_mode', 'deduct_on_complete');

        $deposit = fn (?array $metadata): array => array_filter([
            'client_uuid' => Str::uuid()->toString(),
            'sale_number' => 'DEP-'.Str::random(8),
            'branch_id' => $this->branch->id,
            'shift_id' => $shift->id,
            'customer_id' => $customer->id,
            'sale_type' => 'deposit',
            'sale_date' => now()->toIso8601String(),
            'metadata' => $metadata,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payments' => [['payment_method_id' => $paymentMethod->id, 'amount' => 20]],
        ], fn ($value) => $value !== null);

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => ['sales' => [
                $deposit(null),
                $deposit(['deposit_stock_mode' => 'reserve_on_create']),
            ]],
        ], $headers);

        $response->assertOk()->assertJsonPath('results.sales.accepted', 2);
        $modes = Sale::where('sale_type', 'deposit')->orderBy('id')->get()
            ->map(fn (Sale $sale) => $sale->metadata['deposit_stock_mode'] ?? null)->all();
        $this->assertSame(['deduct_on_complete', 'reserve_on_create'], $modes);
        // Only the explicitly stamped reserve_on_create deposit took stock.
        $this->assertEquals(8, (float) $branchProduct->fresh()->stock_quantity);
    }

    public function test_synced_sale_exceeding_stock_is_accepted_and_stock_ends_at_zero(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id, 'stock_tracking' => 'simple']);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 3,
            'shelf_quantity' => 1,
            'store_quantity' => 2,
            'selling_price' => 50.00,
        ]);
        ProductBatch::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'current_quantity' => 2,
            'received_quantity' => 2,
            'status' => 'active',
            'expiry_date' => now()->addMonths(3),
        ]);

        $response = $this->pushSale($device, $shift, $product->id, 5);

        $response->assertStatus(200)
            ->assertJsonPath('results.sales.accepted', 1)
            ->assertJsonPath('results.sales.rejected', 0);
        $mapping = collect($response->json('results.sales.mappings'))->first();
        $this->assertSame('synced', $mapping['status']);
        $this->assertEquals(2, $mapping['stock_shortfalls'][0]['shortfall_quantity']);
        $this->assertEquals(3, $mapping['stock_shortfalls'][0]['deducted_quantity']);

        $branchProduct->refresh();
        $this->assertEquals(0, (float) $branchProduct->stock_quantity);
        $this->assertEquals(0, (float) $branchProduct->shelf_quantity);
        $this->assertEquals(0, (float) $branchProduct->store_quantity);

        $sale = Sale::find($mapping['server_id']);
        $this->assertNotNull($sale);
        $this->assertEquals(5, (float) $sale->items()->first()->quantity);

        $transaction = InventoryTransaction::where('reference_number', $sale->sale_number)->where('type', 'sale')->first();
        $this->assertEquals(-5, (float) $transaction->quantity);
        $this->assertEquals(0, (float) $transaction->quantity_after);
        $this->assertEquals(2, $transaction->meta_data['stock_shortfall']['shortfall_quantity']);
        $this->assertDatabaseHas('change_logs', ['entity_type' => 'sales', 'entity_id' => $sale->id, 'action' => 'updated']);
    }

    public function test_synced_sale_with_short_client_batch_falls_back_to_batchless_allocation(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id, 'stock_tracking' => 'simple']);
        $branchProduct = BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'shelf_quantity' => 10,
            'selling_price' => 50.00,
        ]);
        $batch = ProductBatch::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'current_quantity' => 1,
            'received_quantity' => 1,
            'status' => 'active',
            'expiry_date' => now()->addMonths(3),
        ]);

        $response = $this->pushSale($device, $shift, $product->id, 4, $batch->id);

        $response->assertStatus(200)->assertJsonPath('results.sales.accepted', 1);
        $this->assertEquals(6, (float) $branchProduct->fresh()->stock_quantity);
        $this->assertEquals(0, (float) $batch->fresh()->current_quantity);
        $sale = Sale::where('branch_id', $this->branch->id)->latest('id')->first();
        $this->assertNull($sale->items()->first()->batch_id);
    }

    public function test_synced_sale_date_with_offset_is_stored_in_utc(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id]);
        BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 5,
            'shelf_quantity' => 5,
            'selling_price' => 50.00,
        ]);

        $response = $this->pushSale($device, $shift, $product->id, 1, null, '2026-10-13T00:30:00+01:00');

        $response->assertOk()->assertJsonPath('results.sales.accepted', 1);
        $saleId = collect($response->json('results.sales.mappings'))->first()['server_id'];
        $this->assertSame('2026-10-12 23:30:00', DB::table('sales')->where('id', $saleId)->value('sale_date'));
    }

    public function test_synced_sale_without_branch_product_is_still_rejected(): void
    {
        $device = $this->registerDevice();
        $shift = $this->openShift();
        $product = Product::factory()->create(['business_id' => $this->business->id]);

        $response = $this->pushSale($device, $shift, $product->id, 1);

        $response->assertJsonPath('results.sales.rejected', 1);
        $this->assertStringContainsString('BranchProduct not found', $response->json('results.sales.conflicts_details.0.error'));
    }

    public function test_sale_synced_after_shift_closed_is_counted_in_that_shift(): void
    {
        $device = $this->registerDevice();
        $product = Product::factory()->create(['business_id' => $this->business->id, 'stock_tracking' => 'simple']);
        BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $product->id,
            'stock_quantity' => 10,
            'shelf_quantity' => 10,
            'store_quantity' => 0,
            'selling_price' => 50.00,
        ]);
        $cash = PaymentMethod::factory()->cash()->create(['business_id' => $this->business->id]);

        // The till was offline: it closed with ₦100 cash, but the server had none of that sale yet.
        $shift = $this->openShift();
        $shift->forceFill([
            'status' => 'closed',
            'end_time' => now(),
            'cash_sales' => 0,
            'total_sales' => 0,
            'transactions_count' => 0,
            'expected_cash' => 0,
            'actual_cash' => 100,
            'variance' => 100,
        ])->save();

        $response = $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [[
                    'client_uuid' => Str::uuid()->toString(),
                    'sale_number' => 'SALE-'.Str::random(8),
                    'branch_id' => $this->branch->id,
                    'shift_id' => $shift->id,
                    'sale_type' => 'pos',
                    'sale_date' => now()->subMinutes(5)->toIso8601String(),
                    'items' => [['product_id' => $product->id, 'quantity' => 2]],
                    'payments' => [['payment_method_id' => $cash->id, 'amount' => 100]],
                ]],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);

        $response->assertOk()->assertJsonPath('results.sales.accepted', 1);
        $shift->refresh();
        $this->assertSame('closed', $shift->status);
        $this->assertEquals(100, (float) $shift->total_sales);
        $this->assertEquals(100, (float) $shift->cash_sales);
        $this->assertSame(1, (int) $shift->transactions_count);
        $this->assertEquals(100, (float) $shift->expected_cash);
        $this->assertEquals(0, (float) $shift->variance);
    }

    private function pushSale(DeviceRegistration $device, SalesShift $shift, int $productId, float $quantity, ?int $batchId = null, ?string $saleDate = null): TestResponse
    {
        $paymentMethod = PaymentMethod::factory()->create(['business_id' => $this->business->id]);
        $item = ['product_id' => $productId, 'quantity' => $quantity];
        if ($batchId !== null) {
            $item['batch_id'] = $batchId;
        }

        return $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => [
                'sales' => [[
                    'client_uuid' => Str::uuid()->toString(),
                    'sale_number' => 'SALE-'.Str::random(8),
                    'branch_id' => $this->branch->id,
                    'shift_id' => $shift->id,
                    'sale_type' => 'pos',
                    'sale_date' => $saleDate ?? now()->toIso8601String(),
                    'items' => [$item],
                    'payments' => [[
                        'payment_method_id' => $paymentMethod->id,
                        'amount' => 50 * $quantity,
                    ]],
                ]],
            ],
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);
    }

    // Helper Methods

    protected function registerDevice(): DeviceRegistration
    {
        return DeviceRegistration::create([
            'device_id' => $this->deviceId,
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->user->id,
            'device_name' => 'Test Device',
            'device_type' => 'desktop',
            'os' => 'Test OS',
            'app_version' => '1.0.0',
            'status' => 'active',
        ]);
    }

    protected function openShift(): SalesShift
    {
        return SalesShift::create([
            'shift_number' => 'SHIFT-'.Str::random(8),
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'user_id' => $this->user->id,
            'start_time' => now(),
            'opening_balance' => 0,
            'status' => 'open',
        ]);
    }

    /** Make every item look unchanged for days, so only a test's own edits are pulled. */
    protected function ageCatalog(): void
    {
        $old = now()->subDays(3);
        DB::table('branch_products')->update(['created_at' => $old, 'updated_at' => $old]);
        DB::table('products')->update(['updated_at' => $old]);
        DB::table('product_categories')->update(['updated_at' => $old]);
    }

    /**
     * @return array{changed: Collection, deleted: Collection}
     */
    protected function pullProductsSince($since, $device): array
    {
        $response = $this->postJson('/api/sync/pull', [
            'last_sync_at' => $since->toIso8601String(),
            'entities' => ['products'],
            'branch_id' => $this->branch->id,
        ], [
            'X-Business-Id' => $this->business->id,
            'X-Device-Id' => $device->device_id,
        ]);
        $response->assertOk();

        return [
            'changed' => collect($response->json('changes.products.updated'))
                ->merge($response->json('changes.products.created')),
            'deleted' => collect($response->json('changes.products.deleted')),
        ];
    }

    protected function createTestData(): void
    {
        ProductCategory::factory()->count(3)->create([
            'business_id' => $this->business->id,
        ]);

        Product::factory()->count(5)->create([
            'business_id' => $this->business->id,
        ]);

        PaymentMethod::factory()->count(2)->create([
            'business_id' => $this->business->id,
        ]);

        Customer::factory()->count(3)->create([
            'business_id' => $this->business->id,
        ]);

        foreach (Product::where('business_id', $this->business->id)->get() as $product) {
            BranchProduct::create([
                'branch_id' => $this->branch->id,
                'product_id' => $product->id,
                'shelf_quantity' => 5,
                'store_quantity' => 95,
                'stock_quantity' => 100,
                'cost_price' => 25.00,
                'selling_price' => 50.00,
                'is_available' => true,
            ]);
        }
    }
}
