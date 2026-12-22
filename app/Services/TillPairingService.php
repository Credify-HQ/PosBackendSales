<?php

namespace App\Services;

use App\Models\DeviceRegistration;
use Illuminate\Support\Str;

/**
 * Proves that a PIN sign-in comes from a till of the business. Pairing a till gives it a
 * secret key, and the till sends the key with every PIN. The device id is not enough on its
 * own, because staff can see the ids of all tills.
 */
class TillPairingService
{
    /** Pairs the till and returns its new key. A key it had before stops working. */
    public function pair(DeviceRegistration $till): string
    {
        $key = Str::random(64);
        $till->forceFill(['till_key_hash' => $this->hash($key), 'till_paired_at' => now()])->save();

        return $key;
    }

    /**
     * Lets a till sign staff in without a setup code. Its key is given out at the first
     * correct PIN. Only for tills added by someone who could also create a setup code.
     */
    public function trust(DeviceRegistration $till): void
    {
        $till->forceFill(['till_paired_at' => now()])->save();
    }

    /** The paired till with this id and key, or null. */
    public function find(string $deviceId, ?string $key): ?DeviceRegistration
    {
        $till = DeviceRegistration::query()->where('device_id', $deviceId)->first();

        if (! $till || $till->till_paired_at === null || $till->status !== 'active') {
            return null;
        }

        if ($till->till_key_hash !== null && ! hash_equals($till->till_key_hash, $this->hash((string) $key))) {
            return null;
        }

        return $till;
    }

    /**
     * Gives a till that was paired before keys existed its key, once. Null when it has one.
     */
    public function giveMissingKey(DeviceRegistration $till): ?string
    {
        $key = Str::random(64);
        $given = DeviceRegistration::query()
            ->whereKey($till->id)
            ->whereNull('till_key_hash')
            ->update(['till_key_hash' => $this->hash($key)]);

        return $given === 1 ? $key : null;
    }

    /** The key is long and random, so a plain hash of it can't be guessed. */
    private function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
