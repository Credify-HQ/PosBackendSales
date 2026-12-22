<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\DeviceGroup;
use App\Models\DeviceRegistration;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SeedImport;
use App\Models\User;
use App\Services\SeedFromFileService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Who may give access to whom, and how far a branch-limited role reaches.
 */
class PermissionBoundariesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $business;

    private Branch $north;

    private Branch $south;

    /** @var array<string, int> */
    private array $roles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $created = $this->as($this->owner)->postJson('/api/businesses', ['name' => 'Corner Store'])->assertCreated();
        $this->business = Business::findOrFail($created->json('data.business.id'));
        $this->roles = collect($created->json('data.roles'))->map(fn (array $role): int => $role['id'])->all();
        $this->north = Branch::factory()->create(['business_id' => $this->business->id]);
        $this->south = Branch::factory()->create(['business_id' => $this->business->id]);
    }

    public function test_manager_can_hand_out_every_default_role_except_owner(): void
    {
        $manager = $this->member('Manager');

        foreach (['Manager', 'Supervisor', 'Cashier', 'Storekeeper'] as $role) {
            $this->assign($manager, $this->member(), $role)->assertOk();
        }

        $this->assign($manager, $this->member(), 'Owner')->assertForbidden();
        $this->assign($manager, $manager, 'Owner')->assertForbidden();
    }

    public function test_manager_cannot_add_sensitive_permissions_they_lack_to_a_role(): void
    {
        $manager = $this->member('Manager');

        $this->as($manager)->postJson('/api/roles/addpermission', [
            'role_id' => $this->roles['Manager'],
            'permission_name' => ['delete products'],
        ])->assertForbidden()->assertJsonPath('permissions', ['delete products']);

        $this->as($manager)->postJson('/api/roles/addpermission', [
            'role_id' => $this->roles['Cashier'],
            'permission_name' => ['view batches'],
        ])->assertOk();
    }

    public function test_manager_cannot_change_the_owner_role(): void
    {
        $this->as($this->member('Manager'))->postJson('/api/roles/removepermission', [
            'role_id' => $this->roles['Owner'],
            'permission_name' => ['view sales'],
        ])->assertForbidden();
    }

    public function test_manager_cannot_take_over_deactivate_or_remove_the_owner(): void
    {
        $manager = $this->member('Manager');
        $url = "/api/business-users/{$this->owner->id}";

        $this->as($manager)->putJson("{$url}/set-password", ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertForbidden();
        $this->as($manager)->postJson('/api/pin/set', ['user_id' => $this->owner->id, 'pin_code' => '135790'])->assertForbidden();
        $this->as($manager)->putJson($url, ['is_active' => 0])->assertForbidden();
        $this->as($manager)->deleteJson($url)->assertForbidden();
        $this->as($manager)->postJson('/api/roles/remove', ['user_id' => $this->owner->id, 'role_id' => $this->roles['Owner']])->assertForbidden();

        $this->assertHasNoPin($this->owner, $this->business);
        $this->assertFalse(Hash::check('new-password', $this->owner->fresh()->password));
    }

    public function test_owner_cannot_deactivate_themselves_with_zero(): void
    {
        $this->as($this->owner)->putJson("/api/business-users/{$this->owner->id}", ['is_active' => 0])->assertStatus(422);
    }

    public function test_manager_can_still_manage_a_cashier(): void
    {
        $manager = $this->member('Manager');
        $cashier = $this->member('Cashier');

        $this->as($manager)->postJson('/api/pin/set', ['user_id' => $cashier->id, 'pin_code' => '135790'])->assertOk();
        $this->as($manager)->putJson("/api/business-users/{$cashier->id}/set-password", ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();
        $this->as($manager)->putJson("/api/business-users/{$cashier->id}", ['is_active' => false])->assertOk();
    }

    public function test_password_of_someone_in_another_business_cannot_be_changed(): void
    {
        // Anyone can be added to a business by email, so this must not open their other businesses.
        $stranger = User::factory()->create();
        $this->as($stranger)->postJson('/api/businesses', ['name' => 'Other Shop'])->assertCreated();
        $this->as($this->owner)->postJson('/api/business-users', ['email' => $stranger->email, 'name' => 'Stranger'])->assertCreated();

        $this->as($this->owner)->putJson("/api/business-users/{$stranger->id}/set-password", [])->assertForbidden();

        // A PIN only counts in the business it was set in, so that one may be set.
        $this->as($this->owner)->postJson('/api/pin/set', ['user_id' => $stranger->id, 'pin_code' => '135790'])->assertOk();
        $this->assertHasNoPin($stranger, Business::query()->where('name', 'Other Shop')->sole());
    }

    public function test_branch_manager_can_only_give_access_to_their_branch(): void
    {
        $manager = $this->member('Manager', $this->north);

        $this->assign($manager, $this->member(), 'Cashier')->assertForbidden();
        $this->assign($manager, $this->member(), 'Cashier', $this->south)->assertForbidden();
        $this->assign($manager, $this->member(), 'Cashier', $this->north)->assertOk();
        $this->assign($manager, $this->member('Cashier', $this->south), 'Supervisor', $this->north)->assertForbidden();

        $this->as($manager)->postJson('/api/roles/addpermission', [
            'role_id' => $this->roles['Cashier'],
            'permission_name' => ['view batches'],
        ])->assertForbidden();

        $invite = ['email' => 'new@example.test', 'name' => 'New', 'role_ids' => [$this->roles['Cashier']]];
        $this->as($manager)->postJson('/api/business-users', $invite)->assertForbidden();
        $this->as($manager)->postJson('/api/business-users', [...$invite, 'branch_id' => $this->north->id])->assertCreated();
    }

    public function test_a_role_in_one_branch_does_not_carry_into_another(): void
    {
        $person = $this->member('Cashier', $this->north);
        $this->give($person, 'Manager', $this->south);

        // Managers may edit branches, cashiers may not.
        $this->as($person)->putJson("/api/branches/{$this->south->id}", ['name' => 'South'])->assertOk();
        $this->as($person)->putJson("/api/branches/{$this->north->id}", ['name' => 'North'])->assertForbidden();
    }

    public function test_branch_limited_person_sees_the_sales_of_their_branch(): void
    {
        $mine = $this->sale($this->north);
        $this->sale($this->south);
        $cashier = $this->member('Cashier', $this->north);

        $rows = $this->as($cashier)->getJson('/api/sales')->assertOk()->json('data');
        $this->assertSame([$mine->id], array_column($rows, 'id'));

        $summary = $this->as($cashier)->getJson('/api/dashboard/summary')->assertOk();
        $this->assertSame([$mine->id], array_column($summary->json('recent_sales'), 'id'));
        $this->assertSame(1, $summary->json('counts.branches'));
    }

    public function test_changing_a_branch_role_to_every_branch_takes_effect(): void
    {
        $cashier = $this->member('Cashier', $this->north);

        $this->assign($this->owner, $cashier, 'Cashier')->assertOk();

        $this->assertDatabaseHas('model_has_roles', ['model_id' => $cashier->id, 'role_id' => $this->roles['Cashier'], 'branch_id' => null]);
    }

    public function test_roles_of_one_business_do_not_leak_into_another_in_one_request(): void
    {
        $person = $this->member('Manager');
        $other = Business::factory()->create(['owner_id' => User::factory()->create()->id]);
        $person->businesses()->attach($other->id, ['is_active' => true]);

        setPermissionsTeamId($this->business->id);
        $this->assertTrue($person->hasPermissionTo('manage-pin-codes'));
        setPermissionsTeamId($other->id);
        $this->assertFalse($person->hasPermissionTo('manage-pin-codes'));
    }

    public function test_a_permission_missing_from_the_database_is_refused_not_an_error(): void
    {
        $cashier = $this->member('Cashier');
        Permission::where('name', 'view grn')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->as($cashier)->getJson('/api/goods-received-notes')->assertForbidden();
        $this->as($this->owner)->getJson('/api/goods-received-notes')->assertOk();
    }

    #[DataProvider('tillRoles')]
    public function test_till_roles_can_do_what_the_till_needs(string $role): void
    {
        $person = $this->member($role, $this->north);

        $this->as($person)->getJson('/api/branches')->assertOk()->assertJsonCount(1, 'data');
        $this->as($person)->getJson('/api/payment-methods')->assertOk();
        DeviceRegistration::create([
            'device_id' => 'TILL-1',
            'business_id' => $this->business->id,
            'branch_id' => $this->north->id,
            'group_id' => DeviceGroup::query()->firstOrCreate(['business_id' => $this->business->id, 'branch_id' => $this->north->id, 'code' => 'TILL', 'name' => 'Till'])->id,
            'device_name' => 'Till',
            'device_type' => 'web',
            'status' => 'active',
        ]);
        $this->as($person)->postJson('/api/shifts', ['branch_id' => $this->north->id, 'device_id' => 'TILL-1', 'opening_balance' => 0])->assertCreated();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function tillRoles(): array
    {
        return ['cashier' => ['Cashier'], 'supervisor' => ['Supervisor'], 'manager' => ['Manager']];
    }

    public function test_access_endpoint_follows_role_changes_and_names_the_branch(): void
    {
        $cashier = $this->member('Cashier', $this->north);

        $this->as($cashier)->getJson('/api/my-access')->assertOk()
            ->assertJsonPath('data.0.is_owner', false)
            ->assertJsonPath('data.0.roles.0.name', 'Cashier')
            ->assertJsonPath('data.0.roles.0.branch_id', $this->north->id)
            ->assertJsonCount(1, 'data.0.branches');

        Role::findOrFail($this->roles['Cashier'])->revokePermissionTo('create sales');

        $this->assertNotContains(
            'create sales',
            $this->as($cashier)->getJson('/api/my-access')->json('data.0.roles.0.permissions')
        );
    }

    public function test_staff_list_says_who_has_a_pin_without_showing_it(): void
    {
        $manager = $this->member('Manager');
        $cashier = $this->member('Cashier');
        $this->givePin($cashier, $this->business, '482915');

        $list = $this->as($manager)->getJson('/api/business-users')->assertOk();
        $rows = collect($list->json('data'))->keyBy('id');

        $this->assertTrue($rows[$cashier->id]['has_pin']);
        $this->assertFalse($rows[$manager->id]['has_pin']);
        $this->assertFalse($rows[$this->owner->id]['can_manage']);
        $this->assertStringNotContainsString('482915', $list->getContent());
        $this->as($manager)->getJson("/api/business-users/{$cashier->id}")->assertOk()->assertJsonPath('data.has_pin', true);
    }

    public function test_access_endpoint_lists_permissions_given_straight_to_the_person(): void
    {
        $cashier = $this->member('Cashier');
        setPermissionsTeamId($this->business->id);
        $cashier->givePermissionTo('view analytics');

        $access = $this->as($cashier)->getJson('/api/my-access')->assertOk();

        $this->assertSame(['view analytics'], $access->json('data.0.direct_permissions'));
    }

    public function test_someone_who_receives_transfers_can_list_them(): void
    {
        $receiver = $this->member();
        setPermissionsTeamId($this->business->id);
        $role = Role::create(['name' => 'Receiver', 'guard_name' => 'api', 'business_id' => $this->business->id]);
        $this->as($receiver)->getJson('/api/stock-transfer-requests')->assertForbidden();

        $role->givePermissionTo('accept stock transfer');
        $receiver->unsetRelations()->assignRole($role);

        $this->as($receiver)->getJson('/api/stock-transfer-requests')->assertOk();
    }

    public function test_someone_who_receives_goods_can_see_purchase_orders_but_not_raise_them(): void
    {
        $storekeeper = $this->member();
        setPermissionsTeamId($this->business->id);
        $role = Role::create(['name' => 'Receiver', 'guard_name' => 'api', 'business_id' => $this->business->id]);
        $role->givePermissionTo('create grn');
        $storekeeper->assignRole($role);

        $this->as($storekeeper)->getJson('/api/purchase-orders')->assertOk();
        $this->as($storekeeper)->postJson('/api/purchase-orders', [])->assertForbidden();
    }

    public function test_changing_a_price_takes_the_price_permission(): void
    {
        $manager = $this->member('Manager');
        $storekeeper = $this->member('Storekeeper');
        $product = BranchProduct::factory()->create([
            'branch_id' => $this->north->id,
            'product_id' => Product::factory()->create(['business_id' => $this->business->id, 'base_selling_price' => 10])->id,
            'selling_price' => 10,
            'discount_amount' => null,
            'discount_type' => null,
            'shelf_quantity' => 1,
        ]);
        $url = "/api/branch-products/{$product->id}";

        // A form sends the unchanged price back with everything else
        $this->as($storekeeper)->putJson($url, ['selling_price' => 10, 'discount_amount' => null, 'shelf_quantity' => 4])->assertOk();
        $this->assertEquals(4, $product->fresh()->shelf_quantity);

        foreach ([['selling_price' => 1], ['selling_price' => null], ['discount_amount' => 9, 'discount_type' => 'fixed']] as $change) {
            $this->as($storekeeper)->putJson($url, $change)->assertForbidden();
            $this->as($storekeeper)->postJson('/api/branch-products/bulk-update', ['updates' => [['id' => $product->id, 'data' => $change]]])
                ->assertOk()->assertJsonPath('data.failed_count', 1);
        }
        $this->as($storekeeper)->postJson("/api/products/{$product->product_id}/branches", ['branch_id' => $this->north->id, 'selling_price' => 1])->assertForbidden();
        $this->as($storekeeper)->postJson("/api/products/{$product->product_id}/branches", ['branch_id' => $this->south->id, 'selling_price' => 1])->assertForbidden();
        $this->as($storekeeper)->postJson("{$url}/quantity-tiers", ['min_quantity' => 1, 'price_per_unit' => 1])->assertForbidden();
        $this->as($storekeeper)->postJson("{$url}/unit-prices", ['product_unit_id' => 1, 'selling_price' => 1])->assertForbidden();
        $this->assertEquals(10, $product->fresh()->selling_price);
        $this->assertNull($product->fresh()->discount_amount);

        // Adding a product to a branch at its normal price is not a price change
        $this->as($storekeeper)->postJson("/api/products/{$product->product_id}/branches", ['branch_id' => $this->south->id, 'selling_price' => 10])->assertOk();

        $this->as($manager)->putJson($url, ['selling_price' => 12])->assertOk();
        $this->as($manager)->postJson("{$url}/quantity-tiers", ['min_quantity' => 1, 'price_per_unit' => 9])->assertCreated();
        $this->assertEquals(12, $product->fresh()->selling_price);
    }

    public function test_a_file_import_keeps_prices_for_someone_without_the_price_permission(): void
    {
        $product = Product::factory()->create(['business_id' => $this->business->id, 'barcode' => 'KEEP1']);
        $stocked = BranchProduct::factory()->create(['branch_id' => $this->north->id, 'product_id' => $product->id, 'selling_price' => 10]);

        foreach (['Storekeeper' => 10, 'Manager' => 3] as $role => $expected) {
            $import = SeedImport::create([
                'uuid' => (string) Str::uuid(), 'business_id' => $this->business->id, 'branch_id' => $this->north->id,
                'user_id' => $this->member($role)->id, 'entity' => 'products', 'status' => 'pending', 'file_path' => 'x',
                'mapping' => [], 'unique_key' => 'barcode',
            ]);
            $file = UploadedFile::fake()->createWithContent('seed.csv', "Code,Price\nKEEP1,3");
            app(SeedFromFileService::class)->run($file, 'products', ['Code' => 'barcode', 'Price' => 'selling_price'], 'barcode', $this->business->id, $this->north->id, false, $import);

            $this->assertEquals($expected, $stocked->fresh()->selling_price, $role);
        }
    }

    public function test_permission_list_describes_each_permission_and_what_the_person_may_give(): void
    {
        $rows = collect($this->as($this->member('Manager'))->getJson('/api/permissions')->assertOk()->json('data'))->keyBy('name');

        $this->assertSame('Make sales', $rows['create sales']['label']);
        $this->assertSame('Sales', $rows['create sales']['group']);
        $this->assertTrue($rows['create sales']['grantable']);
        $this->assertFalse($rows['delete products']['grantable']);
        $this->assertFalse($rows['create-sales']['active']);
    }

    public function test_owner_role_cannot_be_deleted_or_renamed(): void
    {
        $this->as($this->owner)->deleteJson("/api/roles/{$this->roles['Owner']}")->assertStatus(422);
        $this->as($this->owner)->putJson("/api/roles/{$this->roles['Owner']}", ['name' => 'Boss'])->assertStatus(422);
    }

    public function test_migration_adds_missing_permissions_without_removing_any(): void
    {
        $cashier = Role::findOrFail($this->roles['Cashier']);
        $cashier->syncPermissions(['view batches']);
        $custom = Role::query()->create(['name' => 'Auditor', 'guard_name' => 'api', 'business_id' => $this->business->id]);

        $migration = require database_path('migrations/2026_12_22_100000_add_missing_permissions_to_default_roles.php');
        $migration->up();
        $migration->up();

        $this->assertEqualsCanonicalizing(
            ['view batches', 'create shift', 'view payment methods', 'view-branches'],
            $cashier->fresh()->permissions->pluck('name')->all()
        );
        $this->assertCount(0, $custom->fresh()->permissions);
    }

    public function test_catalog_lists_exactly_the_permissions_the_app_checks(): void
    {
        $checked = [];
        foreach (File::allFiles(app_path()) as $file) {
            $code = php_strip_whitespace($file->getPathname());
            preg_match_all('/(?:hasPermissionTo|checkPermissionTo)\(\s*\'([^\']+)\'/', $code, $matches);
            array_push($checked, ...$matches[1]);
            preg_match_all('/userHasBranchAccess\([^;{]*?, \'([^\']+)\'\)/', $code, $matches);
            array_push($checked, ...$matches[1]);
        }

        $this->assertEqualsCanonicalizing(array_values(array_unique($checked)), PermissionCatalog::activeNames());
    }

    private function as(User $user): static
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs(User::findOrFail($user->id));

        return isset($this->business) ? $this->withHeaders(['X-Business-Id' => $this->business->id]) : $this;
    }

    private function member(?string $role = null, ?Branch $branch = null): User
    {
        $user = User::factory()->create();
        $user->businesses()->attach($this->business->id, ['is_active' => true]);
        if ($role) {
            $this->give($user, $role, $branch);
        }

        return $user;
    }

    private function give(User $user, string $role, ?Branch $branch = null): void
    {
        DB::table('model_has_roles')->insert([
            'role_id' => $this->roles[$role],
            'model_type' => User::class,
            'model_id' => $user->id,
            'business_id' => $this->business->id,
            'branch_id' => $branch?->id,
        ]);
    }

    private function assign(User $actor, User $target, string $role, ?Branch $branch = null): TestResponse
    {
        return $this->as($actor)->postJson('/api/roles/assign', array_filter([
            'user_id' => $target->id,
            'role_id' => $this->roles[$role],
            'branch_id' => $branch?->id,
        ]));
    }

    private function sale(Branch $branch): Sale
    {
        return Sale::create([
            'business_id' => $this->business->id,
            'branch_id' => $branch->id,
            'user_id' => $this->owner->id,
            'sale_number' => 'S-'.$branch->id,
            'subtotal' => 100,
            'total_amount' => 100,
            'status' => 'completed',
            'sale_date' => now(),
        ]);
    }
}
