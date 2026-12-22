<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Counts wrong PINs for one till or one person. It is never counted for a whole business, so
 * nobody can lock a shop out by typing wrong PINs at one till.
 */
class PinAttempts
{
    private function __construct(private readonly string $key) {}

    public static function forTill(int $deviceRegistrationId): self
    {
        return new self('pin-login:till:'.$deviceRegistrationId);
    }

    /** A signed-in person confirming with their own PIN. */
    public static function forUser(int $userId): self
    {
        return new self('staff-pin:'.$userId);
    }

    /** A cashier's device asking for a manager's PIN. */
    public static function forManagerApproval(int $cashierId): self
    {
        return new self('manager-pin:'.$cashierId);
    }

    /** Someone choosing a new PIN. A refusal tells them the PIN is a colleague's. */
    public static function forChoosing(int $userId): self
    {
        return new self('choose-pin:'.$userId);
    }

    /** The answer to send while this till or person has to wait, or null when they may try. */
    public function refusal(): ?JsonResponse
    {
        $wait = max(
            RateLimiter::tooManyAttempts($this->key, (int) config('staff_pin.max_attempts', 5))
                ? RateLimiter::availableIn($this->key) : 0,
            RateLimiter::tooManyAttempts($this->hourKey(), (int) config('staff_pin.max_attempts_per_hour', 30))
                ? RateLimiter::availableIn($this->hourKey()) : 0,
        );

        if ($wait <= 0) {
            return null;
        }

        $minutes = (int) ceil($wait / 60);

        return response()->json([
            'message' => 'Too many wrong PINs. Wait '.($minutes <= 1 ? 'a minute' : $minutes.' minutes').' and try again.',
            'code' => 'pin_locked',
            'retry_after' => $wait,
        ], 429);
    }

    public function wrong(): void
    {
        RateLimiter::hit($this->key, 60);
        RateLimiter::hit($this->hourKey(), 3600);
    }

    /** Clears the short wait only. See max_attempts_per_hour. */
    public function right(): void
    {
        RateLimiter::clear($this->key);
    }

    private function hourKey(): string
    {
        return $this->key.':hour';
    }
}
