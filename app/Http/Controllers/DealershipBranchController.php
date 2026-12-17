<?php

namespace App\Http\Controllers;

use App\Models\DealershipBranch;
use App\Models\LtoReferenceOption;
use App\Models\User;
use App\Support\VehicleBranches;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DealershipBranchController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('manage-user-accounts');

        $branches = VehicleBranches::dealerEntries();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json($branches);
        }

        return redirect()->route('users.index');
    }

    public function store(Request $request)
    {
        Gate::authorize('manage-user-accounts');

        $validated = $request->validate([
            'branch' => 'required|string|max:255',
            'region' => ['required', 'string', Rule::in(User::getRegions())],
            'brand' => 'required|string|max:255',
            'label' => 'nullable|string|max:255',
        ]);

        $branchName = trim($validated['branch']);
        $region = trim($validated['region']);
        $brand = mb_strtoupper(trim($validated['brand']));
        $label = ! empty($validated['label']) ? trim($validated['label']) : $branchName;

        // Check if branch name already exists in static entries or DB
        $existing = VehicleBranches::find($branchName);
        if ($existing) {
            throw ValidationException::withMessages([
                'branch' => "The branch '{$branchName}' already exists (assigned to {$existing['region']} - {$existing['brand']}).",
            ]);
        }

        if (DealershipBranch::whereRaw('LOWER(branch) = ?', [mb_strtolower($branchName)])->exists()) {
            throw ValidationException::withMessages([
                'branch' => "The branch '{$branchName}' already exists.",
            ]);
        }

        $dealershipBranch = DealershipBranch::create([
            'branch' => $branchName,
            'region' => $region,
            'brand' => $brand,
            'label' => $label,
        ]);

        $branchSlug = Str::slug($dealershipBranch->branch, '');
        $branchLabel = $dealershipBranch->label ?: $dealershipBranch->branch;

        $gmUsername = 'gm.'.$branchSlug;
        $gmUser = User::firstOrCreate(
            ['username' => $gmUsername],
            [
                'name' => $branchLabel.' GM',
                'email' => $gmUsername.'@glps.gateway.com',
                'role' => User::ROLE_GM,
                'brand' => $dealershipBranch->brand,
                'branch' => $dealershipBranch->branch,
                'region' => $dealershipBranch->region,
                'status' => 'active',
                'password' => Hash::make('password'),
                'must_change_password' => true,
            ]
        );

        \App\Services\UserActivityLogger::record(
            module: 'Branches',
            action: 'branch.created',
            description: "Created dealership branch '{$dealershipBranch->branch}' ({$dealershipBranch->region} - {$dealershipBranch->brand}).",
            subject: $dealershipBranch,
            subjectLabel: $dealershipBranch->branch,
            beforeState: null,
            afterState: $dealershipBranch->only(['id', 'branch', 'region', 'brand', 'label']),
            undoHandler: 'undo_branch_created',
            undoPayload: [
                'branch_id' => $dealershipBranch->id,
                'branch_name' => $dealershipBranch->branch,
                'created_gm_user_id' => $gmUser->wasRecentlyCreated ? $gmUser->id : null,
            ],
            actor: $request->user(),
            request: $request,
        );

        VehicleBranches::clearCache();

        try {
            LtoReferenceOption::firstOrCreate(['field' => 'branch', 'value' => $branchName]);
            LtoReferenceOption::firstOrCreate(['field' => 'brand', 'value' => $brand]);
        } catch (\Throwable $e) {
            // Ignore optional reference caching issues
        }

        $entry = [
            'branch' => $dealershipBranch->branch,
            'region' => $dealershipBranch->region,
            'brand' => $dealershipBranch->brand,
            'label' => $dealershipBranch->label ?: $dealershipBranch->branch,
        ];

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Branch '{$dealershipBranch->branch}' added successfully.",
                'branch' => $entry,
            ]);
        }

        return back()->with('success', "Branch '{$dealershipBranch->branch}' added successfully.");
    }
}
