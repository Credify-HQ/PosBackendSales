<?php

namespace Tests\Traits;

use App\Models\Business;
use App\Models\DeviceRegistration;
use App\Models\User;
use App\Services\StaffPinService;
use App\Services\TillPairingService;
use Illuminate\Testing\TestResponse;

trait UsesStaffPins
{
    /** The person must already be a member of the business. */
    protected function givePin(User $user, Business $business, string $pin): void
    {
        $this->assertTrue(app(StaffPinService::class)->set($user, $business->id, $pin), 'The PIN is taken');
        $this->assertHasPin($user, $business, $pin);
    }

    protected function removePin(User $user, Business $business): void
    {
        app(StaffPinService::class)->remove($user, $business->id);
    }

    protected function assertHasPin(User $user, Business $business, string $pin): void
    {
        $this->assertTrue(app(StaffPinService::class)->matches($user, $business->id, $pin));
    }

    protected function assertHasNoPin(User $user, Business $business): void
    {
        $this->assertFalse(app(StaffPinService::class)->has($user, $business->id));
    }

    /**
     * A till of the business.
     *
     * @return array{device_id: string, till_key: string}
     */
    protected function pairedTill(Business $business): array
    {
        $till = DeviceRegistration::factory()->create(['business_id' => $business->id, 'status' => 'active']);

        return ['device_id' => $till->device_id, 'till_key' => app(TillPairingService::class)->pair($till)];
    }

    /** @param array{device_id: string, till_key: string} $till */
    protected function pinLogin(array $till, string $pin): TestResponse
    {
        return $this->postJson('/api/pin-login', ['pin_code' => $pin] + $till);
    }
}
