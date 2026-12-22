<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Models\User_Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PinLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_login_with_valid_pin(): void
    {
        [$business, $user] = $this->businessWithCashier('123456');

        $response = $this->pinLogin($this->pairedTill($business), '123456');

        $response->assertOk()
            ->assertJsonStructure(['message', 'token', 'token_type', 'user' => ['id', 'name', 'email'], 'businesses'])
            ->assertJson(['message' => 'Login successful', 'token_type' => 'Bearer', 'user' => ['id' => $user->id]])
            ->assertJsonMissingPath('till_key');
        $this->assertNotEmpty($response->json('token'));
    }

    public function test_pin_login_fails_with_invalid_pin(): void
    {
        [$business] = $this->businessWithCashier('123456');

        $this->pinLogin($this->pairedTill($business), '999999')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Invalid PIN code']);
    }

    public function test_pin_login_requires_six_digits()
    {
        $response = $this->postJson('/api/pin-login', [
            'pin_code' => '12345', // Only 5 digits
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['pin_code']);
    }

    public function test_pin_login_only_accepts_numeric_pins()
    {
        $response = $this->postJson('/api/pin-login', [
            'pin_code' => 'abcdef',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['pin_code']);
    }

    public function test_authenticated_user_can_set_pin()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'manager', 'guard_name' => 'api']);
        $role->givePermissionTo('manage-pin-codes');
        $user->assignRole($role);

        $response = $this->actingAs($user)->postJson('/api/pin/set', [
            'user_id' => 1,
            'user_id' => $user->id,
            'user_id' => $user->id,
            'pin_code' => '654321',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'PIN code set successfully',
            ]);

        $this->assertHasPin($user, $business, '654321');
    }

    public function test_setting_pin_requires_password_verification()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'manager', 'guard_name' => 'api']);
        $role->givePermissionTo('manage-pin-codes');
        $user->assignRole($role);

        $response = $this->actingAs($user)->postJson('/api/pin/set', [
            'user_id' => 1,
            'user_id' => $user->id,
            'user_id' => $user->id,
            'pin_code' => '654321',
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Invalid password',
            ]);
    }

    public function test_cannot_set_the_pin_of_a_colleague(): void
    {
        [$business] = $this->businessWithCashier('111111');
        $user = User::factory()->create(['password' => Hash::make('password123')]);
        $user->businesses()->attach($business->id, ['is_active' => true]);

        $this->actingAs($user)->postJson('/api/pin/set', [
            'user_id' => $user->id,
            'pin_code' => '111111',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonPath('code', 'pin_taken');

        $this->assertHasNoPin($user, $business);
    }

    public function test_user_can_update_existing_pin()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '111111');

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'manager', 'guard_name' => 'api']);
        $role->givePermissionTo('manage-pin-codes');
        $user->assignRole($role);

        $response = $this->actingAs($user)->postJson('/api/pin/set', [
            'user_id' => 1,
            'user_id' => $user->id,
            'user_id' => $user->id,
            'pin_code' => '222222',
            'password' => 'password123',
        ]);

        $response->assertStatus(200);

        $this->assertHasPin($user, $business, '222222');
    }

    public function test_authenticated_user_can_remove_pin()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '123456');

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'manager', 'guard_name' => 'api']);
        $role->givePermissionTo('manage-pin-codes');
        $user->assignRole($role);

        $response = $this->actingAs($user)->postJson('/api/pin/remove', [
            'user_id' => 1,
            'user_id' => $user->id,
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'PIN code removed successfully',
            ]);

        $this->assertHasNoPin($user, $business);
    }

    public function test_removing_pin_requires_password()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '123456');

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'manager', 'guard_name' => 'api']);
        $role->givePermissionTo('manage-pin-codes');
        $user->assignRole($role);

        $response = $this->actingAs($user)->postJson('/api/pin/remove', [
            'user_id' => 1,
            'user_id' => $user->id,
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Invalid password',
            ]);
    }

    public function test_pin_is_hidden_in_user_response(): void
    {
        [$business, $user] = $this->businessWithCashier('123456');

        $this->actingAs($user)->getJson('/api/user')->assertOk()->assertJsonMissing(['pin_code', 'pin_hash']);
        $this->actingAs($user)->getJson('/api/businesses')->assertOk()->assertJsonMissing(['pin_hash']);
    }

    public function test_pin_login_validates_required_field()
    {
        $response = $this->postJson('/api/pin-login', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['pin_code']);
    }

    public function test_set_pin_validates_required_fields()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/pin/set', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['user_id', 'pin_code']);
    }

    public function test_unauthenticated_user_cannot_set_pin()
    {
        $response = $this->postJson('/api/pin/set', [
            'user_id' => 1,
            'pin_code' => '123456',
            'password' => 'password123',
        ]);

        $response->assertStatus(401);
    }

    public function test_unauthenticated_user_cannot_remove_pin()
    {
        $response = $this->postJson('/api/pin/remove', [
            'user_id' => 1,
            'password' => 'password123',
        ]);

        $response->assertStatus(401);
    }

    public function test_user_without_permission_cannot_set_pin()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);
        $otherUser = User::factory()->create();

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);

        // User has no permission; setting another user's PIN requires manage-pin-codes
        $response = $this->actingAs($user)->postJson('/api/pin/set', [
            'user_id' => $otherUser->id,
            'pin_code' => '123456',
            'password' => 'password123',
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'message' => 'You do not have permission to manage PIN codes',
            ]);
    }

    public function test_user_without_permission_cannot_remove_pin()
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '123456');

        // User has no permission
        $response = $this->actingAs($user)->postJson('/api/pin/remove', [
            'user_id' => 1,
            'user_id' => $user->id,
            'password' => 'password123',
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'message' => 'You do not have permission to manage PIN codes',
            ]);
    }

    public function test_pin_login_is_case_sensitive_for_numeric()
    {
        Permission::firstOrCreate(['name' => 'use-pin-login', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create();

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '000000');

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'cashier', 'guard_name' => 'api']);
        $role->givePermissionTo('use-pin-login');
        $user->assignRole($role);

        $response = $this->pinLogin($this->pairedTill($business), '000000');

        $response->assertStatus(200);
    }

    public function test_multiple_users_can_have_different_pins()
    {
        Permission::firstOrCreate(['name' => 'use-pin-login', 'guard_name' => 'api']);

        $business = Business::factory()->create();

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $user3 = User::factory()->create();

        // Setup permissions for all users
        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'cashier', 'guard_name' => 'api']);
        $role->givePermissionTo('use-pin-login');

        foreach ([$user1, $user2, $user3] as $user) {
            User_Business::create([
                'user_id' => $user->id,
                'business_id' => $business->id,
            ]);
            $user->assignRole($role);
        }
        $this->givePin($user1, $business, '111111');
        $this->givePin($user2, $business, '222222');
        $this->givePin($user3, $business, '333333');

        $till = $this->pairedTill($business);
        $response1 = $this->pinLogin($till, '111111');
        $response2 = $this->pinLogin($till, '222222');
        $response3 = $this->pinLogin($till, '333333');

        $response1->assertStatus(200);
        $response2->assertStatus(200);
        $response3->assertStatus(200);

        $this->assertEquals($user1->id, $response1->json('user.id'));
        $this->assertEquals($user2->id, $response2->json('user.id'));
        $this->assertEquals($user3->id, $response3->json('user.id'));
    }

    public function test_pin_login_generates_valid_token()
    {
        Permission::firstOrCreate(['name' => 'use-pin-login', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create();

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '123456');

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'cashier', 'guard_name' => 'api']);
        $role->givePermissionTo('use-pin-login');
        $user->assignRole($role);

        $response = $this->pinLogin($this->pairedTill($business), '123456');

        $token = $response->json('token');

        // Use the token to access protected route
        $userResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/user');

        $userResponse->assertStatus(200)
            ->assertJson([
                'id' => $user->id,
                'email' => $user->email,
            ]);
    }

    public function test_user_without_pin_cannot_login_with_pin(): void
    {
        [$business, $user] = $this->businessWithCashier('123456');
        $this->removePin($user, $business);

        $this->pinLogin($this->pairedTill($business), '123456')->assertUnauthorized();
    }

    public function test_user_without_permission_cannot_login_with_pin(): void
    {
        $business = Business::factory()->create();
        $user = User::factory()->create();
        $user->businesses()->attach($business->id, ['is_active' => true]);
        $this->givePin($user, $business, '123456');

        $this->pinLogin($this->pairedTill($business), '123456')
            ->assertForbidden()
            ->assertJson(['message' => 'You do not have permission to use PIN login']);
    }

    public function test_user_with_permission_can_login_with_pin()
    {
        Permission::firstOrCreate(['name' => 'use-pin-login', 'guard_name' => 'api']);

        // Create business and user
        $business = Business::factory()->create();
        $user = User::factory()->create();

        // Associate user with business
        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,

        ]);
        $this->givePin($user, $business, '654321');

        // Create role and assign permission
        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'cashier', 'guard_name' => 'api']);
        $role->givePermissionTo('use-pin-login');
        $user->assignRole($role);

        $response = $this->pinLogin($this->pairedTill($business), '654321');

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Login successful',
                'token_type' => 'Bearer',
            ]);

        $this->assertNotEmpty($response->json('token'));
        $this->assertEquals($user->id, $response->json('user.id'));
    }

    public function test_multiple_users_with_permission_can_use_pin_login()
    {
        Permission::firstOrCreate(['name' => 'use-pin-login', 'guard_name' => 'api']);

        $business = Business::factory()->create();

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $user3 = User::factory()->create();

        // Setup permissions for all users
        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'cashier', 'guard_name' => 'api']);
        $role->givePermissionTo('use-pin-login');

        foreach ([$user1, $user2, $user3] as $user) {
            User_Business::create([
                'user_id' => $user->id,
                'business_id' => $business->id,
            ]);
            $user->assignRole($role);
        }
        $this->givePin($user1, $business, '111111');
        $this->givePin($user2, $business, '222222');
        $this->givePin($user3, $business, '333333');

        $till = $this->pairedTill($business);
        $response1 = $this->pinLogin($till, '111111');
        $response2 = $this->pinLogin($till, '222222');
        $response3 = $this->pinLogin($till, '333333');

        $response1->assertStatus(200);
        $response2->assertStatus(200);
        $response3->assertStatus(200);

        $this->assertEquals($user1->id, $response1->json('user.id'));
        $this->assertEquals($user2->id, $response2->json('user.id'));
        $this->assertEquals($user3->id, $response3->json('user.id'));
    }

    public function test_revoking_permission_prevents_pin_login()
    {
        Permission::firstOrCreate(['name' => 'use-pin-login', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $user = User::factory()->create();

        User_Business::create([
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);
        $this->givePin($user, $business, '123456');

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'cashier', 'guard_name' => 'api']);
        $role->givePermissionTo('use-pin-login');
        $user->assignRole($role);

        // First login should succeed
        $response = $this->pinLogin($this->pairedTill($business), '123456');
        $response->assertStatus(200);

        // Revoke permission by removing role
        $user->removeRole($role);

        // Second login should fail
        $response = $this->pinLogin($this->pairedTill($business), '123456');

        $response->assertStatus(403)
            ->assertJson([
                'message' => 'You do not have permission to use PIN login',
            ]);
    }

    public function test_manager_can_set_pin_for_staff_in_the_same_business()
    {
        [$manager, $business] = $this->pinManagerInNewBusiness();
        $staff = User::factory()->create();
        $staff->businesses()->attach($business->id, ['is_active' => true]);

        $this->actingAs($manager)->postJson('/api/pin/set', [
            'user_id' => $staff->id,
            'pin_code' => '481516',
        ])->assertOk();

        $this->assertHasPin($staff, $business, '481516');
    }

    public function test_manager_cannot_set_pin_for_a_user_in_another_business()
    {
        [$manager] = $this->pinManagerInNewBusiness();
        $outsider = User::factory()->create();
        $theirBusiness = Business::factory()->create();
        $outsider->businesses()->attach($theirBusiness->id, ['is_active' => true]);
        $this->givePin($outsider, $theirBusiness, '111111');

        $this->actingAs($manager)->postJson('/api/pin/set', [
            'user_id' => $outsider->id,
            'pin_code' => '481516',
        ])->assertForbidden();

        $this->assertHasPin($outsider, $theirBusiness, '111111');
    }

    public function test_manager_cannot_remove_pin_for_a_user_in_another_business()
    {
        [$manager] = $this->pinManagerInNewBusiness();
        $outsider = User::factory()->create();
        $theirBusiness = Business::factory()->create();
        $outsider->businesses()->attach($theirBusiness->id, ['is_active' => true]);
        $this->givePin($outsider, $theirBusiness, '111111');

        $this->actingAs($manager)->postJson('/api/pin/remove', [
            'user_id' => $outsider->id,
            'password' => 'password123',
        ])->assertForbidden();

        $this->assertHasPin($outsider, $theirBusiness, '111111');
    }

    public function test_business_owner_can_set_staff_pin_without_the_explicit_permission()
    {
        $owner = User::factory()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $owner->businesses()->attach($business->id, ['is_active' => true]);
        $staff = User::factory()->create();
        $staff->businesses()->attach($business->id, ['is_active' => true]);

        $this->actingAs($owner)->postJson('/api/pin/set', [
            'user_id' => $staff->id,
            'pin_code' => '481516',
        ])->assertOk();
    }

    /**
     * @return array{0: Business, 1: User}
     */
    private function businessWithCashier(string $pin): array
    {
        $business = Business::factory()->create();

        return [$business, $this->cashierIn($business, $pin)];
    }

    private function cashierIn(Business $business, string $pin, ?User $user = null): User
    {
        $user ??= User::factory()->create();
        $user->businesses()->attach($business->id, ['is_active' => true]);
        setPermissionsTeamId($business->id);
        $role = Role::firstOrCreate(['name' => 'till cashier', 'guard_name' => 'api', 'business_id' => $business->id]);
        $role->givePermissionTo('use-pin-login');
        $user->unsetRelation('roles')->assignRole($role);
        $this->givePin($user, $business, $pin);

        return $user;
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function pinManagerInNewBusiness(): array
    {
        Permission::firstOrCreate(['name' => 'manage-pin-codes', 'guard_name' => 'api']);

        $business = Business::factory()->create();
        $manager = User::factory()->create(['password' => Hash::make('password123')]);
        $manager->businesses()->attach($business->id, ['is_active' => true]);

        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'pin manager', 'guard_name' => 'api']);
        $role->givePermissionTo('manage-pin-codes');
        $manager->assignRole($role);

        return [$manager, $business];
    }
}
