@extends('layouts.app')

@push('styles')
<style>
.user-area-checkbox-box {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #f8fafc;
    padding: 12px 14px;
    margin-bottom: 14px;
}
.user-area-checkbox-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 8px;
}
.user-area-checkbox-title {
    font-size: 12px;
    font-weight: 700;
    color: #334155;
    display: flex;
    align-items: center;
    gap: 6px;
}
.user-area-count-badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    background: #e0f2fe;
    color: #0369a1;
    font-size: 10.5px;
    font-weight: 800;
}
.user-area-select-all {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 6px;
    border: 1px solid #cbd5e1;
    background: #ffffff;
    font-size: 11.5px;
    font-weight: 700;
    color: #0f172a;
    cursor: pointer;
    user-select: none;
}
.user-area-select-all:hover {
    border-color: #0284c7;
}
.user-area-select-all:has(input:checked) {
    background: #eff6ff;
    border-color: #2563eb;
    color: #1d4ed8;
}
.user-area-hint {
    font-size: 11.5px;
    color: #64748b;
    margin: 0 0 10px;
    line-height: 1.45;
}
.user-area-checkbox-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 7px;
}
@media (max-width: 520px) {
    .user-area-checkbox-grid {
        grid-template-columns: 1fr;
    }
}
.user-area-checkbox-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 10px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    background: #ffffff;
    font-size: 12px;
    font-weight: 600;
    color: #334155;
    cursor: pointer;
    user-select: none;
    transition: border-color .15s ease, background-color .15s ease;
}
.user-area-checkbox-item:hover {
    border-color: #38bdf8;
    background: #f0f9ff;
}
.user-area-checkbox-item:has(input:checked) {
    background: #eff6ff;
    border-color: #2563eb;
    color: #1e3a8a;
    font-weight: 700;
}
.user-area-checkbox-item input[type="checkbox"] {
    margin: 0;
    width: 15px;
    height: 15px;
    accent-color: #2563eb;
    cursor: pointer;
    flex-shrink: 0;
}
.user-area-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}
.user-area-chip {
    display: inline-block;
    padding: 2px 7px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #0f172a;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}
.user-area-chip--all {
    background: #dcfce7;
    color: #166534;
}
.user-area-chip--none {
    background: #fef3c7;
    color: #92400e;
}
</style>
@endpush

@section('content')
<div style="margin-bottom: 20px; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 14px;">
    @can('manage-user-accounts')
    <button type="button" class="btn btn-primary" onclick="openAddUserModal()">
        <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
        New User Account
    </button>
    @endcan
</div>

<!-- Filters -->
<div class="toolbar-card">
    <form method="GET" action="{{ route('users.index') }}">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px;">
            <div>
                <label style="font-size: 11px; font-weight: 700; color: #64748b; margin-bottom: 4px; display: block;">System Role</label>
                <select name="role" class="form-control">
                    <option value="">All Roles</option>
                    @foreach($roles as $r)
                        <option value="{{ $r }}" @selected(request('role') == $r)>{{ $r }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label style="font-size: 11px; font-weight: 700; color: #64748b; margin-bottom: 4px; display: block;">Region / Area</label>
                <select name="region" class="form-control">
                    <option value="">All Regions</option>
                    @foreach($regions as $reg)
                        <option value="{{ $reg }}" @selected(request('region') == $reg)>{{ $reg }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label style="font-size: 11px; font-weight: 700; color: #64748b; margin-bottom: 4px; display: block;">Brand</label>
                <select name="brand" class="form-control">
                    <option value="">All Brands</option>
                    @foreach($brands as $b)
                        <option value="{{ $b }}" @selected(request('brand') == $b)>{{ $b }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label style="font-size: 11px; font-weight: 700; color: #64748b; margin-bottom: 4px; display: block;">Search User</label>
                <input type="text" name="search" class="form-control" value="{{ request('search') }}" placeholder="Name, username, staff code, branch...">
            </div>

            <div style="display: flex; align-items: flex-end; gap: 8px;">
                <button type="submit" class="btn btn-primary" style="flex: 1;">Filter</button>
                <a href="{{ route('users.index') }}" class="btn btn-secondary">Reset</a>
            </div>
        </div>
    </form>
</div>

<!-- Users Table -->
@php
    $userTablePrefs = is_array(auth()->user()->table_preferences['user-accounts'] ?? null)
        ? auth()->user()->table_preferences['user-accounts']
        : [];
    $savedUserTableWidth = is_numeric($userTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $userTablePrefs['table_width'])) : null;
    $savedUserTableHeight = is_numeric($userTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $userTablePrefs['table_height'])) : null;
@endphp
<div class="table-card {{ $savedUserTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" @if($savedUserTableWidth !== null) style="--lto-table-width: {{ $savedUserTableWidth }}px;" @endif>
    <div class="table-responsive {{ $savedUserTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedUserTableHeight !== null) style="--lto-table-height: {{ $savedUserTableHeight }}px;" @endif>
        <table class="gls-table lto-style-table" data-table-key="user-accounts" data-table-label="User accounts" data-table-fill-width="true" data-resizable-columns data-resizable-table>
            <thead>
                <tr>
                    <th>User</th>
                    <th>Role</th>
                    <th>Username</th>
                    <th>Area Access</th>
                    <th>Branch / Assignment</th>
                    <th>Status</th>
                    @can('manage-user-accounts')
                        <th>Actions</th>
                    @endcan
                </tr>
            </thead>
            <tbody>
                @forelse($users as $u)
                    @php
                        $uAreas = $u->accessibleAreas();
                        $uHasAllAreas = $u->hasAllAreaAccess();
                    @endphp
                    <tr data-table-row-key="{{ $u->id }}">
                        <td>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <div class="user-avatar" style="width: 32px; height: 32px; font-size: 11px;">
                                    {{ strtoupper(substr($u->name, 0, 1)) }}
                                </div>
                                <div>
                                    <strong style="color: #0f172a;">{{ $u->name }}</strong>
                                    @if($u->isLTOStaff())
                                        <div style="font-size: 11px; color: #64748b;">{{ $u->staffLabel() }}</div>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td>
                            @if($u->role === 'ITAdmin')
                                <span class="badge" style="background: #fee2e2; color: #dc2626;">ITAdmin</span>
                            @elseif($u->isCentralAdmin())
                                <span class="badge" style="background:#dbeafe;color:#1d4ed8">Central Admin</span>
                            @elseif($u->isDealerGM())
                                <span class="badge" style="background:#f1f5f9;color:#64748b">Dealer GM (retired)</span>
                            @elseif($u->isGM())
                                <span class="badge" style="background:#ede9fe;color:#6d28d9">GM</span>
                            @elseif($u->isCncStaff())
                                <span class="badge" style="background: #ede9fe; color: #4338ca;" title="Credit and Collection Staff">CNC Staff</span>
                            @elseif($u->isCNC())
                                <span class="badge" style="background: #e0e7ff; color: #3730a3;" title="Credit and Collection">CNC</span>
                            @elseif($u->isLTOAdmin())
                                <span class="badge" style="background: #ccfbf1; color: #0f766e;">LTO Admin</span>
                            @elseif($u->isLTOSupervisor())
                                <span class="badge" style="background: #fef3c7; color: #b45309;">LTO Supervisor</span>
                            @elseif($u->isLTOStaff())
                                <span class="badge" style="background: #e0f2fe; color: #0369a1;">LTO Staff</span>
                            @else
                                <span class="badge" style="background: #dcfce7; color: #15803d;">Dealer Admin</span>
                            @endif
                        </td>
                        <td><span style="font-family: monospace;">{{ $u->username ?: '-' }}</span></td>
                        <td>
                            @if($u->isDealers() || $u->isGM())
                                <span class="user-area-chip">{{ $u->assignedArea() ?: 'Unassigned' }}</span>
                                @if($u->designatedLtoDepartment())
                                    <div style="font-size: 11px; color: #64748b; margin-top: 3px;">
                                        {{ $u->designatedLtoDepartment() }}
                                    </div>
                                @endif
                            @elseif($u->isDealerGM())
                                <span class="user-area-chip">All Areas (Brand)</span>
                            @elseif($uHasAllAreas)
                                <span class="user-area-chip user-area-chip--all">All Areas ({{ count($uAreas) }})</span>
                            @elseif($uAreas === [])
                                <span class="user-area-chip user-area-chip--none">No Areas</span>
                            @else
                                <div class="user-area-chips">
                                    @foreach($uAreas as $areaItem)
                                        <span class="user-area-chip">{{ $areaItem }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </td>
                        <td>
                            <div>
                                @if($u->isCncStaff())
                                    Credit and Collection Staff
                                @elseif($u->isCNC())
                                    Credit and Collection
                                @elseif($u->isCentralAdmin())
                                    All Branches
                                @elseif($u->isLTOAdmin() || $u->isITAdmin())
                                    {{ $u->branch ?: 'Head Office' }}
                                @else
                                    {{ $u->branch ?: 'General Operations' }}
                                @endif
                            </div>
                            @if($u->brand)
                                <div style="font-size: 11px; color: #64748b;">Brand: {{ $u->brand }}</div>
                            @endif
                        </td>
                        <td>
                            <span class="badge badge-completed">{{ $u->status }}</span>
                            @if($u->must_change_password)
                                <span class="badge" style="background: #fef3c7; color: #92400e;">Password change required</span>
                            @endif
                        </td>
                        @can('manage-user-accounts')
                        <td>
                            <div class="unified-row-actions" style="display: inline-flex; flex-wrap: nowrap; align-items: center; gap: 6px; white-space: nowrap;">
                                @if($u->isDealerGM())
                                    <span style="font-size: 11px; color: #64748b; align-self: center;">Retired brand account</span>
                                @else
                                <button type="button" class="btn btn-secondary btn-sm"
                                        data-user="{{ json_encode([
                                            'id' => $u->id,
                                            'name' => $u->name,
                                            'username' => $u->username,
                                            'role' => $u->roleLabel(),
                                            'brand' => $u->brand,
                                            'branch' => $u->branch,
                                            'region' => $u->assignedArea() ?? $u->region,
                                            'accessible_areas' => $uAreas,
                                            'staff_code' => $u->staff_code,
                                        ]) }}"
                                        data-update-url="{{ route('users.update', $u) }}" onclick="editUserModal(this)">
                                    Edit
                                </button>
                                @endif
                                <button type="button" class="btn btn-secondary btn-sm"
                                        data-reset-user-id="{{ $u->id }}" data-user-name="{{ $u->name }}"
                                        data-default-password="{{ $u->defaultTemporaryPassword() }}"
                                        data-reset-url="{{ route('users.password.reset', $u) }}" onclick="resetPasswordModal(this)">
                                    Reset to Default
                                </button>
                                @if($u->id !== auth()->id())
                                <form method="POST" action="{{ route('users.destroy', $u) }}" data-confirm-password data-confirm="Delete this user?" data-confirm-title="Delete user account?" data-confirm-accept="Delete user" data-confirm-tone="danger" style="margin: 0; display: inline-flex; flex-shrink: 0;">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-secondary btn-sm" style="color: #dc2626; display: inline-flex; align-items: center; justify-content: center;" title="Delete user" aria-label="Delete user">
                                        <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                    </button>
                                </form>
                                @endif
                            </div>
                        </td>
                        @endcan
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" style="text-align: center; padding: 36px; color: #64748b;"><div class="lto-table-empty-state">No users found.</div></td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="gls-pagination-footer">
        {{ $users->links() }}
    </div>
</div>

@can('manage-user-accounts')
<!-- Create User Modal -->
<div class="gls-modal" id="addUserModal">
    <div class="modal-card" style="max-width: 620px; width: 95vw;">
        <div class="modal-header">
            <h3 class="modal-title">Create User Account</h3>
            <button type="button" class="modal-close" onclick="closeModal('addUserModal')">&times;</button>
        </div>
        <form method="POST" action="{{ route('users.store') }}" data-account-form data-form-mode="create">
            @csrf
            <input type="hidden" name="accessible_areas_submitted" value="1" data-areas-submitted-flag>
            <div class="modal-body">
                <div style="margin-bottom: 14px;">
                    <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Full Name <span style="color: red;">*</span></label>
                    <input type="text" name="name" class="form-control" placeholder="e.g. Juan Dela Cruz" required>
                </div>

                <p data-staff-code-hint hidden style="font-size: 12px; color: #475569; margin: 0 0 14px;">Staff Code: <strong data-staff-code-preview></strong><br><small>Assigned automatically when saved.</small></p>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Username <span style="color: red;">*</span></label>
                        <input type="text" name="username" class="form-control" placeholder="e.g. staff.negros" required>
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">System Role <span style="color: red;">*</span></label>
                        <select name="role" class="form-control" required>
                            @foreach($roles as $r)
                                <option value="{{ $r }}" @selected($r === \App\Models\User::ROLE_LTO_STAFF)>{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <!-- Area Checkboxes Section (for LTO Staff, LTO Admin, LTO Supervisor, Central Admin, CNC, CNC Staff, ITAdmin) -->
                <div class="user-area-checkbox-box" data-area-checkbox-section>
                    <div class="user-area-checkbox-header">
                        <span class="user-area-checkbox-title">
                            Area Access <span style="color: red;">*</span>
                            <span class="user-area-count-badge" data-area-count-badge>0 / {{ count($regions) }}</span>
                        </span>
                        <label class="user-area-select-all">
                            <input type="checkbox" data-area-select-all>
                            <span>All Areas</span>
                        </label>
                    </div>
                    <p class="user-area-hint" data-area-role-hint>Select the area(s) this user can access.</p>
                    <div class="user-area-checkbox-grid">
                        @foreach($regions as $r)
                            <label class="user-area-checkbox-item">
                                <input type="checkbox" name="accessible_areas[]" value="{{ $r }}" data-area-checkbox>
                                <span>{{ $r }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p data-area-validation-error hidden style="color: #dc2626; font-size: 11.5px; font-weight: 600; margin: 8px 0 0;">Please check at least one area.</p>
                </div>

                <!-- Specific Area / Brand / Branch Section (for Dealer Admin and GM) -->
                <div data-branch-assignment-section hidden>
                    <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                        <div>
                            <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Specific Area / Region <span style="color: red;">*</span></label>
                            <select name="region" id="addUserRegion" class="form-control" data-branch-region>
                                <option value="">Select Area / Region</option>
                                @foreach($regions as $r)
                                    <option value="{{ $r }}">{{ $r }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Brand <span style="color: red;">*</span></label>
                            <select name="brand" id="addUserBrand" class="form-control" data-branch-brand>
                                <option value="">Select Brand</option>
                                @foreach($brands as $b)
                                    <option value="{{ $b }}">{{ $b }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom: 14px;">
                        <label for="addUserBranch" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Branch / Office <span style="color: red;">*</span></label>
                        <select name="branch" id="addUserBranch" class="form-control" data-branch-select>
                            <option value="">Select Branch / Office</option>
                            @foreach($dealerBranches as $branch)
                                <option value="{{ $branch['branch'] }}" data-region="{{ $branch['region'] }}" data-brand="{{ $branch['brand'] }}">{{ $branch['label'] ?? $branch['branch'] }}</option>
                            @endforeach
                        </select>
                        <small style="color: #64748b; font-size: 11px; display: block; margin-top: 3px;">Area, brand, and branch stay synchronized automatically.</small>
                    </div>
                </div>

                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 12px;">
                    <div style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px;">Default Password</div>
                    <div style="font-size: 13px; color: #0f172a;">
                        Preset automatically for this role: <code data-default-password-preview style="font-weight: 700; color: #1d4ed8; overflow-wrap: anywhere;">GatewayLTOStaff2026</code>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addUserModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Create User</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit User Modal -->
<div class="gls-modal" id="editUserModal">
    <div class="modal-card" style="max-width: 620px; width: 95vw;">
        <div class="modal-header">
            <h3 class="modal-title">Edit Account: <span id="editUserTitle"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('editUserModal')">&times;</button>
        </div>
        <form method="POST" id="editUserForm" action="" data-account-form data-form-mode="edit">
            @csrf
            @method('PUT')
            <input type="hidden" name="accessible_areas_submitted" value="1" data-areas-submitted-flag>
            <div class="modal-body">
                <p data-staff-code-hint hidden style="font-size: 12px; color: #475569; margin: 0 0 14px;">Staff Code: <strong data-staff-code-preview></strong><br><small>Changing the primary area assigns the next code for that area.</small></p>

                <div style="margin-bottom: 14px;">
                    <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Full Name <span style="color: red;">*</span></label>
                    <input type="text" name="name" id="editName" class="form-control" required>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Username <span style="color: red;">*</span></label>
                        <input type="text" name="username" id="editUsername" class="form-control" required>
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">System Role <span style="color: red;">*</span></label>
                        <select name="role" id="editRole" class="form-control" required>
                            @foreach($roles as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <!-- Area Checkboxes Section -->
                <div class="user-area-checkbox-box" data-area-checkbox-section>
                    <div class="user-area-checkbox-header">
                        <span class="user-area-checkbox-title">
                            Area Access
                            <span class="user-area-count-badge" data-area-count-badge>0 / {{ count($regions) }}</span>
                        </span>
                        <label class="user-area-select-all">
                            <input type="checkbox" data-area-select-all>
                            <span>All Areas</span>
                        </label>
                    </div>
                    <p class="user-area-hint" data-area-role-hint>Check or uncheck areas to update what this user can access.</p>
                    <div class="user-area-checkbox-grid">
                        @foreach($regions as $r)
                            <label class="user-area-checkbox-item">
                                <input type="checkbox" name="accessible_areas[]" value="{{ $r }}" data-area-checkbox>
                                <span>{{ $r }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <!-- Specific Area / Brand / Branch Section (for Dealer Admin and GM) -->
                <div data-branch-assignment-section hidden>
                    <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                        <div>
                            <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Specific Area / Region <span style="color: red;">*</span></label>
                            <select name="region" id="editRegion" class="form-control" data-branch-region>
                                <option value="">Select Area / Region</option>
                                @foreach($regions as $r)
                                    <option value="{{ $r }}">{{ $r }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Brand <span style="color: red;">*</span></label>
                            <select name="brand" id="editBrand" class="form-control" data-branch-brand>
                                <option value="">Select Brand</option>
                                @foreach($brands as $b)
                                    <option value="{{ $b }}">{{ $b }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom: 14px;">
                        <label for="editBranch" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Branch / Office <span style="color: red;">*</span></label>
                        <select name="branch" id="editBranch" class="form-control" data-branch-select>
                            <option value="">Select Branch / Office</option>
                            @foreach($dealerBranches as $branch)
                                <option value="{{ $branch['branch'] }}" data-region="{{ $branch['region'] }}" data-brand="{{ $branch['brand'] }}">{{ $branch['label'] ?? $branch['branch'] }}</option>
                            @endforeach
                        </select>
                        <small style="color: #64748b; font-size: 11px; display: block; margin-top: 3px;">Dealer Admin and GM accounts are scoped to a specific Area, Branch, and Brand.</small>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editUserModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Update Account</button>
            </div>
        </form>
    </div>
</div>

<!-- Reset to Default Password Modal (IT Admin only) -->
<div class="gls-modal" id="resetPasswordModal" role="dialog" aria-modal="true" aria-labelledby="resetPasswordTitle" aria-describedby="resetPasswordDescription">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="resetPasswordTitle">Reset Password to Default: <span id="resetPasswordUserName"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('resetPasswordModal')" aria-label="Close password reset">&times;</button>
        </div>
        <form method="POST" id="resetPasswordForm" action="">
            @csrf
            @method('PUT')
            <input type="hidden" name="reset_user_id" id="resetPasswordUserId">
            <input type="hidden" name="reset_to_default" value="1">
            <div class="modal-body">
                <p id="resetPasswordDescription" style="font-size: 13px; color: #475569; margin: 0 0 14px;">This will reset the account's password to its preset role default password.</p>
                <p style="font-size: 13px; margin: 0; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 12px;">
                    Role default password: <code id="resetDefaultPassword" style="font-weight: 700; color: #1d4ed8; overflow-wrap: anywhere;"></code>
                </p>
            </div>
            <div class="modal-footer" style="flex-wrap: wrap;">
                <button type="button" class="btn btn-secondary" onclick="closeModal('resetPasswordModal')">Cancel</button>
                <button type="submit" class="btn btn-primary" name="reset_to_default" value="1">Reset to Default</button>
            </div>
        </form>
    </div>
</div>
@endcan
@endsection

@push('scripts')
@can('manage-user-accounts')
<script>
    const dealerBranches = {{ Illuminate\Support\Js::from($dealerBranches) }};
    const allRegions = {{ Illuminate\Support\Js::from($regions) }};
    const nextStaffCodes = {{ Illuminate\Support\Js::from($nextStaffCodes) }};
    const BRANCH_SCOPED_ROLES = [
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_DEALERS) }},
        'Dealers',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_GM) }},
    ];
    const DEFAULT_ALL_AREAS_ROLES = [
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_ADMIN) }},
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CENTRAL_ADMIN) }},
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_IT_ADMIN) }},
    ];
    const ROLE_HINTS = {
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_STAFF) }}: 'Check the area(s) this LTO Staff user can access.',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_ADMIN) }}: 'All areas are checked by default and editable per user.',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CENTRAL_ADMIN) }}: 'All areas are checked by default and editable per user.',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_IT_ADMIN) }}: 'All areas are checked by default and editable per user.',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_SUPERVISOR) }}: 'Check the area(s) this LTO Supervisor manages.',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CNC) }}: 'Check the specific region(s) (NCR, South Luzon, North Luzon, Palawan, etc.) this CNC user can access.',
        {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CNC_STAFF) }}: 'Check the specific region(s) this CNC Staff user can access (same functions as CNC).',
    };

    function defaultPasswordForRole(role) {
        const compact = String(role || '').replace(/\s+/g, '');
        return `Gateway${compact}2026`;
    }

    let allBrands = {{ Illuminate\Support\Js::from($brands) }};
    dealerBranches.forEach(entry => {
        if (entry.brand && !allBrands.includes(entry.brand)) {
            allBrands.push(entry.brand);
        }
    });
    allBrands.sort((a, b) => a.localeCompare(b));

    function getCheckedAreas(form) {
        return Array.from(form.querySelectorAll('[data-area-checkbox]:checked')).map(cb => cb.value);
    }

    function setCheckedAreas(form, areas) {
        const selected = new Set(Array.isArray(areas) ? areas : []);
        form.querySelectorAll('[data-area-checkbox]').forEach(cb => {
            cb.checked = selected.has(cb.value);
        });
        syncSelectAllState(form);
    }

    function syncSelectAllState(form) {
        const checkboxes = Array.from(form.querySelectorAll('[data-area-checkbox]'));
        const checkedCount = checkboxes.filter(cb => cb.checked).length;
        const selectAll = form.querySelector('[data-area-select-all]');
        const badge = form.querySelector('[data-area-count-badge]');
        const err = form.querySelector('[data-area-validation-error]');

        if (selectAll) {
            selectAll.checked = checkedCount === checkboxes.length && checkboxes.length > 0;
            selectAll.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
        }
        if (badge) {
            badge.textContent = checkedCount === checkboxes.length
                ? `All (${checkedCount}/${checkboxes.length})`
                : `${checkedCount} / ${checkboxes.length}`;
        }
        if (err && checkedCount > 0) {
            err.hidden = true;
        }
        syncStaffCodePreview(form);
    }

    function syncStaffCodePreview(form) {
        const hint = form.querySelector('[data-staff-code-hint]');
        if (!hint) return;
        const isLtoStaff = form.elements.role.value === {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_STAFF) }};
        hint.hidden = !isLtoStaff;
        if (!isLtoStaff) return;

        const checkedAreas = getCheckedAreas(form);
        const previewEl = form.querySelector('[data-staff-code-preview]');
        if (!previewEl) return;

        if (checkedAreas.length === 0) {
            previewEl.textContent = 'Select at least one area';
            return;
        }

        const isAll = checkedAreas.length === allRegions.length;
        const seqKey = isAll ? 'ALL' : checkedAreas[0];
        const code = form.dataset.staffRegion === seqKey && form.dataset.staffCode
            ? form.dataset.staffCode
            : (nextStaffCodes[seqKey] || 'S1');

        if (isAll) {
            previewEl.textContent = `${code} - All Areas`;
        } else if (checkedAreas.length === 1) {
            previewEl.textContent = `${code} - ${checkedAreas[0]}`;
        } else {
            previewEl.textContent = `${code} - ${checkedAreas[0]} (+${checkedAreas.length - 1} more)`;
        }
    }

    function syncBranchCascading(form, changedField = null) {
        const regionEl = form.querySelector('[data-branch-region]');
        const brandEl = form.querySelector('[data-branch-brand]');
        const branchEl = form.querySelector('[data-branch-select]');
        if (!regionEl || !brandEl || !branchEl) return;

        if (changedField === 'branch' && branchEl.value) {
            const foundBranch = dealerBranches.find(b => b.branch.toUpperCase() === branchEl.value.trim().toUpperCase());
            if (foundBranch) {
                regionEl.value = foundBranch.region;
                brandEl.value = foundBranch.brand;
            }
        }

        let selectedRegion = regionEl.value;
        let selectedBrand = brandEl.value;
        let selectedBranch = branchEl.value;

        if (changedField === 'brand') {
            const branchesForBrand = selectedBrand
                ? dealerBranches.filter(b => b.brand === selectedBrand)
                : dealerBranches;
            const compatibleRegions = new Set(branchesForBrand.map(b => b.region));

            if (selectedRegion && !compatibleRegions.has(selectedRegion)) {
                selectedRegion = '';
            }

            regionEl.replaceChildren(new Option('Select Area / Region', ''));
            allRegions.forEach(r => {
                if (!selectedBrand || compatibleRegions.has(r)) {
                    regionEl.appendChild(new Option(r, r));
                }
            });
            regionEl.value = selectedRegion;

            const branchesInRegion = selectedRegion
                ? dealerBranches.filter(b => b.region === selectedRegion)
                : dealerBranches;
            const compatibleBrands = new Set(branchesInRegion.map(b => b.brand));

            brandEl.replaceChildren(new Option('Select Brand', ''));
            allBrands.forEach(b => {
                if (!selectedRegion || compatibleBrands.has(b)) {
                    brandEl.appendChild(new Option(b, b));
                }
            });
            brandEl.value = selectedBrand;
        } else {
            const branchesInRegion = selectedRegion
                ? dealerBranches.filter(b => b.region === selectedRegion)
                : dealerBranches;
            const compatibleBrands = new Set(branchesInRegion.map(b => b.brand));

            if (selectedBrand && !compatibleBrands.has(selectedBrand)) {
                selectedBrand = '';
            }

            brandEl.replaceChildren(new Option('Select Brand', ''));
            allBrands.forEach(b => {
                if (!selectedRegion || compatibleBrands.has(b)) {
                    brandEl.appendChild(new Option(b, b));
                }
            });
            brandEl.value = selectedBrand;

            const activeBrand = brandEl.value;
            const branchesForBrand = activeBrand
                ? dealerBranches.filter(b => b.brand === activeBrand)
                : dealerBranches;
            const compatibleRegions = new Set(branchesForBrand.map(b => b.region));

            regionEl.replaceChildren(new Option('Select Area / Region', ''));
            allRegions.forEach(r => {
                if (!activeBrand || compatibleRegions.has(r)) {
                    regionEl.appendChild(new Option(r, r));
                }
            });
            regionEl.value = selectedRegion;
        }

        const finalRegion = regionEl.value;
        const finalBrand = brandEl.value;

        const compatibleBranches = dealerBranches.filter(b => {
            const matchRegion = !finalRegion || b.region === finalRegion;
            const matchBrand = !finalBrand || b.brand === finalBrand;
            return matchRegion && matchBrand;
        });

        branchEl.replaceChildren(new Option('Select Branch / Office', ''));
        compatibleBranches.forEach(b => {
            const opt = new Option(b.label || b.branch, b.branch);
            opt.dataset.region = b.region;
            opt.dataset.brand = b.brand;
            branchEl.appendChild(opt);
        });

        const matchingBranch = selectedBranch
            ? compatibleBranches.find(b => b.branch.toUpperCase() === selectedBranch.trim().toUpperCase())
            : null;
        branchEl.value = matchingBranch ? matchingBranch.branch : '';
    }

    function syncAccountFormMode(form, { applyRoleDefaults = false } = {}) {
        const role = form.elements.role.value;
        const isBranchRole = BRANCH_SCOPED_ROLES.includes(role);
        const areaSection = form.querySelector('[data-area-checkbox-section]');
        const branchSection = form.querySelector('[data-branch-assignment-section]');
        const submittedFlag = form.querySelector('[data-areas-submitted-flag]');
        const regionEl = form.querySelector('[data-branch-region]');
        const brandEl = form.querySelector('[data-branch-brand]');
        const branchEl = form.querySelector('[data-branch-select]');
        const hintEl = form.querySelector('[data-area-role-hint]');

        if (areaSection) {
            areaSection.hidden = isBranchRole;
            areaSection.querySelectorAll('input[type="checkbox"]').forEach(cb => {
                cb.disabled = isBranchRole;
            });
        }
        if (submittedFlag) {
            submittedFlag.disabled = isBranchRole;
        }
        if (branchSection) {
            branchSection.hidden = !isBranchRole;
        }
        if (regionEl) {
            regionEl.disabled = !isBranchRole;
            regionEl.required = isBranchRole;
        }
        if (brandEl) {
            brandEl.disabled = !isBranchRole;
            brandEl.required = isBranchRole;
        }
        if (branchEl) {
            branchEl.disabled = !isBranchRole;
            branchEl.required = isBranchRole;
        }
        if (hintEl && !isBranchRole) {
            hintEl.textContent = ROLE_HINTS[role] || 'Select the area(s) this user can access.';
        }

        if (isBranchRole) {
            syncBranchCascading(form, 'branch');
        } else if (applyRoleDefaults) {
            if (DEFAULT_ALL_AREAS_ROLES.includes(role)) {
                setCheckedAreas(form, allRegions);
            } else {
                setCheckedAreas(form, []);
            }
        } else {
            syncSelectAllState(form);
        }

        const passwordPreviewEl = form.querySelector('[data-default-password-preview]');
        if (passwordPreviewEl) {
            passwordPreviewEl.textContent = defaultPasswordForRole(role);
        }

        syncStaffCodePreview(form);
    }

    document.querySelectorAll('[data-account-form]').forEach(form => {
        const isCreate = form.dataset.formMode === 'create';
        const selectAll = form.querySelector('[data-area-select-all]');
        const regionEl = form.querySelector('[data-branch-region]');
        const brandEl = form.querySelector('[data-branch-brand]');
        const branchEl = form.querySelector('[data-branch-select]');

        form.elements.role.addEventListener('change', () => {
            const prevRole = form.dataset.previousRole || '';
            const nextRole = form.elements.role.value;
            const applyDefaults = isCreate
                || (BRANCH_SCOPED_ROLES.includes(prevRole) && !BRANCH_SCOPED_ROLES.includes(nextRole))
                || (nextRole === {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_ADMIN) }} && prevRole !== nextRole);
            form.dataset.previousRole = nextRole;
            syncAccountFormMode(form, { applyRoleDefaults: applyDefaults });
        });

        if (selectAll) {
            selectAll.addEventListener('change', () => {
                setCheckedAreas(form, selectAll.checked ? allRegions : []);
            });
        }

        form.querySelectorAll('[data-area-checkbox]').forEach(cb => {
            cb.addEventListener('change', () => syncSelectAllState(form));
        });

        if (regionEl) regionEl.addEventListener('change', () => syncBranchCascading(form, 'region'));
        if (brandEl) brandEl.addEventListener('change', () => syncBranchCascading(form, 'brand'));
        if (branchEl) branchEl.addEventListener('change', () => syncBranchCascading(form, 'branch'));

        form.addEventListener('submit', event => {
            if (!isCreate) return;
            const role = form.elements.role.value;
            if (!BRANCH_SCOPED_ROLES.includes(role) && getCheckedAreas(form).length === 0) {
                event.preventDefault();
                const err = form.querySelector('[data-area-validation-error]');
                if (err) err.hidden = false;
            }
        });

        syncAccountFormMode(form, { applyRoleDefaults: isCreate });
    });

    function openModal(id) {
        document.getElementById(id).classList.add('open');
    }
    function closeModal(id) {
        document.getElementById(id).classList.remove('open');
    }

    function openAddUserModal() {
        const addForm = document.querySelector('#addUserModal [data-account-form]');
        if (addForm) {
            addForm.reset();
            addForm.elements.role.value = {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_LTO_STAFF) }};
            const err = addForm.querySelector('[data-area-validation-error]');
            if (err) err.hidden = true;
            syncAccountFormMode(addForm, { applyRoleDefaults: true });
        }
        openModal('addUserModal');
    }

    function editUserModal(button) {
        const user = JSON.parse(button.dataset.user);
        const editForm = document.getElementById('editUserForm');
        editForm.dataset.staffCode = user.staff_code || '';
        editForm.dataset.staffRegion = (Array.isArray(user.accessible_areas) && user.accessible_areas.length === allRegions.length)
            ? 'ALL'
            : ((Array.isArray(user.accessible_areas) && user.accessible_areas[0]) || user.region || '');
        editForm.dataset.previousRole = user.role === 'Dealers'
            ? {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_DEALERS) }}
            : (user.role ?? '');
        editForm.dataset.snapOnSubmit = `tr[data-table-row-key="${user.id}"]`;
        document.getElementById('editUserTitle').textContent = user.name;

        document.getElementById('editName').value = user.name ?? '';
        document.getElementById('editUsername').value = user.username ?? '';
        document.getElementById('editRole').value = user.role === 'Dealers'
            ? {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_DEALERS) }}
            : (user.role ?? '');

        // Reset branch dropdown options to full list before populating
        const regionEl = document.getElementById('editRegion');
        const brandEl = document.getElementById('editBrand');
        const branchEl = document.getElementById('editBranch');
        regionEl.value = '';
        brandEl.value = '';
        branchEl.value = '';
        syncBranchCascading(editForm);
        regionEl.value = user.region ?? '';
        brandEl.value = user.brand ?? '';
        syncBranchCascading(editForm);
        branchEl.value = user.branch ?? '';
        syncBranchCascading(editForm, 'branch');

        setCheckedAreas(editForm, Array.isArray(user.accessible_areas) ? user.accessible_areas : []);

        editForm.action = button.dataset.updateUrl;
        syncAccountFormMode(editForm, { applyRoleDefaults: false });
        openModal('editUserModal');
    }

    function resetPasswordModal(button) {
        const form = document.getElementById('resetPasswordForm');
        form.reset();
        form.action = button.dataset.resetUrl;
        form.dataset.snapOnSubmit = `tr[data-table-row-key="${button.dataset.resetUserId}"]`;
        document.getElementById('resetPasswordUserName').textContent = button.dataset.userName;
        document.getElementById('resetPasswordUserId').value = button.dataset.resetUserId;
        document.getElementById('resetDefaultPassword').textContent = button.dataset.defaultPassword;
        openModal('resetPasswordModal');
    }

    @if($errors->resetPassword->any())
        const resetUserId = {{ Illuminate\Support\Js::from((string) old('reset_user_id')) }};
        const resetButton = Array.from(document.querySelectorAll('[data-reset-user-id]'))
            .find(button => button.dataset.resetUserId === resetUserId);
        if (resetButton) resetPasswordModal(resetButton);
    @endif
</script>
@endcan
@endpush
