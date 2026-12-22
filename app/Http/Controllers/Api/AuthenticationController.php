<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchAuthorization;
use App\Models\DeviceGroup;
use App\Models\DeviceRegistration;
use App\Models\User;
use App\Services\AccessProfileService;
use App\Services\ProfileImageService;
use App\Services\RoleAuthorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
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

        $branchAuthorization = BranchAuthorization::with(['business', 'branch'])
            ->where('auth_code', $request->auth_code)
            ->where('expires_at', '>', now())
            ->first();

        if (! $branchAuthorization) {
            return response()->json([
                'message' => 'Invalid or expired auth code',
            ], 401);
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

        $branchAuthorization = BranchAuthorization::query()
            ->where('auth_code', $request->auth_code)
            ->where('expires_at', '>', now())
            ->first();

        if (! $branchAuthorization) {
            return response()->json([
                'message' => 'Invalid or expired auth code',
            ], 401);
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
    public function registerCashierDeviceWithBranchAuthorization(Request $request)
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

        $branchAuthorization = BranchAuthorization::with(['business', 'branch'])
            ->where('auth_code', $request->auth_code)
            ->where('expires_at', '>', now())
            ->first();

        if (! $branchAuthorization) {
            return response()->json([
                'message' => 'Invalid or expired auth code',
            ], 401);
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
     * Fast login with 6-digit PIN code
     * Only users with 'use-pin-login' permission can use this feature
     */
    public function pinLogin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pin_code' => ['required', 'string', 'size:6', 'regex:/^[0-9]{6}$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }
        $user = User::where('pin_code', $request->pin_code)->first();

        if (! $user) {
            return response()->json([
                'message' => 'Invalid PIN code',
            ], 401);
        }

        // Check if user has permission to use PIN login in ANY business
        $hasPermission = false;
        $activeBusinesses = $user->businesses()->wherePivot('is_active', true)->get();
        foreach ($activeBusinesses as $business) {
            setPermissionsTeamId($business->id);
            if ($user->hasPermissionTo('use-pin-login')) {
                $hasPermission = true;
                break;
            }
        }

        if (! $hasPermission) {
            return response()->json([
                'message' => 'You do not have permission to use PIN login',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        $businesses = app(AccessProfileService::class)->forUser($user);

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
     * Set or update PIN code for a user
     * Requires 'manage-pin-codes' permission (or user setting their own PIN)
     * Password required only when setting your own PIN
     */
    public function setPin(Request $request)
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

        // If setting someone else's PIN, check for manage-pin-codes permission
        if (! $isSettingOwnPin) {
            if ($refusal = $this->refusePinChange($authenticatedUser, User::findOrFail($request->user_id))) {
                return response()->json(['message' => $refusal], 403);
            }
        }

        // Verify password only when setting your own PIN
        if ($isSettingOwnPin && ! Hash::check($request->password, $authenticatedUser->password)) {
            return response()->json([
                'message' => 'Invalid password',
            ], 401);
        }

        // Get the target user
        $targetUser = User::findOrFail($request->user_id);

        // Check if PIN is already taken by another user
        $existingUser = User::where('pin_code', $request->pin_code)
            ->where('id', '!=', $targetUser->id)
            ->first();

        if ($existingUser) {
            return response()->json([
                'message' => 'This PIN code is already in use',
            ], 422);
        }

        $targetUser->pin_code = $request->pin_code;
        $targetUser->save();

        return response()->json([
            'message' => 'PIN code set successfully',
        ]);
    }

    /**
     * Remove PIN code from a user
     * Requires 'manage-pin-codes' permission
     */
    public function removePin(Request $request)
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

        if ($refusal = $this->refusePinChange($authenticatedUser, User::findOrFail($request->user_id))) {
            return response()->json(['message' => $refusal], 403);
        }

        // Verify password before allowing PIN removal
        if (! Hash::check($request->password, $authenticatedUser->password)) {
            return response()->json([
                'message' => 'Invalid password',
            ], 401);
        }

        // Get the target user
        $targetUser = User::findOrFail($request->user_id);

        $targetUser->pin_code = null;
        $targetUser->save();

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
     * The manager must own, or hold `manage-pin-codes` in, a business the target user belongs to,
     * and may not change the PIN of someone with more access. Returns why not, or null.
     */
    private function refusePinChange(User $manager, User $target): ?string
    {
        $sharedBusinesses = $manager->businesses()
            ->wherePivot('is_active', true)
            ->whereIn('businesses.id', $target->businesses()->select('businesses.id'))
            ->get();

        foreach ($sharedBusinesses as $business) {
            setPermissionsTeamId($business->id);
            if ($manager->hasPermissionTo('manage-pin-codes')) {
                return app(RoleAuthorityService::class)->refuseCredentials($manager, $target, 'manage-pin-codes');
            }
        }

        return 'You do not have permission to manage PIN codes';
    }
}
