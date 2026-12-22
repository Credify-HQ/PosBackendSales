<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StaffPinService;
use App\Support\PinAttempts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffPinController extends Controller
{
    /**
     * Checks the signed-in person's own PIN before a stock change is sent,
     * so the PIN box can say "Wrong PIN" straight away.
     */
    public function check(Request $request, StaffPinService $pins): JsonResponse
    {
        $request->validate(['pin' => ['required', 'string', 'max:12']]);

        $user = $request->user();
        $businessId = (int) $request->current_business_id;
        if (! $pins->has($user, $businessId)) {
            return response()->json([
                'message' => 'You have no PIN yet. Ask the owner to set your PIN.',
                'code' => 'pin_not_set',
            ], 422);
        }

        $attempts = PinAttempts::forUser($user->id);
        if ($refusal = $attempts->refusal()) {
            return $refusal;
        }

        if (! $pins->matches($user, $businessId, trim((string) $request->input('pin')))) {
            $attempts->wrong();

            return response()->json(['message' => 'Wrong PIN.', 'code' => 'pin_wrong'], 422);
        }

        $attempts->right();

        return response()->json(['ok' => true]);
    }
}
