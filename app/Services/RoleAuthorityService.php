<?php

namespace App\Services;

use App\Models\Business;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Decides who may hand out access to whom.
 *
 * The owner may do anything in their business. Anyone else, whatever permissions
 * they hold, may not touch the owner, may not give away sensitive access they do
 * not have themselves, and may not reach past the branches they were given.
 */
class RoleAuthorityService
{
    /**
     * The sensitive permissions in the list that the actor does not hold.
     *
     * @param  iterable<string>  $permissionNames
     * @return list<string>
     */
    public function permissionsBeyond(User $actor, Business $business, iterable $permissionNames): array
    {
        if ($this->isOwner($actor, $business)) {
            return [];
        }

        $held = $this->permissionNames($actor, $business);

        return collect($permissionNames)
            ->filter(fn (string $name): bool => PermissionCatalog::isSensitive($name))
            ->diff($held)
            ->values()
            ->all();
    }

    /** Why the actor may not give or take this role, or null when they may. */
    public function refuseRole(User $actor, Business $business, Role $role): ?string
    {
        if ($this->isOwner($actor, $business)) {
            return null;
        }

        if ($role->name === PermissionCatalog::OWNER_ROLE) {
            return 'Only the business owner can give or take the Owner role';
        }

        $beyond = $this->permissionsBeyond($actor, $business, $role->permissions()->pluck('name'));

        return $beyond === []
            ? null
            : "The {$role->name} role can do things you can't: ".$this->labels($beyond);
    }

    /** Why the actor may not change this role's permissions, or null when they may. */
    public function refuseRoleEdit(User $actor, Business $business, Role $role): ?string
    {
        if ($this->isOwner($actor, $business)) {
            return null;
        }

        if ($actor->branchesWithPermission($business->id, ['manage-roles']) !== null) {
            return 'Roles apply to every branch, and you manage roles in some branches only';
        }

        return $this->refuseRole($actor, $business, $role);
    }

    /** Why the actor may not assign a role for this branch (null means every branch). */
    public function refuseBranch(User $actor, Business $business, ?int $branchId, string $permission): ?string
    {
        $branches = $actor->branchesWithPermission($business->id, [$permission]);

        if ($branches === null) {
            return null;
        }

        if ($branchId === null) {
            return 'Choose a branch. You can only give access to the branches you manage';
        }

        return $branches->contains($branchId) ? null : 'You do not manage this branch';
    }

    /** Why the actor may not manage this person, or null when they may. */
    public function refuseUser(User $actor, Business $business, User $target, string $permission): ?string
    {
        if ($this->isOwner($actor, $business)) {
            return null;
        }

        if ($this->isOwner($target, $business)) {
            return 'Only the business owner can change the owner\'s account';
        }

        if ($actor->is($target)) {
            return null;
        }

        if ($this->permissionsBeyond($actor, $business, $this->permissionNames($target, $business)) !== []) {
            return 'This person has more access than you, so ask the business owner';
        }

        $branches = $actor->branchesWithPermission($business->id, [$permission]);
        $targetBranches = $this->assignments($target, $business)->pluck('branch_id');
        if ($branches !== null && $targetBranches->contains(fn ($id): bool => $id === null || ! $branches->contains((int) $id))) {
            return 'This person also works in branches you do not manage';
        }

        return null;
    }

    /**
     * Why the actor may not set this person's password, or null when they may.
     *
     * A password opens every business the person belongs to, so the actor needs the same
     * authority in all of them. A PIN counts in one business only, see refuseUser().
     */
    public function refuseCredentials(User $actor, User $target, string $permission): ?string
    {
        if ($actor->is($target)) {
            return null;
        }

        $businesses = $target->businesses()->wherePivot('is_active', true)->get();
        $actorBusinessIds = $actor->businesses()->wherePivot('is_active', true)->pluck('businesses.id');

        foreach ($businesses as $business) {
            $holdsPermission = $this->isOwner($actor, $business)
                || ($actorBusinessIds->contains($business->id) && $this->permissionNames($actor, $business)->contains($permission));

            if (! $holdsPermission) {
                return 'This person also belongs to another business, so only they can change this';
            }

            if ($reason = $this->refuseUser($actor, $business, $target, $permission)) {
                return $reason;
            }
        }

        return null;
    }

    private function isOwner(User $user, Business $business): bool
    {
        return (int) $business->owner_id === (int) $user->id;
    }

    /**
     * @return Collection<int, string>
     */
    private function permissionNames(User $user, Business $business): Collection
    {
        $direct = DB::table('model_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_has_permissions.model_type', User::class)
            ->where('model_has_permissions.model_id', $user->id)
            ->where('model_has_permissions.business_id', $business->id)
            ->pluck('permissions.name');

        return DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereIn('role_has_permissions.role_id', $this->assignments($user, $business)->pluck('role_id'))
            ->pluck('permissions.name')
            ->merge($direct)
            ->unique()
            ->values();
    }

    /**
     * @return Collection<int, object{role_id: int, branch_id: ?int}>
     */
    private function assignments(User $user, Business $business): Collection
    {
        return DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->where('business_id', $business->id)
            ->get(['role_id', 'branch_id']);
    }

    /**
     * @param  list<string>  $names
     */
    private function labels(array $names): string
    {
        $labels = array_map(fn (string $name): string => PermissionCatalog::describe($name)['label'], array_slice($names, 0, 3));

        return implode(', ', $labels).(count($names) > 3 ? ' and more' : '');
    }
}
