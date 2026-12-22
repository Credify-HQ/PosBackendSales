<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchAuthorization;
use App\Models\Business;
use App\Models\DeviceRegistration;
use App\Models\User;
use App\Services\StaffPinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffPinPerBusinessTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private Business $rival;

    private User $ada;

    private User $bola;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Business::factory()->create(['name' => 'Shop']);
        $this->rival = Business::factory()->create(['name' => 'Rival']);
        $this->ada = $this->cashier($this->shop, '123456');
        $this->bola = $this->cashier($this->rival, '654321');
    }

    public function test_two_businesses_can_use_the_same_pin(): void
    {
        $chidi = $this->cashier($this->rival, '123456');

        $this->pinLogin($this->pairedTill($this->shop), '123456')->assertOk()->assertJsonPath('user.id', $this->ada->id);
        $this->pinLogin($this->pairedTill($this->rival), '123456')->assertOk()->assertJsonPath('user.id', $chidi->id);
    }

    public function test_a_pin_from_another_business_is_refused_at_the_till(): void
    {
        $this->pinLogin($this->pairedTill($this->shop), '654321')->assertUnauthorized();
    }

    public function test_a_deactivated_person_cannot_sign_in(): void
    {
        $this->shop->users()->updateExistingPivot($this->ada->id, ['is_active' => false]);

        $this->pinLogin($this->pairedTill($this->shop), '123456')->assertUnauthorized();
    }

    public function test_an_old_app_is_told_to_update(): void
    {
        $this->postJson('/api/pin-login', ['pin_code' => '123456'])
            ->assertStatus(426)
            ->assertJsonPath('code', 'app_update_needed');
    }

    public function test_only_a_paired_till_with_its_own_key_is_accepted(): void
    {
        $till = $this->pairedTill($this->shop);
        $refused = [
            ['device_id' => 'made-up', 'till_key' => 'made-up'],
            ['device_id' => $till['device_id'], 'till_key' => 'made-up'],
            ['device_id' => $till['device_id']],
        ];
        foreach ($refused as $sent) {
            $this->postJson('/api/pin-login', ['pin_code' => '123456'] + $sent)
                ->assertForbidden()
                ->assertJsonPath('code', 'till_not_paired');
        }

        DeviceRegistration::query()->where('device_id', $till['device_id'])->update(['status' => 'blocked']);
        $this->pinLogin($till, '123456')->assertForbidden()->assertJsonPath('code', 'till_not_paired');
    }

    public function test_pairing_with_a_setup_code_gives_a_key_and_ends_the_old_one(): void
    {
        $code = $this->setupCode($this->shop);
        $pair = fn (): string => $this->postJson('/api/register-cashier-device', [
            'auth_code' => $code, 'device_id' => 'till-1', 'device_name' => 'Till 1',
        ])->assertSuccessful()->assertJsonMissingPath('device.till_key_hash')->json('till_key');

        $first = $pair();
        $second = $pair();

        $this->pinLogin(['device_id' => 'till-1', 'till_key' => $first], '123456')->assertForbidden();
        $this->pinLogin(['device_id' => 'till-1', 'till_key' => $second], '123456')->assertOk();
    }

    public function test_a_till_paired_before_the_change_gets_its_key_once(): void
    {
        DeviceRegistration::factory()->create([
            'business_id' => $this->shop->id, 'device_id' => 'old-till', 'status' => 'active',
        ])->forceFill(['till_paired_at' => now()])->save();

        $this->postJson('/api/pin-login', ['pin_code' => '000000', 'device_id' => 'old-till'])
            ->assertUnauthorized()->assertJsonMissingPath('till_key');

        $key = $this->postJson('/api/pin-login', ['pin_code' => '123456', 'device_id' => 'old-till'])->assertOk()->json('till_key');

        $this->postJson('/api/pin-login', ['pin_code' => '123456', 'device_id' => 'old-till'])->assertForbidden();
        $this->pinLogin(['device_id' => 'old-till', 'till_key' => $key], '123456')->assertOk()->assertJsonMissingPath('till_key');
    }

    public function test_a_device_added_by_a_cashier_needs_a_setup_code_first(): void
    {
        $cashier = $this->cashier($this->shop, '222222', ['sync data']);
        $manager = $this->cashier($this->shop, '333333', ['sync data', 'manage-branches']);

        foreach ([[$cashier, 'from-home', 403], [$manager, 'from-manager', 200]] as [$user, $deviceId, $status]) {
            $this->actingAs($user)->postJson('/api/sync/register-device', [
                'device_id' => $deviceId, 'device_name' => $deviceId, 'device_type' => 'desktop',
            ], ['X-Business-Id' => $this->shop->id])->assertCreated();
            $this->postJson('/api/pin-login', ['pin_code' => '123456', 'device_id' => $deviceId])->assertStatus($status);
        }
    }

    public function test_wrong_pins_block_that_till_only(): void
    {
        $till = $this->pairedTill($this->shop);
        for ($i = 0; $i < 5; $i++) {
            $this->pinLogin($till, '000000')->assertUnauthorized();
        }

        $this->pinLogin($till, '123456')->assertStatus(429)->assertJsonPath('code', 'pin_locked');
        $this->pinLogin($this->pairedTill($this->shop), '123456')->assertOk();

        $this->travel(61)->seconds();
        $this->pinLogin($till, '123456')->assertOk();
    }

    public function test_signing_in_between_guesses_does_not_allow_endless_guessing(): void
    {
        $till = $this->pairedTill($this->shop);
        for ($i = 0; $i < 30; $i++) {
            $this->pinLogin($till, '000000')->assertUnauthorized();
            if ($i % 4 === 3) {
                $this->pinLogin($till, '123456')->assertOk();
            }
        }

        $this->pinLogin($till, '123456')->assertStatus(429);
        $this->travel(2)->minutes();
        $this->pinLogin($till, '123456')->assertStatus(429);
        $this->travel(1)->hours();
        $this->pinLogin($till, '123456')->assertOk();
    }

    public function test_wrong_setup_codes_are_limited(): void
    {
        $code = $this->setupCode($this->shop);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/business-details-with-branch-auth', ['auth_code' => 'wrong'])->assertUnauthorized();
        }

        $this->postJson('/api/business-details-with-branch-auth', ['auth_code' => $code])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson('/api/business-details-with-branch-auth', ['auth_code' => $code])->assertOk();
    }

    public function test_a_pin_sign_in_only_opens_the_business_of_the_till(): void
    {
        // Ada owns the rival business too, which must stay closed to whoever has her shop PIN.
        $this->rival->update(['owner_id' => $this->ada->id]);
        $this->ada->businesses()->attach($this->rival->id, ['is_active' => true]);

        $login = $this->pinLogin($this->pairedTill($this->shop), '123456')->assertOk()->assertJsonCount(1, 'businesses');
        $pin = ['Authorization' => 'Bearer '.$login->json('token')];
        $email = ['Authorization' => 'Bearer '.$this->ada->createToken('auth_token')->plainTextToken];

        $as = function (array $token, string $method, string $url, array $body = [], array $headers = []) {
            Auth::forgetGuards();
            app()->forgetInstance('current_business_id');

            return $this->json($method, $url, $body, $token + $headers);
        };

        $as($pin, 'GET', '/api/my-access')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.business.id', $this->shop->id);
        $this->assertSame([$this->shop->id], collect($as($pin, 'GET', '/api/businesses')->assertOk()->json('data'))->pluck('id')->all());
        $as($pin, 'GET', '/api/branches', [], ['X-Business-Id' => $this->shop->id])->assertOk();

        $rival = ['X-Business-Id' => $this->rival->id];
        $as($pin, 'GET', '/api/branches', [], $rival)->assertForbidden()->assertJsonPath('code', 'till_session');
        $as($pin, 'GET', "/api/branches?business_id={$this->rival->id}")->assertForbidden();
        $as($pin, 'GET', "/api/businesses/{$this->rival->id}")->assertForbidden();
        $as($pin, 'PUT', "/api/businesses/{$this->rival->id}", ['name' => 'Taken'], ['X-Business-Id' => $this->shop->id])->assertForbidden();
        $as($pin, 'DELETE', "/api/businesses/{$this->rival->id}")->assertForbidden();
        $as($pin, 'POST', '/api/businesses', ['name' => 'New'])->assertForbidden();
        $as($pin, 'PUT', '/api/user', ['name' => 'New'])->assertForbidden();

        $as($email, 'GET', '/api/my-access')->assertOk()->assertJsonCount(2, 'data');
        $as($email, 'GET', '/api/branches', [], $rival)->assertOk();
    }

    public function test_the_stored_pin_cannot_be_read_or_compared_between_businesses(): void
    {
        $this->cashier($this->rival, '123456');

        $this->assertFalse(Schema::hasColumn('users', 'pin_code'));
        $stored = DB::table('user__businesses')->whereNotNull('pin_hash')->pluck('pin_hash');
        $this->assertCount(3, $stored->unique());
        $this->assertNotContains('123456', $stored);
        $this->assertNotContains(hash('sha256', '123456'), $stored);
    }

    public function test_a_pin_still_works_after_the_app_key_is_replaced_and_the_old_one_kept(): void
    {
        config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->pinLogin($this->pairedTill($this->shop), '123456')->assertOk();
        $newcomer = User::factory()->create();
        $newcomer->businesses()->attach($this->shop->id, ['is_active' => true]);
        $this->assertFalse(app(StaffPinService::class)->set($newcomer, $this->shop->id, '123456'));
    }

    public function test_someone_in_two_businesses_has_a_pin_in_each(): void
    {
        $this->ada->update(['password' => Hash::make('password123')]);
        $this->ada->businesses()->attach($this->rival->id, ['is_active' => true]);
        $body = ['user_id' => $this->ada->id, 'pin_code' => '777777', 'password' => 'password123'];

        $this->actingAs($this->ada)->postJson('/api/pin/set', $body)->assertStatus(400);
        $this->actingAs($this->ada)->postJson('/api/pin/set', $body, ['X-Business-Id' => $this->rival->id])->assertOk();

        $this->assertHasPin($this->ada, $this->shop, '123456');
        $this->assertHasPin($this->ada, $this->rival, '777777');
    }

    public function test_someone_choosing_pins_cannot_keep_testing_for_a_colleagues_pin(): void
    {
        $this->ada->update(['password' => Hash::make('password123')]);
        $this->cashier($this->shop, '222222');
        $body = ['user_id' => $this->ada->id, 'pin_code' => '222222', 'password' => 'password123'];

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->ada)->postJson('/api/pin/set', $body)->assertStatus(422);
        }
        $this->actingAs($this->ada)->postJson('/api/pin/set', $body)->assertStatus(429);
    }

    public function test_the_migration_keeps_everyones_pin_and_removes_the_readable_one(): void
    {
        $migration = require database_path('migrations/2026_12_22_190000_keep_staff_pins_per_business.php');
        $migration->down();

        $this->ada->businesses()->attach($this->rival->id, ['is_active' => true]);
        $twin = User::factory()->create();
        $twin->businesses()->attach($this->shop->id, ['is_active' => true]);
        DB::table('users')->where('id', $this->ada->id)->update(['pin_code' => '012345']);
        DB::table('users')->where('id', $this->bola->id)->update(['pin_code' => '654321']);
        DB::table('users')->where('id', $twin->id)->update(['pin_code' => '012345']);
        DeviceRegistration::factory()->create(['business_id' => $this->shop->id, 'device_id' => 'old-till', 'status' => 'active']);

        $migration->up();
        $migration->up();

        $this->assertFalse(Schema::hasColumn('users', 'pin_code'));
        $this->assertHasPin($this->ada, $this->shop, '012345');
        $this->assertHasPin($this->ada, $this->rival, '012345');
        $this->assertHasPin($this->bola, $this->rival, '654321');
        $this->assertHasNoPin($twin, $this->shop);
        $this->postJson('/api/pin-login', ['pin_code' => '012345', 'device_id' => 'old-till'])
            ->assertOk()->assertJsonPath('user.id', $this->ada->id);
    }

    /** @param list<string> $extra */
    private function cashier(Business $business, string $pin, array $extra = []): User
    {
        $user = User::factory()->create();
        $user->businesses()->attach($business->id, ['is_active' => true]);
        setPermissionsTeamId($business->id);
        $role = Role::create(['name' => 'till '.$user->id, 'guard_name' => 'api', 'business_id' => $business->id]);
        $role->givePermissionTo(['use-pin-login', 'view-branches', ...$extra]);
        $user->assignRole($role);
        $this->givePin($user, $business, $pin);

        return $user;
    }

    private function setupCode(Business $business): string
    {
        $branch = Branch::create(['business_id' => $business->id, 'name' => 'Main', 'code' => 'MAIN', 'address' => 'x']);
        BranchAuthorization::create([
            'user_id' => $this->ada->id, 'business_id' => $business->id, 'branch_id' => $branch->id,
            'auth_code' => '246810', 'expires_at' => now()->addMinutes(15),
        ]);

        return '246810';
    }
}
