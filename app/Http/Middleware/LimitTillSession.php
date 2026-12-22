<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * A PIN sign-in only opens the business the till belongs to, also for a person who works in
 * several. Its token carries the business as an ability. Email sign-ins are not limited.
 */
class LimitTillSession
{
    private const ABILITY = 'business:';

    public static function ability(int $businessId): string
    {
        return self::ABILITY.$businessId;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $businessId = $this->tokenBusiness($request);
        if ($businessId === null) {
            return $next($request);
        }

        $request->user()->limitToBusiness($businessId);

        $asked = [$request->header('X-Business-Id'), $request->input('business_id'), $request->input('current_business_id')];
        if ($request->is('api/businesses/*')) {
            $asked[] = $request->segment(3);
        }
        $elsewhere = collect($asked)->contains(fn ($id): bool => filled($id) && (string) $id !== (string) $businessId);

        // Creating a business and editing the account itself reach further than this one business.
        $account = $request->is('api/businesses', 'api/user') && ! $request->isMethodSafe();

        if ($elsewhere || $account) {
            return response()->json([
                'message' => 'You signed in with a PIN, which only opens this till\'s business. Sign in with your email to do this.',
                'code' => 'till_session',
            ], 403);
        }

        return $next($request);
    }

    private function tokenBusiness(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return null;
        }

        foreach ($token->abilities ?? [] as $ability) {
            if (str_starts_with($ability, self::ABILITY)) {
                return (int) substr($ability, strlen(self::ABILITY));
            }
        }

        return null;
    }
}
