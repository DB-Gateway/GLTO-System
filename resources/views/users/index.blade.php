@extends('layouts.app')

@section('content')
<div style="margin-bottom: 20px; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 14px;">
    @can('manage-user-accounts')
    <button type="button" class="btn btn-secondary" onclick="openModal('addBranchModal')">
        <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
        Add Branch
    </button>
    <button type="button" class="btn btn-primary" onclick="openModal('addUserModal')">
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
                    <optgroup label="CNC regions">
                        @foreach($cncRegions as $key => $label)
                            <option value="{{ $key }}" @selected(request('region') === $key)>{{ $label }}</option>
                        @endforeach
                    </optgroup>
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
                <input type="text" name="search" class="form-control" value="{{ request('search') }}" placeholder="Name, email, username, staff code, branch...">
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
                    <th>Email Address</th>
                    <th>Region / Area</th>
                    <th>Branch / Assignment</th>
                    <th>Status</th>
                    @can('manage-user-accounts')
                        <th>Actions</th>
                    @endcan
                </tr>
            </thead>
            <tbody>
                @forelse($users as $u)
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
                            @elseif($u->isCNC())
                                <span class="badge" style="background: #e0e7ff; color: #3730a3;" title="Credit and Collection">CNC</span>
                            @elseif($u->isLTOAdmin())
                                <span class="badge" style="background: #ccfbf1; color: #0f766e;">LTO Admin</span>
                            @elseif($u->isLTOSupervisor())
                                <span class="badge" style="background: #fef3c7; color: #b45309;">LTO Supervisor</span>
                            @elseif($u->role === 'LTO Staff')
                                <span class="badge" style="background: #e0f2fe; color: #0369a1;">LTO Staff</span>
                            @else
                                <span class="badge" style="background: #dcfce7; color: #15803d;">Dealers</span>
                            @endif
                        </td>
                        <td><span style="font-family: monospace;">{{ $u->username ?: '-' }}</span></td>
                        <td>{{ $u->email }}</td>
                        <td>
                            <span class="badge" style="background: #f1f5f9; color: #0f172a; font-weight: 700;">
                                {{ $u->isCNC() ? ($cncRegions[$u->cncGroup()] ?? 'Unassigned') : ($u->isCentralAdmin() ? 'Brand-wide' : ($u->region ?: 'NCR')) }}
                            </span>
                            @if($u->isDealers() || $u->isGM() || $u->isLTOStaff() || $u->isLTOSupervisor())
                                @php $assignedCnc = $u->assignedCncGroup(); @endphp
                                @if($assignedCnc)
                                    <div style="font-size: 11px; color: #64748b; margin-top: 3px;">
                                        CNC: {{ $cncRegions[$assignedCnc] ?? $assignedCnc }}
                                        @if($u->isDealers() || $u->isGM())
                                            &middot; {{ $u->designatedLtoDepartment() }}
                                        @endif
                                    </div>
                                @endif
                            @endif
                        </td>
                        <td>
                            <div>{{ $u->isCNC() ? 'Credit and Collection' : ($u->isCentralAdmin() ? 'All dealers in brand' : ($u->branch ?: 'General Operations')) }}</div>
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
                            <div style="display: flex; flex-wrap: wrap; gap: 6px;">
                                @if($u->isDealerGM())
                                    <span style="font-size: 11px; color: #64748b; align-self: center;">Retired brand account</span>
                                @else
                                <button type="button" class="btn btn-secondary btn-sm"
                                        data-user="{{ json_encode($u->only(['id', 'name', 'username', 'email', 'role', 'brand', 'branch', 'region', 'staff_code'])) }}"
                                        data-update-url="{{ route('users.update', $u) }}" onclick="editUserModal(this)">
                                    Edit
                                </button>
                                <button type="button" class="btn btn-secondary btn-sm"
                                        data-reset-user-id="{{ $u->id }}" data-user-name="{{ $u->name }}"
                                        data-reset-url="{{ route('users.password.reset', $u) }}" onclick="resetPasswordModal(this)">
                                    Reset Password
                                </button>
                                @endif
                                @if($u->id !== auth()->id())
                                <form method="POST" action="{{ route('users.destroy', $u) }}" data-confirm-password data-confirm="Delete this user?" data-confirm-title="Delete user account?" data-confirm-accept="Delete user" data-confirm-tone="danger" style="margin: 0;">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-secondary btn-sm" style="color: #dc2626;">&times;</button>
                                </form>
                                @endif
                            </div>
                        </td>
                        @endcan
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 36px; color: #64748b;"><div class="lto-table-empty-state">No users found.</div></td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="gls-pagination-footer">
        {{ $users->links() }}
    </div>
</div>

<!-- Role Matrix -->
@php
    $roleTablePrefs = is_array(auth()->user()->table_preferences['role-permissions'] ?? null)
        ? auth()->user()->table_preferences['role-permissions']
        : [];
    $savedRoleTableWidth = is_numeric($roleTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $roleTablePrefs['table_width'])) : null;
    $savedRoleTableHeight = is_numeric($roleTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $roleTablePrefs['table_height'])) : null;
@endphp
<div class="table-card {{ $savedRoleTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" style="margin-top:20px;@if($savedRoleTableWidth !== null) --lto-table-width: {{ $savedRoleTableWidth }}px;@endif">
    <div class="lto-table-heading"><h2>Operational role permissions</h2></div>
    <div class="table-responsive {{ $savedRoleTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedRoleTableHeight !== null) style="--lto-table-height: {{ $savedRoleTableHeight }}px;" @endif>
        <table class="gls-table lto-style-table" data-table-key="role-permissions" data-table-label="Role permissions" data-table-fill-width="true" data-resizable-columns data-resizable-table>
            <thead><tr><th>Role</th><th>Vehicle records</th><th>Payment requests &amp; attachments</th><th>Administrative functions</th></tr></thead>
            <tbody>
                <tr><td><strong>LTO Staff</strong></td><td>View, export, encode, edit and import within assigned area</td><td>Create and import requests; upload OR and CR attachments within assigned area</td><td>Area transfers</td></tr>
                <tr><td><strong>LTO Admin</strong></td><td>View and export across all areas</td><td>View and export requests; view and download OR/CR across all areas</td><td>Edit LTO / PNP / MISC fee rates across all regions</td></tr>
                <tr><td><strong>Dealers</strong></td><td>View and export their assigned branch</td><td>View and export their branch's requests and documents</td><td>View fee rates within the assigned area</td></tr>
                <tr><td><strong>GM</strong></td><td>View assigned branch records and requests</td><td>View documents for the assigned branch</td><td>Read-only; uploads disabled</td></tr>
                <tr><td><strong>Central Admin</strong></td><td>View and filter dealers within their assigned brand</td><td>View requests, uploaded documents, and dealer receipt status</td><td>View and export only; no record changes or uploads</td></tr>
                <tr><td><strong>CNC (Credit and Collection)</strong></td><td>View vehicles within assigned Luzon or VisMin region</td><td>View requests and documents for vehicles in the assigned region</td><td>Confirm Bank Transmittal in the assigned region</td></tr>
                <tr><td><strong>ITAdmin</strong></td><td>View and export across all areas; delete with password</td><td>View and export across all areas; undo or delete with password</td><td>Manage accounts, undo transfer steps, and reset LTO data</td></tr>
                <tr><td><strong>LTO Supervisor</strong></td><td>View and export within assigned area</td><td>View, export, approve, verify attachments, return corrections and complete/finish requests in assigned area</td><td>Area transfers</td></tr>
            </tbody>
        </table>
    </div>
</div>
@can('manage-user-accounts')
<div class="gls-modal" id="addUserModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Create User Account</h3>
            <button type="button" class="modal-close" onclick="closeModal('addUserModal')">&times;</button>
        </div>
        <form method="POST" action="{{ route('users.store') }}" data-account-form>
            @csrf
            <div class="modal-body">
                <div style="margin-bottom: 14px;">
                    <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Full Name <span style="color: red;">*</span></label>
                    <input type="text" name="name" class="form-control" placeholder="e.g. Juan Dela Cruz" required>
                </div>

                <p data-staff-code-hint hidden style="font-size: 12px; color: #475569; margin: 0 0 14px;">Staff Code: <strong data-staff-code-preview></strong><br><small>Assigned automatically when saved.</small></p>
                <p data-cnc-assignment-hint hidden style="font-size: 12px; color: #475569; margin: 0 0 14px;">Choose the Luzon or VisMin region this account will handle.</p>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Username</label>
                        <input type="text" name="username" class="form-control" placeholder="e.g. staff.negros">
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Email Address <span style="color: red;">*</span></label>
                        <input type="email" name="email" class="form-control" placeholder="e.g. staff.negros@glps.gateway.com" required>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">System Role <span style="color: red;">*</span></label>
                        <select name="role" class="form-control" required>
                            @foreach($roles as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Area / Region <span style="color: red;">*</span></label>
                        <select name="region" id="addUserRegion" class="form-control" data-add-assignment-region required>
                            <option value="">Select Area / Region</option>
                            @foreach($regions as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Brand (for Dealers and Central Admin)</label>
                        <select name="brand" id="addUserBrand" class="form-control" data-add-assignment-brand>
                            <option value="">None / Corporate</option>
                            @foreach($brands as $b)
                                <option value="{{ $b }}">{{ $b }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                            <label for="addUserBranch" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 0;">Branch / Office</label>
                            <button type="button" class="btn btn-link" style="font-size: 11px; padding: 0; color: #0284c7; text-decoration: underline; background: none; border: none; cursor: pointer;" onclick="openModal('addBranchModal')">
                                + Add Branch
                            </button>
                        </div>
                        <select name="branch" id="addUserBranch" class="form-control" data-add-assignment-branch>
                            <option value="">Select Branch / Office</option>
                            @foreach($dealerBranches as $branch)
                                <option value="{{ $branch['branch'] }}" data-region="{{ $branch['region'] }}" data-brand="{{ $branch['brand'] }}">{{ $branch['label'] ?? $branch['branch'] }}</option>
                            @endforeach
                        </select>
                        <small style="color: #64748b; font-size: 11px; display: block; margin-top: 3px;">Branches and brands adjust automatically with the selected area region.</small>
                    </div>
                </div>

                <div>
                    <label for="createUserPassword" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Temporary Password <span style="color: red;">*</span></label>
                    <input id="createUserPassword" type="password" name="password" class="form-control" placeholder="Minimum 8 characters" minlength="8" autocomplete="new-password" required>
                    <p style="font-size: 12px; color: #64748b; margin: 8px 0 0;">The user must choose a different password when they first sign in.</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addUserModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Create User</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
<div class="gls-modal" id="editUserModal">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title">Edit Account: <span id="editUserTitle"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('editUserModal')">&times;</button>
        </div>
        <form method="POST" id="editUserForm" action="" data-account-form>
            @csrf
            @method('PUT')
            <div class="modal-body">
                <p data-staff-code-hint hidden style="font-size: 12px; color: #475569; margin: 0 0 14px;">Staff Code: <strong data-staff-code-preview></strong><br><small>Moving to another area assigns the next code in that area.</small></p>
                <p data-cnc-assignment-hint hidden style="font-size: 12px; color: #475569; margin: 0 0 14px;">Choose the Luzon or VisMin region this account will handle.</p>
                <div style="margin-bottom: 14px;">
                    <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Full Name</label>
                    <input type="text" name="name" id="editName" class="form-control" required>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Username</label>
                        <input type="text" name="username" id="editUsername" class="form-control">
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Email Address</label>
                        <input type="email" name="email" id="editEmail" class="form-control" required>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">System Role</label>
                        <select name="role" id="editRole" class="form-control" required>
                            @foreach($roles as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Area / Region</label>
                        <select name="region" id="editRegion" class="form-control">
                            <option value="">Select Area / Region</option>
                            <optgroup label="Areas" data-standard-region-options>
                                @foreach($regions as $r)
                                    <option value="{{ $r }}">{{ $r }}</option>
                                @endforeach
                            </optgroup>
                            <optgroup label="CNC regions" data-cnc-region-options hidden disabled>
                                @foreach($cncRegions as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </optgroup>
                        </select>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Brand</label>
                        <select name="brand" id="editBrand" class="form-control">
                            <option value="">None / Corporate</option>
                            @foreach($brands as $b)
                                <option value="{{ $b }}">{{ $b }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Branch / Office</label>
                        <input type="text" name="branch" id="editBranch" class="form-control" list="dealerBranchOptions">
                        <small>Dealers must use a listed dealership; its area and brand are assigned automatically.</small>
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

<datalist id="dealerBranchOptions">
    @foreach($dealerBranches as $branch)
        <option value="{{ $branch['branch'] }}">{{ $branch['region'] }}</option>
    @endforeach
</datalist>
<datalist id="addDealerBranchOptions">
    @foreach($dealerBranches as $branch)
        <option value="{{ $branch['branch'] }}" label="{{ $branch['region'] }} - {{ $branch['brand'] }}"></option>
    @endforeach
</datalist>

<div class="gls-modal" id="addBranchModal" role="dialog" aria-modal="true" aria-labelledby="addBranchTitle">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="addBranchTitle">Add New Branch</h3>
            <button type="button" class="modal-close" onclick="closeModal('addBranchModal')">&times;</button>
        </div>
        <form method="POST" id="addBranchForm" action="{{ route('branches.store') }}">
            @csrf
            <div class="modal-body">
                <div id="addBranchAlert" style="display: none; padding: 10px 14px; margin-bottom: 14px; border-radius: 6px; font-size: 13px;"></div>

                <div style="margin-bottom: 14px;">
                    <label for="newBranchName" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Branch / Dealership Name <span style="color: red;">*</span></label>
                    <input type="text" id="newBranchName" name="branch" class="form-control" placeholder="e.g. Toyota Pasig or Honda Taguig" required>
                </div>

                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-bottom: 14px;">
                    <div>
                        <label for="newBranchRegion" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Area / Region <span style="color: red;">*</span></label>
                        <select id="newBranchRegion" name="region" class="form-control" required>
                            <option value="">Select Region</option>
                            @foreach($regions as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="newBranchBrand" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Brand <span style="color: red;">*</span></label>
                        <input type="text" id="newBranchBrand" name="brand" list="newBranchBrandSuggestions" class="form-control" placeholder="Select or type brand" required>
                        <datalist id="newBranchBrandSuggestions">
                            @foreach($brands as $b)
                                <option value="{{ $b }}">
                            @endforeach
                        </datalist>
                    </div>
                </div>

                <div>
                    <label for="newBranchLabel" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">Display Label (optional)</label>
                    <input type="text" id="newBranchLabel" name="label" class="form-control" placeholder="Defaults to branch name if left empty">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addBranchModal')">Cancel</button>
                <button type="submit" id="saveBranchSubmitBtn" class="btn btn-primary">Save Branch</button>
            </div>
        </form>
    </div>
</div>

<div class="gls-modal" id="resetPasswordModal" role="dialog" aria-modal="true" aria-labelledby="resetPasswordTitle" aria-describedby="resetPasswordDescription">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="resetPasswordTitle">Reset Password: <span id="resetPasswordUserName"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('resetPasswordModal')" aria-label="Close password reset">&times;</button>
        </div>
        <form method="POST" id="resetPasswordForm" action="">
            @csrf
            @method('PUT')
            <input type="hidden" name="reset_user_id" id="resetPasswordUserId">
            <div class="modal-body">
                <p id="resetPasswordDescription" style="font-size: 13px; color: #475569; margin: 0 0 18px;">Set a temporary password without the user's old password. Share it with the user; they must change it when they sign in again.</p>
                @if($errors->resetPassword->any())
                    <div role="alert" style="color: #b91c1c; font-size: 13px; margin-bottom: 14px;">
                        @foreach($errors->resetPassword->all() as $message)
                            <p>{{ $message }}</p>
                        @endforeach
                    </div>
                @endif
                <div style="margin-bottom: 14px;">
                    <label for="resetTemporaryPassword" style="display: block; font-size: 12px; font-weight: 700; margin-bottom: 6px;">Temporary Password</label>
                    <input id="resetTemporaryPassword" name="password" type="password" class="form-control" minlength="8" autocomplete="new-password" required>
                </div>
                <div>
                    <label for="resetPasswordConfirmation" style="display: block; font-size: 12px; font-weight: 700; margin-bottom: 6px;">Confirm Temporary Password</label>
                    <input id="resetPasswordConfirmation" name="password_confirmation" type="password" class="form-control" minlength="8" autocomplete="new-password" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('resetPasswordModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Reset Password</button>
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
    const cncRegions = {{ Illuminate\Support\Js::from($cncRegions) }};
    const nextStaffCodes = {{ Illuminate\Support\Js::from($nextStaffCodes) }};
    function syncStaffCodePreview(form) {
        const hint = form.querySelector('[data-staff-code-hint]');
        hint.hidden = form.elements.role.value !== 'LTO Staff';
        const region = form.elements.region.value;
        const code = form.dataset.staffRegion === region && form.dataset.staffCode
            ? form.dataset.staffCode
            : (nextStaffCodes[region] || 'S1');
        form.querySelector('[data-staff-code-preview]').textContent = region
            ? `${code} - ${region}`
            : 'Select an area / region';
    }
    let allBrands = {{ Illuminate\Support\Js::from($brands) }};
    dealerBranches.forEach(entry => {
        if (entry.brand && !allBrands.includes(entry.brand)) {
            allBrands.push(entry.brand);
        }
    });
    allBrands.sort((a, b) => a.localeCompare(b));

    document.querySelectorAll('[data-account-form]').forEach(form => {
        const syncAccountAssignment = () => {
            const isCnc = form.elements.role.value === {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CNC) }};
            const isBranchRole = ['Dealers', {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_GM) }}].includes(form.elements.role.value);
            const isBrandRole = form.elements.role.value === {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CENTRAL_ADMIN) }};
            const { region, brand, branch } = form.elements;
            const standardRegionOptions = region.querySelector('[data-standard-region-options]');
            const cncRegionOptions = region.querySelector('[data-cnc-region-options]');
            if (standardRegionOptions && cncRegionOptions) {
                standardRegionOptions.hidden = standardRegionOptions.disabled = isCnc;
                cncRegionOptions.hidden = cncRegionOptions.disabled = !isCnc;
            }
            region.disabled = isBrandRole;
            region.required = isCnc || isBranchRole || ['LTO Staff', 'LTO Supervisor'].includes(form.elements.role.value);
            branch.disabled = isBrandRole || isCnc;
            branch.required = isBranchRole;
            brand.disabled = isCnc || isBranchRole;
            brand.required = isBrandRole;
            const regionChoices = isCnc ? Object.keys(cncRegions) : allRegions;
            if (isBrandRole || (region.value && !regionChoices.includes(region.value))) {
                region.value = '';
            }
            if (isBrandRole || isCnc) {
                branch.value = '';
                if (isCnc) brand.value = '';
            }
            const hint = form.querySelector('[data-cnc-assignment-hint]');
            if (hint) {
                hint.hidden = !isCnc;
            }
            if (!isBranchRole) return;
            const dealerBranch = dealerBranches.find(entry => entry.branch.toUpperCase() === branch.value.trim().toUpperCase());
            if (dealerBranch) {
                region.value = dealerBranch.region;
                brand.value = dealerBranch.brand;
            }
        };
        form.elements.branch.addEventListener('change', syncAccountAssignment);
        form.elements.role.addEventListener('change', syncAccountAssignment);
        form.addEventListener('account-assignment-changed', syncAccountAssignment);
        form.addEventListener('account-assignment-changed', () => syncStaffCodePreview(form));
        form.addEventListener('change', () => syncStaffCodePreview(form));
        syncAccountAssignment();
        syncStaffCodePreview(form);
    });

    const addUserForm = document.querySelector('#addUserModal [data-account-form]');
    const addUserRegion = addUserForm.elements.region;
    const addUserBrand = addUserForm.elements.brand;
    const addUserBranch = addUserForm.elements.branch;
    const addUserBranchDatalist = document.getElementById('addDealerBranchOptions');

    function syncAddUserAssignment(changedField = null) {
        const isCnc = addUserForm.elements.role.value === {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CNC) }};
        const isBranchRole = ['Dealers', {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_GM) }}].includes(addUserForm.elements.role.value);
        const isBrandRole = addUserForm.elements.role.value === {{ Illuminate\Support\Js::from(\App\Models\User::ROLE_CENTRAL_ADMIN) }};
        addUserRegion.disabled = isBrandRole;
        addUserBranch.disabled = isBrandRole || isCnc;
        addUserBrand.disabled = isCnc || isBranchRole;
        addUserRegion.required = !isBrandRole;
        addUserBranch.required = isBranchRole;
        addUserBrand.required = isBrandRole;
        if (isCnc) {
            const selectedRegion = addUserRegion.value;
            addUserRegion.replaceChildren(new Option('Select Area / Region', ''));
            for (const [region, label] of Object.entries(cncRegions)) {
                addUserRegion.appendChild(new Option(label, region));
            }
            addUserRegion.value = Object.keys(cncRegions).includes(selectedRegion) ? selectedRegion : '';
            return;
        }
        if (isBrandRole) {
            return;
        }

        if (changedField === 'branch' && addUserBranch.value) {
            const foundBranch = dealerBranches.find(b => b.branch.toUpperCase() === addUserBranch.value.trim().toUpperCase());
            if (foundBranch) {
                addUserRegion.value = foundBranch.region;
                addUserBrand.value = foundBranch.brand;
            }
        }

        let selectedRegion = addUserRegion.value;
        let selectedBrand = addUserBrand.value;
        let selectedBranch = addUserBranch.value;

        if (changedField === 'brand') {
            const branchesForBrand = selectedBrand
                ? dealerBranches.filter(b => b.brand === selectedBrand)
                : dealerBranches;
            const compatibleRegions = new Set(branchesForBrand.map(b => b.region));

            if (selectedRegion && !compatibleRegions.has(selectedRegion)) {
                selectedRegion = '';
                addUserRegion.value = '';
            }

            addUserRegion.innerHTML = '<option value="">Select Area / Region</option>';
            allRegions.forEach(r => {
                if (!selectedBrand || compatibleRegions.has(r)) {
                    addUserRegion.appendChild(new Option(r, r));
                }
            });
            addUserRegion.value = selectedRegion;

            const branchesInRegion = selectedRegion
                ? dealerBranches.filter(b => b.region === selectedRegion)
                : dealerBranches;
            const compatibleBrands = new Set(branchesInRegion.map(b => b.brand));

            addUserBrand.innerHTML = '<option value="">None / Corporate</option>';
            allBrands.forEach(b => {
                if (!selectedRegion || compatibleBrands.has(b)) {
                    addUserBrand.appendChild(new Option(b, b));
                }
            });
            addUserBrand.value = selectedBrand;
        } else {
            const branchesInRegion = selectedRegion
                ? dealerBranches.filter(b => b.region === selectedRegion)
                : dealerBranches;
            const compatibleBrands = new Set(branchesInRegion.map(b => b.brand));

            if (selectedBrand && !compatibleBrands.has(selectedBrand)) {
                selectedBrand = '';
                addUserBrand.value = '';
            }

            addUserBrand.innerHTML = '<option value="">None / Corporate</option>';
            allBrands.forEach(b => {
                if (!selectedRegion || compatibleBrands.has(b)) {
                    addUserBrand.appendChild(new Option(b, b));
                }
            });
            addUserBrand.value = selectedBrand;

            const activeBrand = addUserBrand.value;
            const branchesForBrand = activeBrand
                ? dealerBranches.filter(b => b.brand === activeBrand)
                : dealerBranches;
            const compatibleRegions = new Set(branchesForBrand.map(b => b.region));

            addUserRegion.innerHTML = '<option value="">Select Area / Region</option>';
            allRegions.forEach(r => {
                if (!activeBrand || compatibleRegions.has(r)) {
                    addUserRegion.appendChild(new Option(r, r));
                }
            });
            addUserRegion.value = selectedRegion;
        }

        const finalRegion = addUserRegion.value;
        const finalBrand = addUserBrand.value;

        const compatibleBranches = dealerBranches.filter(b => {
            const matchRegion = !finalRegion || b.region === finalRegion;
            const matchBrand = !finalBrand || b.brand === finalBrand;
            return matchRegion && matchBrand;
        });

        addUserBranch.innerHTML = '<option value="">Select Branch / Office</option>';
        compatibleBranches.forEach(b => {
            const opt = new Option(b.label || b.branch, b.branch);
            opt.dataset.region = b.region;
            opt.dataset.brand = b.brand;
            addUserBranch.appendChild(opt);
        });

        if (selectedBranch && compatibleBranches.some(b => b.branch.toUpperCase() === selectedBranch.toUpperCase())) {
            addUserBranch.value = selectedBranch;
        } else {
            addUserBranch.value = '';
        }

        if (addUserBranchDatalist) {
            addUserBranchDatalist.innerHTML = '';
            compatibleBranches.forEach(b => {
                const opt = document.createElement('option');
                opt.value = b.branch;
                opt.label = `${b.region} - ${b.brand}`;
                addUserBranchDatalist.appendChild(opt);
            });
        }
    }

    addUserRegion.addEventListener('change', () => syncAddUserAssignment('region'));
    addUserBrand.addEventListener('change', () => syncAddUserAssignment('brand'));
    addUserBranch.addEventListener('change', () => syncAddUserAssignment('branch'));
    addUserForm.elements.role.addEventListener('change', () => syncAddUserAssignment('role'));
    syncAddUserAssignment();

    function handleNewBranchAdded(newBranch) {
        dealerBranches.push(newBranch);
        if (newBranch.brand && !allBrands.includes(newBranch.brand)) {
            allBrands.push(newBranch.brand);
            allBrands.sort((a, b) => a.localeCompare(b));
        }

        const datalist = document.getElementById('dealerBranchOptions');
        if (datalist) {
            const opt = document.createElement('option');
            opt.value = newBranch.branch;
            opt.textContent = newBranch.region;
            datalist.appendChild(opt);
        }

        const datalistSuggestions = document.getElementById('newBranchBrandSuggestions');
        if (datalistSuggestions && !Array.from(datalistSuggestions.options).some(o => o.value === newBranch.brand)) {
            const opt = document.createElement('option');
            opt.value = newBranch.brand;
            datalistSuggestions.appendChild(opt);
        }

        addUserRegion.value = newBranch.region;
        addUserBrand.value = newBranch.brand;
        syncAddUserAssignment('branch');
        addUserBranch.value = newBranch.branch;
        syncStaffCodePreview(addUserForm);
    }

    const addBranchForm = document.getElementById('addBranchForm');
    if (addBranchForm) {
        addBranchForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            const alertBox = document.getElementById('addBranchAlert');
            const submitBtn = document.getElementById('saveBranchSubmitBtn');
            alertBox.style.display = 'none';
            alertBox.style.background = '#fee2e2';
            alertBox.style.color = '#991b1b';
            alertBox.innerHTML = '';
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving...';

            try {
                const formData = new FormData(addBranchForm);
                const response = await fetch(addBranchForm.action, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    body: formData
                });

                const data = await response.json();

                if (!response.ok) {
                    let errorMessage = data.message || 'Failed to add branch.';
                    if (data.errors) {
                        errorMessage = Object.values(data.errors).flat().join('<br>');
                    }
                    alertBox.innerHTML = errorMessage;
                    alertBox.style.display = 'block';
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Save Branch';
                    return;
                }

                handleNewBranchAdded(data.branch);

                addBranchForm.reset();
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save Branch';

                closeModal('addBranchModal');
                showBranchNotification(`Branch "${data.branch.branch}" added successfully!`);
            } catch (err) {
                alertBox.textContent = 'An unexpected network error occurred.';
                alertBox.style.display = 'block';
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save Branch';
            }
        });
    }

    function showBranchNotification(message) {
        let toast = document.getElementById('glsBranchToast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'glsBranchToast';
            toast.style.cssText = 'position: fixed; bottom: 24px; right: 24px; z-index: 10000; background: #0f172a; color: #ffffff; padding: 12px 20px; border-radius: 8px; font-size: 13px; font-weight: 600; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1), 0 4px 6px -2px rgba(0,0,0,0.05); display: flex; align-items: center; gap: 8px; transition: opacity 0.3s ease, transform 0.3s ease; opacity: 0; transform: translateY(10px); pointer-events: none;';
            document.body.appendChild(toast);
        }
        toast.innerHTML = `<svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="#22c55e"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg> ${message}`;
        toast.style.opacity = '1';
        toast.style.transform = 'translateY(0)';
        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(10px)';
        }, 4000);
    }

    function openModal(id) {
        document.getElementById(id).classList.add('open');
    }
    function closeModal(id) {
        document.getElementById(id).classList.remove('open');
    }

    function editUserModal(button) {
        const user = JSON.parse(button.dataset.user);
        const editForm = document.getElementById('editUserForm');
        editForm.dataset.staffCode = user.staff_code || '';
        editForm.dataset.staffRegion = user.region || '';
        editForm.dataset.snapOnSubmit = `tr[data-table-row-key="${user.id}"]`;
        document.getElementById('editUserTitle').textContent = user.name;
        for (const field of ['name', 'username', 'email', 'role', 'brand', 'branch', 'region']) {
            document.getElementById('edit' + field[0].toUpperCase() + field.slice(1)).value = user[field] ?? '';
        }
        editForm.action = button.dataset.updateUrl;
        editForm.dispatchEvent(new Event('account-assignment-changed'));
        openModal('editUserModal');
    }

    function resetPasswordModal(button) {
        const form = document.getElementById('resetPasswordForm');
        form.reset();
        form.action = button.dataset.resetUrl;
        form.dataset.snapOnSubmit = `tr[data-table-row-key="${button.dataset.resetUserId}"]`;
        document.getElementById('resetPasswordUserName').textContent = button.dataset.userName;
        document.getElementById('resetPasswordUserId').value = button.dataset.resetUserId;
        openModal('resetPasswordModal');
        document.getElementById('resetTemporaryPassword').focus();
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
