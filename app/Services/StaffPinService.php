<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Staff PINs. A PIN belongs to a person in one business (their row in user__businesses), so
 * the same PIN can be used by someone else in another business.
 *
 * Only a keyed fingerprint (HMAC) of the PIN is stored. It can be looked up, which a till
 * needs because it only sends the PIN, and a copy of the database alone does not give the
 * PINs away: with a million possible PINs an ordinary hash would be guessed in seconds, but
 * this one also needs APP_KEY. The business is part of the fingerprint, so equal PINs in two
 * businesses do not look equal.
 *
 * Changing APP_KEY makes every PIN stop working unless the old key is kept in
 * APP_PREVIOUS_KEYS.
 */
class StaffPinService
{
    public function has(User $user, int $businessId): bool
    {
        return $this->membership($user->id, $businessId)->whereNotNull('pin_hash')->exists();
    }

    /**
     * Everyone in the business who has a PIN.
     *
     * @return Collection<int, int> User ids
     */
    public function holderIds(int $businessId): Collection
    {
        return DB::table('user__businesses')
            ->where('business_id', $businessId)
            ->whereNotNull('pin_hash')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id);
    }

    /** Whether this is the person's own PIN in the business. */
    public function matches(User $user, int $businessId, string $pin): bool
    {
        $stored = $this->membership($user->id, $businessId)->where('is_active', true)->value('pin_hash');

        if ($pin === '' || $stored === null) {
            return false;
        }

        foreach ($this->fingerprints($businessId, $pin) as $fingerprint) {
            if (hash_equals($stored, $fingerprint)) {
                return true;
            }
        }

        return false;
    }

    /** The active member of the business whose PIN this is. */
    public function findHolder(int $businessId, string $pin): ?User
    {
        if ($pin === '') {
            return null;
        }

        $userId = DB::table('user__businesses')
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->whereIn('pin_hash', $this->fingerprints($businessId, $pin))
            ->value('user_id');

        return $userId === null ? null : User::query()->find($userId);
    }

    /** Saves the PIN. False when someone else in the business already uses it. */
    public function set(User $user, int $businessId, string $pin): bool
    {
        if ($this->isTaken($businessId, $pin, $user->id)) {
            return false;
        }

        try {
            $this->membership($user->id, $businessId)->update([
                'pin_hash' => self::fingerprint($businessId, $pin, (string) config('app.key')),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function remove(User $user, int $businessId): void
    {
        $this->membership($user->id, $businessId)->update(['pin_hash' => null, 'updated_at' => now()]);
    }

    /** Gives the person a random free PIN and returns it. This is the only time it can be read. */
    public function generate(User $user, int $businessId): string
    {
        for ($i = 0; $i < 100; $i++) {
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            if ($this->set($user, $businessId, $pin)) {
                return $pin;
            }
        }

        throw new \RuntimeException('Unable to find a free PIN after 100 attempts.');
    }

    public static function fingerprint(int $businessId, string $pin, string $appKey): string
    {
        return hash_hmac('sha256', "staff-pin:{$businessId}:{$pin}", $appKey);
    }

    private function isTaken(int $businessId, string $pin, int $exceptUserId): bool
    {
        return DB::table('user__businesses')
            ->where('business_id', $businessId)
            ->where('user_id', '!=', $exceptUserId)
            ->whereIn('pin_hash', $this->fingerprints($businessId, $pin))
            ->exists();
    }

    /**
     * The PIN's fingerprint under the current key, then under any earlier ones.
     *
     * @return list<string>
     */
    private function fingerprints(int $businessId, string $pin): array
    {
        $keys = array_filter([config('app.key'), ...(array) config('app.previous_keys', [])]);

        return array_values(array_map(
            fn (string $key): string => self::fingerprint($businessId, $pin, $key),
            $keys,
        ));
    }

    private function membership(int $userId, int $businessId): Builder
    {
        return DB::table('user__businesses')->where('user_id', $userId)->where('business_id', $businessId);
    }
}
