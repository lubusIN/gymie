<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\UserStoreRequest;
use App\Http\Requests\Api\V1\UserUpdateRequest;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use App\Services\Api\QueryFilters;
use App\Support\RoleAssignmentGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Users CRUD endpoints.
 */
class UsersController extends ApiController
{
    /**
     * Fields a staff member without `Update:User` may modify on their own profile.
     *
     * @var list<string>
     */
    private const SELF_PROFILE_FIELDS = [
        'photo',
        'name',
        'email',
        'contact',
        'emergency_contact',
        'dob',
        'gender',
        'address',
        'country',
        'state',
        'city',
        'pincode',
        'password',
    ];

    private const RESOURCE_KEY = 'users';

    /**
     * Display a listing of users.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->requirePermission($request, 'ViewAny:User');

        $query = User::query()->with('roles');

        QueryFilters::applyIndexFilters($query, $request, self::RESOURCE_KEY);

        $perPage = QueryFilters::perPage($request);

        return UserResource::collection($query->paginate($perPage));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(UserStoreRequest $request): UserResource
    {
        $this->requirePermission($request, 'Create:User');

        $data = $request->validated();
        $roleIds = $data['role_ids'] ?? null;
        unset($data['role_ids']);

        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')->storePublicly('images', 'public');
        }

        $user = User::create($data);

        $this->syncUserRoles($request, $user, $roleIds);

        $user->load('roles');

        return new UserResource($user);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, User $user): UserResource
    {
        $this->requirePermission($request, 'View:User');

        $user->load('roles');

        return new UserResource($user);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UserUpdateRequest $request, User $user): UserResource
    {
        $isSelf = (int) $request->user()?->id === (int) $user->id;
        $canUpdateUsers = $request->user()?->can('Update:User') ?? false;

        if (! $isSelf) {
            $this->requirePermission($request, 'Update:User');
        }

        abort_if(
            RoleAssignmentGuard::isSuperAdmin($user) && ! RoleAssignmentGuard::isSuperAdmin($request->user()),
            403,
        );

        $data = $request->validated();

        if ($isSelf && ! $canUpdateUsers) {
            $disallowedFields = array_diff(array_keys($data), self::SELF_PROFILE_FIELDS);

            if ($disallowedFields !== []) {
                $this->requirePermission($request, 'Update:User');
            }
        }

        $roleIds = $data['role_ids'] ?? null;
        unset($data['role_ids']);

        if (is_array($roleIds)) {
            $this->requirePermission($request, 'Update:Role');
            $this->validateAssignableRoles($request, $roleIds);
        }

        if (array_key_exists('password', $data) && blank($data['password'])) {
            unset($data['password']);
        }

        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')->storePublicly('images', 'public');
        }

        $user->update($data);

        $this->syncUserRoles($request, $user, $roleIds);

        $user->load('roles');

        return new UserResource($user);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        abort_if(
            RoleAssignmentGuard::isSuperAdmin($user) && ! RoleAssignmentGuard::isSuperAdmin($request->user()),
            403,
        );

        return $this->deleteModel($request, 'Delete:User', $user);
    }

    /**
     * Restore a soft deleted user.
     */
    public function restore(Request $request, int $user): UserResource
    {
        $target = User::withTrashed()->findOrFail($user);
        abort_if(
            RoleAssignmentGuard::isSuperAdmin($target) && ! RoleAssignmentGuard::isSuperAdmin($request->user()),
            403,
        );

        $record = $this->restoreSoftDeleted($request, 'RestoreAny:User', User::class, $user);
        $record->load('roles');

        return new UserResource($record->refresh());
    }

    /**
     * Permanently delete a user.
     */
    public function forceDelete(Request $request, int $user): JsonResponse
    {
        $target = User::withTrashed()->findOrFail($user);
        abort_if(
            RoleAssignmentGuard::isSuperAdmin($target) && ! RoleAssignmentGuard::isSuperAdmin($request->user()),
            403,
        );

        $this->forceDeleteSoftDeleted($request, 'ForceDeleteAny:User', User::class, $user);

        return $this->noContent();
    }

    /**
     * Validate role assignment permissions before any user attributes are persisted.
     *
     * @param  list<int|string>  $roleIds
     */
    private function validateAssignableRoles(Request $request, array $roleIds): void
    {
        RoleAssignmentGuard::validateAssignableRoles($request->user(), $roleIds);
    }

    /**
     * Sync roles for a user securely.
     */
    private function syncUserRoles(Request $request, User $user, ?array $roleIds): void
    {
        if (! is_array($roleIds)) {
            return;
        }

        $this->requirePermission($request, 'Update:Role');
        $allowedRoleIds = RoleAssignmentGuard::resolveSyncableRoleIds($request->user(), $roleIds);
        $user->syncRoles($allowedRoleIds);
    }
}
