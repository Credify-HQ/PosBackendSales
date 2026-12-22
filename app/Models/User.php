<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    use HasRoles {
        hasPermissionTo as protected roleGrantsPermission;
    }

    protected $guard_name = 'api';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'profile_image',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = ['profile_image_url'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Get the full URL for the user's profile image.
     * Uses the app URL (e.g. posbackend-main-a1gh7m.laravel.cloud) so images are served by this app.
     */
    public function getProfileImageUrlAttribute(): ?string
    {
        if (! $this->profile_image) {
            return null;
        }

        $base = rtrim(config('app.url', 'http://localhost'), '/');

        return $base.'/profile-images/'.basename($this->profile_image);
    }

    /**
     * Get businesses the user belongs to
     */
    public function businesses(): BelongsToMany
    {
        $businesses = $this->belongsToMany(Business::class, 'user__businesses')
            ->withPivot('is_active')
            ->withTimestamps();

        return $this->onlyBusinessId === null
            ? $businesses
            : $businesses->where('businesses.id', $this->onlyBusinessId);
    }

    /** Set for a PIN sign-in, which only opens the till's business. */
    private ?int $onlyBusinessId = null;

    /** Hides the person's other businesses from this request. */
    public function limitToBusiness(int $businessId): void
    {
        $this->onlyBusinessId = $businessId;
        $this->ownedBusinesses = [];
        $this->unsetRelation('businesses');
    }

    /**
     * Get active businesses for the user
     */
    public function activeBusinesses(): BelongsToMany
    {
        return $this->businesses()->wherePivot('is_active', true);
    }

    /** The business whose roles are loaded on this instance. */
    private ?int $rolesLoadedForBusiness = null;

    /** @var array<int, bool> */
    private array $ownedBusinesses = [];

    public function ownsBusiness(int $businessId): bool
    {
        if ($this->onlyBusinessId !== null && $businessId !== $this->onlyBusinessId) {
            return false;
        }

        return $this->ownedBusinesses[$businessId] ??= Business::query()
            ->whereKey($businessId)
            ->where('owner_id', $this->id)
            ->exists();
    }

    /**
     * Check a permission in the current business (set with setPermissionsTeamId).
     *
     * The owner can do everything. A permission that was never created is simply
     * not held, instead of failing the request.
     *
     * @param  mixed  $permission
     * @param  string|null  $guardName
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        $businessId = (int) getPermissionsTeamId();

        if ($businessId && $this->ownsBusiness($businessId)) {
            return true;
        }

        // Loaded roles belong to one business, so drop them when the business changes.
        if ($this->rolesLoadedForBusiness !== $businessId) {
            $this->unsetRelation('roles')->unsetRelation('permissions');
            $this->rolesLoadedForBusiness = $businessId;
        }

        try {
            return $this->roleGrantsPermission($permission, $guardName);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /**
     * The branches in which the user holds at least one of the permissions.
     *
     * @param  list<string>  $permissions
     * @return Collection<int, int>|null Null means every branch
     */
    public function branchesWithPermission(int $businessId, array $permissions): ?Collection
    {
        if ($this->ownsBusiness($businessId)) {
            return null;
        }

        // A permission given straight to the user, not through a role, covers every branch
        $heldDirectly = \DB::table('model_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.model_type', self::class)
            ->where('model_has_permissions.model_id', $this->id)
            ->where('model_has_permissions.business_id', $businessId)
            ->where('permissions.guard_name', 'api')
            ->whereIn('permissions.name', $permissions)
            ->exists();

        if ($heldDirectly) {
            return null;
        }

        $branchIds = \DB::table('model_has_roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'model_has_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('model_has_roles.model_type', self::class)
            ->where('model_has_roles.model_id', $this->id)
            ->where('model_has_roles.business_id', $businessId)
            ->where('permissions.guard_name', 'api')
            ->whereIn('permissions.name', $permissions)
            ->distinct()
            ->pluck('model_has_roles.branch_id');

        return $branchIds->contains(null) ? null : $branchIds->map(fn ($id) => (int) $id)->values();
    }

    /**
     * Get user's role in a specific business
     */
    public function getRoleInBusiness(int $businessId): ?string
    {
        $membership = $this->businesses()->where('businesses.id', $businessId)->first();

        return $membership?->pivot->role;
    }

    /**
     * Check if user has a permission in a specific branch within a business context.
     * This checks permissions from roles that are assigned to the user for the specific branch.
     *
     * @param  string  $permission  The permission name to check
     * @param  int  $businessId  The business ID context
     * @param  int|null  $branchId  The branch ID to check (null checks for business-wide permissions)
     */
    public function hasPermissionInBranch(string $permission, int $businessId, ?int $branchId = null): bool
    {
        // Get all role IDs assigned to this user in the specified business and branch
        $roleIdsQuery = \DB::table('model_has_roles')
            ->where('model_type', self::class)
            ->where('model_id', $this->id)
            ->where('business_id', $businessId);

        if ($branchId !== null) {
            // Check for branch-specific roles or business-wide roles (branch_id is null)
            $roleIdsQuery->where(function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)
                    ->orWhereNull('branch_id');
            });
        } else {
            // Only check business-wide roles (no branch assignment)
            $roleIdsQuery->whereNull('branch_id');
        }

        $roleIds = $roleIdsQuery->pluck('role_id');

        if ($roleIds->isEmpty()) {
            return false;
        }

        // Get permission ID
        $permissionId = \DB::table('permissions')
            ->where('name', $permission)
            ->where('guard_name', 'api')
            ->value('id');

        if (! $permissionId) {
            return false;
        }

        // Check if any of the user's roles have this permission
        return \DB::table('role_has_permissions')
            ->whereIn('role_id', $roleIds)
            ->where('permission_id', $permissionId)
            ->exists();
    }

    /**
     * Get all permissions for a user in a specific branch.
     * Returns unique permissions from all roles assigned to the user in that branch.
     *
     * @param  int  $businessId  The business ID context
     * @param  int|null  $branchId  The branch ID (null for business-wide)
     * @return Collection Collection of permission names
     */
    public function getPermissionsInBranch(int $businessId, ?int $branchId = null): Collection
    {
        // Get all role IDs assigned to this user in the specified business and branch
        $roleIdsQuery = \DB::table('model_has_roles')
            ->where('model_type', self::class)
            ->where('model_id', $this->id)
            ->where('business_id', $businessId);

        if ($branchId !== null) {
            $roleIdsQuery->where(function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)
                    ->orWhereNull('branch_id');
            });
        } else {
            $roleIdsQuery->whereNull('branch_id');
        }

        $roleIds = $roleIdsQuery->pluck('role_id');

        if ($roleIds->isEmpty()) {
            return collect([]);
        }

        // Get all permissions for these roles
        return \DB::table('role_has_permissions')
            ->join('permissions', 'role_has_permissions.permission_id', '=', 'permissions.id')
            ->whereIn('role_has_permissions.role_id', $roleIds)
            ->where('permissions.guard_name', 'api')
            ->pluck('permissions.name')
            ->unique()
            ->values();
    }

    /**
     * Get all branches where the user has a specific role in a business.
     *
     * @param  int  $businessId  The business ID context
     * @param  string|null  $roleName  Optional role name to filter by
     * @return Collection Collection of branch IDs
     */
    public function getBranchesInBusiness(int $businessId, ?string $roleName = null): Collection
    {
        $query = \DB::table('model_has_roles')
            ->where('model_type', self::class)
            ->where('model_id', $this->id)
            ->where('business_id', $businessId)
            ->whereNotNull('branch_id');

        if ($roleName) {
            $roleId = \DB::table('roles')
                ->where('name', $roleName)
                ->where('guard_name', 'api')
                ->where('business_id', $businessId)
                ->value('id');

            if ($roleId) {
                $query->where('role_id', $roleId);
            } else {
                return collect([]);
            }
        }

        return $query->pluck('branch_id')->unique()->values();
    }
}
