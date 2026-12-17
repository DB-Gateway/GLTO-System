<?php

namespace App\Http\Controllers;

use App\Models\AccountAreaAccess;
use App\Models\LtoReferenceOption;
use App\Models\User;
use App\Services\RfpRates;
use App\Services\UserPasswordReset;
use App\Support\VehicleBranches;
use App\Support\WorkflowCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('manage-user-accounts');

        $query = User::query();

        if ($request->filled('role')) {
            $roleFilter = (string) $request->role;
            if (in_array($roleFilter, User::dealerRoles(), true)) {
                $query->whereIn('role', User::dealerRoles());
            } else {
                $query->where('role', $roleFilter);
            }
        }

        if ($request->filled('region')) {
            $filterRegion = RfpRates::canonicalArea((string) $request->region);
            $quoted = '"'.addcslashes($filterRegion, '"\\').'"';
            $query->where(function ($q) use ($filterRegion, $quoted) {
                $q->where('accessible_areas', 'like', '%'.$quoted.'%')
                    ->orWhere(function ($legacy) use ($filterRegion) {
                        $legacy->whereNull('accessible_areas')
                            ->where(function ($r) use ($filterRegion) {
                                $r->where('region', $filterRegion)
                                    ->orWhere('region', 'ALL')
                                    ->orWhereIn('role', [User::ROLE_IT_ADMIN, User::ROLE_LTO_ADMIN, User::ROLE_CENTRAL_ADMIN]);
                            });
                    });
            });
        }

        if ($request->filled('brand')) {
            $query->where('brand', $request->brand);
        }

        if ($request->filled('search')) {
            $search = '%'.$request->search.'%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                    ->orWhere('email', 'like', $search)
                    ->orWhere('username', 'like', $search)
                    ->orWhere('staff_code', 'like', $search)
                    ->orWhere('branch', 'like', $search)
                    ->orWhere('region', 'like', $search)
                    ->orWhere('accessible_areas', 'like', $search);
            });
        }

        $users = $query->orderBy('role')->orderBy('name')->paginate(15)->withQueryString();

        $roles = User::getRoles();
        $brands = array_values(array_unique([
            ...LtoReferenceOption::optionsFor('brand'),
            ...VehicleBranches::dealerBrands(),
        ]));
        sort($brands, SORT_STRING);
        $branches = LtoReferenceOption::optionsFor('branch');
        $regions = User::getRegions();
        $dealerBranches = VehicleBranches::dealerEntries();
        $nextStaffCodes = array_fill_keys([...$regions, 'ALL'], 'S1');
        foreach (DB::table('staff_code_sequences')->get() as $sequence) {
            $nextStaffCodes[$sequence->region] = 'S'.($sequence->last_number + 1);
        }

        return view('users.index', compact('users', 'roles', 'brands', 'branches', 'regions', 'dealerBranches', 'nextStaffCodes'));
    }

    public function store(Request $request)
    {
        Gate::authorize('manage-user-accounts');

        $this->normalizeLegacyRoleInput($request);
        $validated = $this->validateAccountRequest($request, null);
        $validated = $this->normalizeAssignment($validated, $request, null);

        $defaultPassword = User::defaultPasswordForRole($validated['role']);
        $validated['password'] = Hash::make($defaultPassword);
        $validated['must_change_password'] = false;

        $createdUser = DB::transaction(
            fn () => User::create($validated),
            \App\Services\RfpSeries::TRANSACTION_ATTEMPTS,
        );

        AccountAreaAccess::flush();
        WorkflowCache::bump();

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.created',
            description: "Created user account {$createdUser->name} ({$createdUser->role}).",
            subject: $createdUser,
            subjectLabel: $createdUser->name,
            beforeState: null,
            afterState: $createdUser->only(['id', 'name', 'username', 'role', 'region', 'accessible_areas', 'branch', 'brand', 'staff_code', 'status']),
            undoHandler: 'undo_user_created',
            undoPayload: ['user_id' => $createdUser->id],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "User account created with default password: {$defaultPassword}");
    }

    public function update(Request $request, User $targetUser)
    {
        Gate::authorize('manage-user-accounts');

        $this->normalizeLegacyRoleInput($request);
        $validated = $this->validateAccountRequest($request, $targetUser);
        $validated = $this->normalizeAssignment($validated, $request, $targetUser);

        unset($validated['password']);

        // Do not wipe an existing user's email when the edit form omits email.
        if (! $request->has('email')) {
            unset($validated['email']);
        }

        $beforeUser = $targetUser->only(['name', 'username', 'email', 'role', 'region', 'accessible_areas', 'branch', 'brand', 'staff_code', 'status', 'must_change_password']);

        DB::transaction(function () use ($targetUser, $validated) {
            $targetUser->update($validated);
        }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);

        AccountAreaAccess::flush();
        WorkflowCache::bump();

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.updated',
            description: "Updated user account {$targetUser->name} ({$targetUser->role}).",
            subject: $targetUser,
            subjectLabel: $targetUser->name,
            beforeState: $beforeUser,
            afterState: $targetUser->fresh()->only(['name', 'username', 'role', 'region', 'accessible_areas', 'branch', 'brand', 'staff_code', 'status', 'must_change_password']),
            undoHandler: 'undo_user_updated',
            undoPayload: [
                'user_id' => $targetUser->id,
                'attributes' => $beforeUser,
                'restore_password_hash' => null,
            ],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "User {$targetUser->name} updated successfully.");
    }

    private function normalizeLegacyRoleInput(Request $request): void
    {
        if ($request->input('role') === User::ROLE_DEALERS_LEGACY) {
            $request->merge(['role' => User::ROLE_DEALERS]);
        }
    }

    private function validateAccountRequest(Request $request, ?User $targetUser): array
    {
        $allowedRoles = User::getRoles();
        $role = (string) $request->input('role');
        $isBranchRole = in_array($role, [User::ROLE_DEALERS, User::ROLE_GM], true);

        $roleRules = ['required', 'string', Rule::in($allowedRoles)];
        if ($role === User::ROLE_CENTRAL_ADMIN) {
            $uniqueCentral = Rule::unique('users', 'role')->where(fn ($query) => $query->where('role', User::ROLE_CENTRAL_ADMIN));
            if ($targetUser) {
                $uniqueCentral->ignore($targetUser->id);
            }
            $roleRules[] = $uniqueCentral;
        }

        $usernameRule = Rule::unique('users', 'username');
        $emailRule = Rule::unique('users', 'email');
        if ($targetUser) {
            $usernameRule->ignore($targetUser->id);
            $emailRule->ignore($targetUser->id);
        }

        $regionRules = $isBranchRole
            ? ['required', 'string', Rule::in(User::getDealerRegions())]
            : ['nullable', 'string', Rule::in([...User::getRegions(), 'ALL'])];

        $branchRules = match ($role) {
            User::ROLE_GM => [
                'required',
                'string',
                $targetUser
                    ? Rule::unique('users', 'branch')->where(fn ($query) => $query->where('role', $role))->ignore($targetUser->id)
                    : Rule::unique('users', 'branch')->where(fn ($query) => $query->where('role', $role)),
            ],
            User::ROLE_DEALERS => ['required', 'string'],
            default => ['nullable', 'string'],
        };

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required_without:email', 'nullable', 'string', 'max:255', $usernameRule],
            'email' => ['nullable', 'string', 'email', 'max:255', $emailRule],
            'role' => $roleRules,
            'brand' => ['nullable', 'string', 'max:80'],
            'branch' => $branchRules,
            'region' => $regionRules,
            'accessible_areas' => ['nullable', 'array'],
            'accessible_areas.*' => ['string', Rule::in(User::getRegions())],
        ];

        return $request->validate($rules, [
            'username.required_without' => 'The username field is required.',
        ]);
    }

    private function normalizeAssignment(array $validated, Request $request, ?User $targetUser): array
    {
        $role = (string) $validated['role'];
        $isBranchRole = in_array($role, [User::ROLE_DEALERS, User::ROLE_GM], true);

        if ($isBranchRole) {
            $branch = VehicleBranches::find($validated['branch'] ?? null);
            if (! $branch) {
                throw ValidationException::withMessages(['branch' => 'Choose a dealership from the branch list.']);
            }
            if ($validated['region'] !== $branch['region']) {
                throw ValidationException::withMessages(['region' => $branch['label'].' belongs to the '.$branch['region'].' area.']);
            }
            if (! empty($validated['brand']) && strcasecmp(trim((string) $validated['brand']), (string) $branch['brand']) !== 0) {
                throw ValidationException::withMessages(['brand' => $branch['label'].' belongs to the '.$branch['brand'].' brand.']);
            }

            $validated['branch'] = VehicleBranches::same($validated['branch'] ?? '', $branch['branch']) ? $validated['branch'] : $branch['branch'];
            $validated['brand'] = $branch['brand'];
            $validated['region'] = $branch['region'];
            $validated['accessible_areas'] = [$branch['region']];

            return $validated;
        }

        // Area-checkbox roles: ITAdmin, LTO Supervisor, LTO Staff, LTO Admin, Central Admin, CNC, CNC Staff
        $submittedCheckboxes = $request->boolean('accessible_areas_submitted') || $request->has('accessible_areas');
        $areas = null;

        if ($submittedCheckboxes) {
            $areas = User::normalizeAccessibleAreas($validated['accessible_areas'] ?? []);
        } elseif (! empty($validated['region'])) {
            $rawRegion = strtoupper(trim((string) $validated['region']));
            $areas = $rawRegion === 'ALL'
                ? User::getRegions()
                : User::normalizeAccessibleAreas([$rawRegion]);
        } elseif (in_array($role, [User::ROLE_LTO_ADMIN, User::ROLE_CENTRAL_ADMIN, User::ROLE_IT_ADMIN], true)) {
            $areas = User::getRegions();
        } else {
            $areas = [];
        }

        // On creation, require at least one area to be selected for area-scoped roles.
        if ($targetUser === null && $areas === []) {
            throw ValidationException::withMessages([
                'accessible_areas' => 'Select at least one area for this account.',
            ]);
        }

        $isAllAreas = count($areas) === count(User::getRegions());
        $derivedRegion = $role === User::ROLE_CENTRAL_ADMIN
            ? null
            : ($isAllAreas ? 'ALL' : ($areas[0] ?? null));

        $validated['accessible_areas'] = $areas;
        $validated['region'] = $derivedRegion;
        $validated['brand'] = null;

        if (in_array($role, [User::ROLE_CNC, User::ROLE_CNC_STAFF, User::ROLE_CENTRAL_ADMIN], true)) {
            $validated['branch'] = null;
        } elseif (in_array($role, [User::ROLE_LTO_ADMIN, User::ROLE_IT_ADMIN], true)) {
            $validated['branch'] = ! empty($validated['branch']) ? $validated['branch'] : 'Head Office';
        } elseif (in_array($role, [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR], true)) {
            if (count($areas) === 1) {
                $validated['branch'] = 'LTO '.$areas[0].' Department';
            } elseif ($isAllAreas) {
                $validated['branch'] = 'All Areas LTO Department';
            } elseif ($areas !== []) {
                $validated['branch'] = 'LTO Multi-Area Department';
            } else {
                $validated['branch'] = null;
            }
        }

        return $validated;
    }

    public function resetPassword(Request $request, User $targetUser, UserPasswordReset $passwordReset)
    {
        Gate::authorize('manage-user-accounts');

        $password = $targetUser->defaultTemporaryPassword();
        $prevPasswordHash = $targetUser->getRawOriginal('password');
        $prevMustChange = (bool) $targetUser->must_change_password;
        $passwordReset->reset($targetUser, $password, false);

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.password_reset',
            description: "Reset password to default for user {$targetUser->name}.",
            subject: $targetUser,
            subjectLabel: $targetUser->name,
            beforeState: ['must_change_password' => $prevMustChange],
            afterState: ['must_change_password' => false],
            undoHandler: 'undo_user_updated',
            undoPayload: [
                'user_id' => $targetUser->id,
                'attributes' => ['must_change_password' => $prevMustChange],
                'restore_password_hash' => $prevPasswordHash,
            ],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "Password reset to default ({$password}) for {$targetUser->name}.");
    }

    public function destroy(Request $request, User $targetUser)
    {
        Gate::authorize('manage-user-accounts');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $user = Auth::user();

        if ($targetUser->id === $user->id) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        $deletedSnapshot = $targetUser->getAttributes();
        $deletedLabel = $targetUser->name;
        $targetUser->delete();

        AccountAreaAccess::flush();
        WorkflowCache::bump();

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.deleted',
            description: "Deleted user account {$deletedLabel} ({$deletedSnapshot['role']}).",
            subject: null,
            subjectLabel: $deletedLabel,
            beforeState: $targetUser->only(['id', 'name', 'username', 'role', 'region', 'accessible_areas', 'branch', 'brand', 'staff_code', 'status']),
            afterState: null,
            undoHandler: 'undo_user_deleted',
            undoPayload: ['row' => $deletedSnapshot],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', 'User removed.');
    }
}
