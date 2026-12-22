<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\LimitTillSession;
use App\Models\BranchAuthorization;
use App\Models\Business;
use App\Models\DeviceGroup;
use App\Models\DeviceRegistration;
use App\Models\User;
use App\Services\AccessProfileService;
use App\Services\ProfileImageService;
use App\Services\RoleAuthorityService;
use App\Services\StaffPinService;
use App\Services\TillPairingService;
use App\Support\PinAttempts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

class AuthenticationController extends Controller
{
    /**
     * Resolve Spatie team foreign key column (used as business id).
     */
    public function getBusinessDetailsWithBranchAuthorization(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'auth_code' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $branchAuthorization = $this->branchAuthorization($request);
        if ($branchAuthorization instanceof JsonResponse) {
            return $branchAuthorization;
        }

        return response()->json([
            'message' => 'Business details with branch authorization',
            'business' => $branchAuthorization->business,
            'branch' => $branchAuthorization->branch,
            // Groups a POS terminal on this branch can join during setup
            'device_groups' => DeviceGroup::query()
                ->availableForBranch($branchAuthorization->business_id, $branchAuthorization->branch_id)
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'branch_id']),
        ]);
    }

    /**
     * Put a registered POS terminal in a device group (or take it out with group_id null),
     * authorised by a valid branch setup code. Used from the POS admin settings.
     */
    public function setDeviceGroupWithBranchAuthorization(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'auth_code' => ['required', 'string'],
            'device_id' => ['required', 'string', 'max:50'],
            'group_id' => ['nullable', 'integer'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $branchAuthorization = $this->branchAuthorization($request);
        if ($branchAuthorization instanceof JsonResponse) {
            return $branchAuthorization;
        }

        $device = DeviceRegistration::query()
            ->where('business_id', $branchAuthorization->business_id)
            ->where('device_id', $request->device_id)
            ->first();

        if (! $device) {
            return response()->json([
                'message' => 'This computer is not registered yet. Sign in on it once, then try again.',
            ], 404);
        }

        $groupId = $request->input('group_id');
        if ($groupId !== null) {
            $group = DeviceGroup::query()
                ->availableForBranch($branchAuthorization->business_id, $branchAuthorization->branch_id)
                ->find((int) $groupId);

            if (! $group) {
                return response()->json([
                    'message' => 'Validation error',
                    'errors' => ['group_id' => ['Group not found for this branch']],
                ], 422);
            }
        }

        $device->group_id = $groupId !== null ? (int) $groupId : null;
        $device->save();

        return response()->json([
            'message' => 'Device group updated',
            'device' => $device->fresh()->load('group:id,name,code,branch_id'),
        ]);
    }

    /**
     * Register a cashier terminal device using a valid branch authorization code (no Sanctum session).
     * Used once during POS Cashier onboarding before PIN login.
     */
    public function registerCashierDeviceWithBranchAuthorization(Request $request, TillPairingService $tills)
    {
        $validator = Validator::make($request->all(), [
            'auth_code' => ['required', 'string'],
            'device_id' => ['required', 'string', 'max:50'],
            'device_name' => ['required', 'string', 'max:100'],
            'device_type' => ['nullable', 'in:web,desktop,mobile,tablet'],
            'os' => ['nullable', 'string', 'max:50'],
            'app_version' => ['nullable', 'string', 'max:20'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $branchAuthorization = $this->branchAuthorization($request);
        if ($branchAuthorization instanceof JsonResponse) {
            return $branchAuthorization;
        }

        $businessId = (int) $branchAuthorization->business_id;
        $validatedDeviceType = $request->input('device_type', 'desktop');

        $existing = DeviceRegistration::query()->where('device_id', $request->device_id)->first();

        if ($existing) {
            if ((int) $existing->business_id !== $businessId) {
                return response()->json([
                    'message' => 'This device is already registered to another business',
                ], 409);
            }

            $existing->update([
                'branch_id' => $branchAuthorization->branch_id,
                'user_id' => $branchAuthorization->user_id,
                'device_name' => $request->device_name,
                'device_type' => $validatedDeviceType,
                'os' => $request->input('os') ?? $existing->os,
                'app_version' => $request->input('app_version') ?? $existing->app_version,
                'ip_address' => $request->ip(),
                'last_seen_at' => now(),
                'status' => 'active',
            ]);

            return response()->json([
                'message' => 'Device already registered; updated',
                'till_key' => $tills->pair($existing),
                'device' => $existing->fresh(),
                'business' => $branchAuthorization->business,
                'branch' => $branchAuthorization->branch,
            ], 200);
        }

        $device = DeviceRegistration::create([
            'device_id' => $request->device_id,
            'business_id' => $branchAuthorization->business_id,
            'branch_id' => $branchAuthorization->branch_id,
            'user_id' => $branchAuthorization->user_id,
            'device_name' => $request->device_name,
            'device_type' => $validatedDeviceType,
            'os' => $request->input('os') ?? 'desktop',
            'app_version' => $request->app_version,
            'ip_address' => $request->ip(),
            'status' => 'active',
            'last_seen_at' => now(),
            'capabilities' => [],
            'metadata' => [],
        ]);

        return response()->json([
            'message' => 'Device registered',
            // The till keeps this and sends it with every PIN. It is not shown again.
            'till_key' => $tills->pair($device),
            'device' => $device,
            'business' => $branchAuthorization->business,
            'branch' => $branchAuthorization->branch,
        ], 201);
    }

    public function register(Request $request)
    {
        $data = $request->all();

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'profile_image' => ['nullable', 'image', 'max:2048'],
        ];

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $profileImagePath = null;
        if ($request->hasFile('profile_image')) {
            $profileImagePath = app(ProfileImageService::class)->store($request->file('profile_image'));
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'profile_image' => $profileImagePath,
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Registration successful',
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'profile_image' => $user->profile_image,
                'profile_image_url' => $user->profile_image_url,
            ],
        ], 201);
    }

    public function login(Request $request)
    {
        $data = $request->all();

        $validator = Validator::make($data, [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json([
                'message' => 'Invalid credentials',
            ], 401);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        $businesses = app(AccessProfileService::class)->forUser($user);
        $default = $businesses->first();

        return response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'profile_image' => $user->profile_image,
                'profile_image_url' => $user->profile_image_url,
            ],
            'businesses' => $businesses,
            // Backwards compatibility (default business)
            'business' => $default['business'] ?? null,
            'branches' => $default['branches'] ?? [],
            'roles' => $default['roles'] ?? [],
        ]);
    }

    /**
     * Sign in with a 6-digit PIN on a paired till.
     *
     * The PIN is only looked for in the business the till belongs to, and the sign-in only
     * opens that business. Needs the 'use-pin-login' permission there.
     */
    public function pinLogin(Request $request, StaffPinService $pins, TillPairingService $tills): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'pin_code' => ['required', 'string', 'size:6', 'regex:/^[0-9]{6}$/'],
            'device_id' => ['nullable', 'string', 'max:50'],
            'till_key' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Apps from before tills had to say who they are
        if (! $request->filled('device_id')) {
            return response()->json([
                'message' => 'Update this app to sign in with a PIN. Until then, sign in with your email.',
                'code' => 'app_update_needed',
            ], 426);
        }

        $till = $tills->find($request->device_id, $request->till_key);
        if (! $till) {
            return response()->json([
                'message' => 'This till is not paired with a business. Ask a manager for a till setup code and pair it.',
                'code' => 'till_not_paired',
            ], 403);
        }

        $attempts = PinAttempts::forTill($till->id);
        if ($refusal = $attempts->refusal()) {
            return $refusal;
        }

        $user = $pins->findHolder((int) $till->business_id, $request->pin_code);
        if (! $user) {
            $attempts->wrong();

            return response()->json([
                'message' => 'Invalid PIN code',
            ], 401);
        }

        $user->limitToBusiness((int) $till->business_id);
        setPermissionsTeamId($till->business_id);
        if (! $user->hasPermissionTo('use-pin-login')) {
            $attempts->wrong();

            return response()->json([
                'message' => 'You do not have permission to use PIN login',
            ], 403);
        }

        $attempts->right();
        $newTillKey = $tills->giveMissingKey($till);

        $token = $user->createToken('till', [LimitTillSession::ability((int) $till->business_id)])->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'profile_image' => $user->profile_image,
                'profile_image_url' => $user->profile_image_url,
            ],
            'businesses' => app(AccessProfileService::class)->forUser($user),
            // Only the first time, for a till paired before tills had keys. The till keeps it.
            ...($newTillKey === null ? [] : ['till_key' => $newTillKey]),
        ]);
    }

    /**
     * What the signed-in person can do now, so the apps can follow role changes
     * without a new sign-in.
     */
    public function access(Request $request): JsonResponse
    {
        return response()->json([
            'data' => app(AccessProfileService::class)->forUser($request->user()),
        ]);
    }

    /**
     * Set or update a user's PIN code in the current business (X-Business-Id)
     * Requires 'manage-pin-codes' permission (or user setting their own PIN)
     * Password required only when setting your own PIN
     */
    public function setPin(Request $request, StaffPinService $pins)
    {
        $authenticatedUser = $request->user();
        $isSettingOwnPin = $request->user_id == $authenticatedUser->id;

        // Validation rules - password only required when setting your own PIN
        $rules = [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'pin_code' => ['required', 'string', 'size:6', 'regex:/^[0-9]{6}$/'],
        ];

        if ($isSettingOwnPin) {
            $rules['password'] = ['required', 'string'];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $targetUser = User::findOrFail($request->user_id);
        [$business, $refusal] = $this->pinBusiness($request, $authenticatedUser, $targetUser, needsPermission: ! $isSettingOwnPin);
        if ($refusal) {
            return $refusal;
        }

        // Verify password only when setting your own PIN
        if ($isSettingOwnPin && ! Hash::check($request->password, $authenticatedUser->password)) {
            return response()->json([
                'message' => 'Invalid password',
            ], 401);
        }

        $attempts = PinAttempts::forChoosing($authenticatedUser->id);
        if ($refusal = $attempts->refusal()) {
            return $refusal;
        }

        if (! $pins->set($targetUser, $business->id, $request->pin_code)) {
            $attempts->wrong();

            return response()->json([
                'message' => 'This PIN can\'t be used here. Choose a different one.',
                'code' => 'pin_taken',
            ], 422);
        }

        return response()->json([
            'message' => 'PIN code set successfully',
        ]);
    }

    /**
     * Remove a user's PIN code in the current business (X-Business-Id)
     * Requires 'manage-pin-codes' permission
     */
    public function removePin(Request $request, StaffPinService $pins)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $authenticatedUser = $request->user();

        $targetUser = User::findOrFail($request->user_id);
        [$business, $refusal] = $this->pinBusiness($request, $authenticatedUser, $targetUser, needsPermission: true);
        if ($refusal) {
            return $refusal;
        }

        // Verify password before allowing PIN removal
        if (! Hash::check($request->password, $authenticatedUser->password)) {
            return response()->json([
                'message' => 'Invalid password',
            ], 401);
        }

        $pins->remove($targetUser, $business->id);

        return response()->json([
            'message' => 'PIN code removed successfully',
        ]);
    }

    /**
     * Update the authenticated user's profile (name, profile image).
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $data = $request->all();

        $rules = [
            'name' => ['sometimes', 'string', 'max:255'],
            'profile_image' => ['nullable', 'image', 'max:2048'],
        ];

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($request->hasFile('profile_image')) {
            $user->profile_image = app(ProfileImageService::class)->replace(
                $user->profile_image,
                $request->file('profile_image')
            );
        }

        if (array_key_exists('name', $data)) {
            $user->name = $data['name'];
        }

        $user->save();

        return response()->json([
            'message' => 'Profile updated',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'profile_image' => $user->profile_image,
                'profile_image_url' => $user->profile_image_url,
            ],
        ]);
    }

    /**
     * The business a PIN is being changed in: the one in X-Business-Id, or the only one the
     * two people share. A PIN counts in one business, so only the access there matters.
     *
     * @return array{0: ?Business, 1: ?JsonResponse} The business, or why the PIN may not be changed
     */
    private function pinBusiness(Request $request, User $actor, User $target, bool $needsPermission): array
    {
        $refuse = fn (string $message, int $status = 403): array => [null, response()->json(['message' => $message], $status)];

        $shared = $actor->businesses()
            ->wherePivot('is_active', true)
            ->whereIn('businesses.id', $target->businesses()->select('businesses.id'))
            ->get();

        $askedId = $request->header('X-Business-Id') ?? $request->input('business_id');
        if (! filled($askedId) && $shared->count() > 1) {
            return $refuse('Choose the business this PIN is for', 400);
        }

        $business = filled($askedId) ? $shared->firstWhere('id', (int) $askedId) : $shared->first();
        if (! $business) {
            return $refuse($needsPermission ? 'You do not have permission to manage PIN codes' : 'You do not work in this business');
        }

        if ($needsPermission) {
            setPermissionsTeamId($business->id);
            if (! $actor->hasPermissionTo('manage-pin-codes')) {
                return $refuse('You do not have permission to manage PIN codes');
            }
            if ($reason = app(RoleAuthorityService::class)->refuseUser($actor, $business, $target, 'manage-pin-codes')) {
                return $refuse($reason);
            }
        }

        return [$business, null];
    }

    /** Finds the setup code. Someone who keeps sending wrong codes has to wait. */
    private function branchAuthorization(Request $request): BranchAuthorization|JsonResponse
    {
        $key = 'till-setup-code:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, (int) config('staff_pin.max_setup_code_attempts', 10))) {
            return response()->json([
                'message' => 'Too many wrong setup codes. Wait a minute and try again.',
            ], 429);
        }

        $authorization = BranchAuthorization::with(['business', 'branch'])
            ->where('auth_code', $request->auth_code)
            ->where('expires_at', '>', now())
            ->first();

        if (! $authorization) {
            RateLimiter::hit($key, 60);

            return response()->json([
                'message' => 'Invalid or expired auth code',
            ], 401);
        }

        return $authorization;
    }
}
