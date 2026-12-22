<?php

namespace App\Services;

use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * What a person can do in each business they belong to, in the shape the client
 * apps keep after sign-in.
 */
class AccessProfileService
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function forUser(User $user): Collection
    {
        return $user->businesses()
            ->wherePivot('is_active', true)
            ->get()
            ->map(fn (Business $business): array => $this->forBusiness($user, $business))
            ->values();
    }

    /**
     * @return array{business: Business, is_owner: bool, branches: Collection<int, mixed>, roles: Collection<int, mixed>, direct_permissions: Collection<int, string>}
     */
    public function forBusiness(User $user, Business $business): array
    {
        $branchByRole = DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->where('business_id', $business->id)
            ->pluck('branch_id', 'role_id');

        $isOwner = (int) $business->owner_id === (int) $user->id;
        $limitedToBranches = ! $isOwner && $branchByRole->isNotEmpty() && ! $branchByRole->contains(null);

        return [
            'business' => $business,
            'is_owner' => $isOwner,
            'branches' => $business->branches()
                ->when($limitedToBranches, fn ($query) => $query->whereIn('id', $branchByRole->values()))
                ->get(['id', 'name', 'business_id'])
                ->values(),
            'roles' => Role::query()
                ->whereIn('id', $branchByRole->keys())
                ->where('business_id', $business->id)
                ->with('permissions')
                ->get()
                ->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'branch_id' => $branchByRole[$role->id] === null ? null : (int) $branchByRole[$role->id],
                    'permissions' => $role->permissions->pluck('name')->values(),
                ])
                ->values(),
            // Given to the person themselves rather than through a role. Counts in every branch.
            'direct_permissions' => DB::table('model_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
                ->where('model_has_permissions.model_type', User::class)
                ->where('model_has_permissions.model_id', $user->id)
                ->where('model_has_permissions.business_id', $business->id)
                ->pluck('permissions.name'),
        ];
    }
}
