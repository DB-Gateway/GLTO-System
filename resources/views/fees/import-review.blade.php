@extends('layouts.app')

@section('content')
@php
    $changes = $preview['changes'] ?? [];
    $newBrands = $newBrands ?? ($preview['new_brands'] ?? []);
    $newAreas = $newAreas ?? ($preview['new_areas'] ?? []);
    $unrecognizedEntries = $unrecognizedEntries ?? ($preview['unrecognized_entries'] ?? []);
    $totalChanges = count($changes);
    $areaChanges = array_values(array_filter($changes, fn($c) => ($c['kind'] ?? '') === 'area'));
    $roleAccessChanges = array_values(array_filter($changes, fn($c) => str_starts_with((string) ($c['kind'] ?? ''), 'role_access_')));
    $nonPayeeEdits = array_values(array_filter($edits, fn($e) => !in_array($e['kind'] ?? '', ['payee', 'area'], true) && !str_starts_with((string) ($e['kind'] ?? ''), 'role_access_')));
    $nonPayeeAdds = array_values(array_filter($adds, fn($a) => !in_array($a['kind'] ?? '', ['payee', 'area'], true) && !str_starts_with((string) ($a['kind'] ?? ''), 'role_access_')));
    $nonPayeeDeletes = array_values(array_filter($deletes, fn($d) => !in_array($d['kind'] ?? '', ['payee', 'area'], true) && !str_starts_with((string) ($d['kind'] ?? ''), 'role_access_')));
@endphp
<div style="max-width: 1100px; margin: 0 auto;">
    <div class="import-review-heading">
        <div>
            <h2>{{ $filename ?? 'Fee Schedule Import' }}</h2>
            <p>{{ number_format($totalChanges) }} change(s) detected &middot; Fee Schedule Import</p>
        </div>
        <div class="import-review-actions">
            <a href="{{ route('fees.index') }}" class="btn btn-secondary">
                Back to Fees
            </a>
        </div>
    </div>

    @if(count($unrecognizedEntries) > 0)
        <div role="alert" style="background: #fffbeb; border: 1px solid #fde68a; border-left: 4px solid #d97706; padding: 14px 16px; border-radius: 8px; margin-bottom: 20px; color: #92400e; font-size: 13px; line-height: 1.5;">
            <strong style="display: block; font-size: 14px; margin-bottom: 4px; color: #78350f;">&#9888; Unrecognized Entries Detected ({{ count($unrecognizedEntries) }})</strong>
            <p style="margin: 0 0 10px; font-size: 12.5px;">
                The following rows or columns are outside the bordered table or do not match the table's thin black border lines.
                They were <strong>NOT recognized</strong> by the system and will <strong>NOT be imported</strong>.
                You can cancel to fix their table borders in Excel, or proceed to apply only the recognized changes.
            </p>
            <div class="table-responsive" style="background: #fff; border: 1px solid #fde68a; border-radius: 6px;">
                <table class="gls-table lto-style-table" style="font-size: 12px; margin: 0;">
                    <thead>
                        <tr>
                            <th>Worksheet &amp; Cell</th>
                            <th>Unrecognized Content</th>
                            <th>Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($unrecognizedEntries as $u)
                            <tr>
                                <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $u['sheet'] }}!{{ $u['cell'] }}</td>
                                <td><strong>{{ $u['entry'] }}</strong></td>
                                <td>{{ $u['reason'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if($totalChanges > 0)
        <div role="status" style="background: #eff6ff; border: 1px solid #bfdbfe; border-left: 4px solid #3b82f6; padding: 14px 16px; border-radius: 8px; margin-bottom: 20px; color: #1e40af; font-size: 13px; line-height: 1.5;">
            <strong>Fee Schedule Review:</strong> Review the detected changes from <strong>{{ $filename }}</strong> below. No database changes will be saved until you click <strong>Confirm and Apply Changes</strong>.
        </div>

        @if(count($newBrands) > 0)
            <div class="fee-review-brand-prompt" id="reviewNewBrandPrompt" role="region" aria-label="Confirm newly inputted brands">
                <strong style="display: block; font-size: 14px; margin-bottom: 4px; color: #0369a1;">New Brand(s) Detected in LTO FEES ({{ count($newBrands) }})</strong>
                <p style="margin: 0 0 8px; font-size: 12.5px; line-height: 1.5;">
                    The following newly inputted brand(s) do not yet exist in the system. Would you like to add them?
                    Approved brands will be provisioned across all active areas using <code>IH MISC SOP</code> and <code>RPH SERV FEE</code> regional presets and included in <code>LTO FEES</code> on the next export.
                </p>
                @foreach($newBrands as $idx => $nb)
                    <div class="fee-review-brand-item">
                        <div style="flex: 1 1 320px; min-width: 220px;">
                            <div style="font-weight: 800; font-size: 13.5px; color: #0f172a; margin-bottom: 4px;">
                                Add new brand "{{ $nb['brand'] }}"?
                            </div>
                            <div style="font-size: 12px; color: #475569; line-height: 1.45;">
                                @foreach($nb['models'] ?? [] as $m)
                                    <div>
                                        <strong>{{ $m['model'] }}</strong>
                                        @if(!empty($m['variants']))
                                            [{{ implode(', ', $m['variants']) }}]
                                        @endif
                                        @if(isset($m['lto_fee']))
                                            (LTO: ₱{{ number_format((float) $m['lto_fee'], 2) }})
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="fee-review-brand-choices" role="radiogroup" aria-label="Add brand {{ $nb['brand'] }}">
                            <label class="fee-review-brand-choice fee-review-brand-choice--yes">
                                <input type="radio" name="brand_decisions[{{ $nb['brand'] }}]" value="yes" form="confirmFeeImportForm" data-review-new-brand="{{ $nb['brand'] }}" required>
                                Yes &mdash; Add "{{ $nb['brand'] }}"
                            </label>
                            <label class="fee-review-brand-choice fee-review-brand-choice--no">
                                <input type="radio" name="brand_decisions[{{ $nb['brand'] }}]" value="no" form="confirmFeeImportForm" data-review-new-brand="{{ $nb['brand'] }}" required>
                                No &mdash; Skip
                            </label>
                        </div>
                    </div>
                @endforeach
                <div id="reviewNewBrandStatus" style="margin-top: 10px; font-size: 12px; font-weight: 700; color: #b45309;">
                    Please choose Yes or No for each newly inputted brand above before confirming.
                </div>
            </div>
        @endif

        <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 20px;">
            <span class="badge" style="background: #fef9c3; color: #854d0e; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #fde047;">✎ {{ count($nonPayeeEdits) }} Box Edit(s)</span>
            <span class="badge" style="background: #dcfce7; color: #166534; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #86efac;">+ {{ count($nonPayeeAdds) }} Row(s) to Add</span>
            <span class="badge" style="background: #fee2e2; color: #991b1b; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #fca5a5;">− {{ count($nonPayeeDeletes) }} Row(s) to Delete</span>
            @if(count($payeeChanges) > 0)
                <span class="badge" style="background: #ccfbf1; color: #0f766e; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #99f6e4;">👥 {{ count($payeeChanges) }} Payee Update(s)</span>
            @endif
            @if(count($roleAccessChanges) > 0)
                <span class="badge" style="background: #e0e7ff; color: #3730a3; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #a5b4fc;">👤 {{ count($roleAccessChanges) }} Account / Access Change(s)</span>
            @endif
            @if(count($roleAccessChanges) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <div>
                        <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">Account &amp; Role Access Changes ({{ count($roleAccessChanges) }})</h3>
                        <p style="margin: 2px 0 0; font-size: 12px; color: #64748b;">Creates or updates accounts across DEALERS ACCESS and ACCOUNTS ACCESS</p>
                    </div>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Account and role access changes">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-role-access" data-table-label="Account & Role Access Changes" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="16">Worksheet &amp; Box</th>
                                <th data-col-weight="14">Area</th>
                                <th data-col-weight="22">Account / Dealer</th>
                                <th data-col-weight="16">Role / Field</th>
                                <th data-col-weight="22">Change / Details</th>
                                <th data-col-weight="10">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($roleAccessChanges as $item)
                                @php
                                    $isAdd = ($item['action'] ?? '') === 'add';
                                    $actionLabel = ($item['kind'] ?? '') === 'role_access_dealer_branch_add'
                                        ? '+ New Branch'
                                        : ($isAdd ? '+ New Account' : 'Update');
                                @endphp
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $item['sheet'] }}!{{ $item['cell'] }}</td>
                                    <td>{{ $item['area'] }}</td>
                                    <td><strong>{{ $item['target'] }}</strong></td>
                                    <td>{{ $item['column'] }}</td>
                                    <td>
                                        @if($isAdd)
                                            <span style="color: #15803d; font-weight: 700;">{{ $item['summary'] ?? '' }}</span>
                                        @else
                                            <span style="color: #dc2626; text-decoration: line-through;">{{ $item['old_value'] ?? '—' }}</span>
                                            <span style="color: #15803d; font-weight: 700; margin-left: 6px;">{{ $item['new_value'] ?? '—' }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($isAdd)
                                            <span class="badge" style="background: #dcfce7; color: #166534; font-weight: 700;">{{ $actionLabel }}</span>
                                        @else
                                            <span class="badge" style="background: #fef9c3; color: #854d0e; font-weight: 700;">{{ $actionLabel }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(count($areaChanges) > 0)
                <span class="badge" style="background: #ede9fe; color: #5b21b6; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #c4b5fd;">📍 {{ count($areaChanges) }} New Area(s)</span>
            @endif
            @if(count($newBrands) > 0)
                <span class="badge" style="background: #e0f2fe; color: #0369a1; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #7dd3fc;">🚗 {{ count($newBrands) }} New Brand(s)</span>
            @endif
            @if(count($unrecognizedEntries) > 0)
                <span class="badge" style="background: #fef3c7; color: #92400e; padding: 6px 14px; font-weight: 700; border-radius: 999px; font-size: 12.5px; border: 1px solid #fcd34d;">&#9888; {{ count($unrecognizedEntries) }} Unrecognized Entry(s)</span>
            @endif
        </div>

        @if(count($roleAccessChanges) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <div>
                        <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">Account &amp; Role Access Changes ({{ count($roleAccessChanges) }})</h3>
                        <p style="margin: 2px 0 0; font-size: 12px; color: #64748b;">Creates or updates accounts across DEALERS ACCESS and ACCOUNTS ACCESS</p>
                    </div>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Account and role access changes">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-role-access" data-table-label="Account & Role Access Changes" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="16">Worksheet &amp; Box</th>
                                <th data-col-weight="14">Area</th>
                                <th data-col-weight="22">Account / Dealer</th>
                                <th data-col-weight="16">Role / Field</th>
                                <th data-col-weight="22">Change / Details</th>
                                <th data-col-weight="10">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($roleAccessChanges as $item)
                                @php
                                    $isAdd = ($item['action'] ?? '') === 'add';
                                    $actionLabel = ($item['kind'] ?? '') === 'role_access_dealer_branch_add'
                                        ? '+ New Branch'
                                        : ($isAdd ? '+ New Account' : 'Update');
                                @endphp
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $item['sheet'] }}!{{ $item['cell'] }}</td>
                                    <td>{{ $item['area'] }}</td>
                                    <td><strong>{{ $item['target'] }}</strong></td>
                                    <td>{{ $item['column'] }}</td>
                                    <td>
                                        @if($isAdd)
                                            <span style="color: #15803d; font-weight: 700;">{{ $item['summary'] ?? '' }}</span>
                                        @else
                                            <span style="color: #dc2626; text-decoration: line-through;">{{ $item['old_value'] ?? '—' }}</span>
                                            <span style="color: #15803d; font-weight: 700; margin-left: 6px;">{{ $item['new_value'] ?? '—' }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($isAdd)
                                            <span class="badge" style="background: #dcfce7; color: #166534; font-weight: 700;">{{ $actionLabel }}</span>
                                        @else
                                            <span class="badge" style="background: #fef9c3; color: #854d0e; font-weight: 700;">{{ $actionLabel }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(count($areaChanges) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <div>
                        <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">New Areas to Add ({{ count($areaChanges) }})</h3>
                        <p style="margin: 2px 0 0; font-size: 12px; color: #64748b;">Validated across PAYEE, IH MISC SOP, and RPH SERV FEE sheets</p>
                    </div>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="New areas">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-areas" data-table-label="New Areas to Add" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="18">Worksheet &amp; Box</th>
                                <th data-col-weight="18">New Area</th>
                                <th data-col-weight="48">Default Preset Fees</th>
                                <th data-col-weight="16">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($areaChanges as $areaItem)
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $areaItem['sheet'] }}!{{ $areaItem['cell'] }}</td>
                                    <td><strong>{{ $areaItem['area'] }}</strong></td>
                                    <td>{{ $areaItem['summary'] }}</td>
                                    <td><span class="badge" style="background: #ede9fe; color: #5b21b6; font-weight: 700;">+ New Area</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(count($payeeChanges) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <div>
                        <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">Payee Updates ({{ count($payeeChanges) }})</h3>
                        <p style="margin: 2px 0 0; font-size: 12px; color: #64748b;">Distinction between Liasons and 3rd-Party</p>
                    </div>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Payee changes">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-payees" data-table-label="Payee Updates" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="16">Worksheet &amp; Box</th>
                                <th data-col-weight="12">Area</th>
                                <th data-col-weight="16">Payee Type / Channel</th>
                                <th data-col-weight="22">Current System Payee</th>
                                <th data-col-weight="22">New Payee to Save</th>
                                <th data-col-weight="12">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($payeeChanges as $p)
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $p['sheet'] }}!{{ $p['cell'] }}</td>
                                    <td>{{ $p['area'] }}</td>
                                    <td>
                                        @if(($p['channel'] ?? '') === \App\Models\FeePayee::CHANNEL_THIRD_PARTY || str_contains(strtolower($p['target'] ?? ''), '3rd'))
                                            <span class="badge" style="background: #ccfbf1; color: #0f766e; font-weight: 700;">3rd-Party</span>
                                        @else
                                            <span class="badge" style="background: #e0e7ff; color: #3730a3; font-weight: 700;">LTO Liason</span>
                                        @endif
                                    </td>
                                    <td><span style="color: #dc2626; text-decoration: line-through;">{{ $p['old_value'] }}</span></td>
                                    <td><span style="color: #15803d; font-weight: 700;">{{ $p['new_value'] }}</span></td>
                                    <td>
                                        <span class="badge" style="background: #fef9c3; color: #854d0e; font-weight: 700;">{{ ucfirst($p['action']) }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(count($nonPayeeEdits) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">Specific Box Edits ({{ count($nonPayeeEdits) }})</h3>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Edited fee boxes">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-edits" data-table-label="Specific Box Edits" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="15">Worksheet &amp; Box</th>
                                <th data-col-weight="10">Area</th>
                                <th data-col-weight="21">Brand / Model</th>
                                <th data-col-weight="16">Column / Category</th>
                                <th data-col-weight="14">Current System Value</th>
                                <th data-col-weight="14">New Value to Save</th>
                                <th data-col-weight="10">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($nonPayeeEdits as $item)
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $item['sheet'] }}!{{ $item['cell'] }}</td>
                                    <td>{{ $item['area'] }}</td>
                                    <td><strong>{{ $item['target'] }}</strong></td>
                                    <td>{{ $item['column'] }}</td>
                                    <td><span style="color: #dc2626; text-decoration: line-through; white-space: pre-line;">{{ $item['old_value'] }}</span></td>
                                    <td><span style="color: #15803d; font-weight: 700; white-space: pre-line;">{{ $item['new_value'] }}</span></td>
                                    <td><span class="badge" style="background: #fef9c3; color: #854d0e; font-weight: 700;">Edit</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(count($nonPayeeAdds) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">New Model Rows to Add ({{ count($nonPayeeAdds) }})</h3>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Added fee models">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-adds" data-table-label="New Model Rows to Add" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="16">Worksheet &amp; Row</th>
                                <th data-col-weight="12">Area</th>
                                <th data-col-weight="24">Brand / Model</th>
                                <th data-col-weight="36">Details to Save</th>
                                <th data-col-weight="12">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($nonPayeeAdds as $item)
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $item['sheet'] }} ({{ $item['cell'] }})</td>
                                    <td>{{ $item['area'] }}</td>
                                    <td><strong>{{ $item['target'] }}</strong></td>
                                    <td>{{ $item['summary'] }}</td>
                                    <td><span class="badge" style="background: #dcfce7; color: #166534; font-weight: 700;">+ Add</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if(count($nonPayeeDeletes) > 0)
            <div class="table-card" style="margin-bottom: 24px;">
                <div class="lto-table-heading" style="padding: 14px 18px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
                    <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;">Model Rows to Delete ({{ count($nonPayeeDeletes) }})</h3>
                </div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Deleted fee models">
                    <table class="gls-table lto-style-table" data-table-key="fee-import-review-deletes" data-table-label="Model Rows to Delete" data-table-fit-width="true" data-table-row-height="auto" data-resizable-columns>
                        <thead>
                            <tr>
                                <th data-col-weight="16">Worksheet</th>
                                <th data-col-weight="12">Area</th>
                                <th data-col-weight="24">Brand / Model</th>
                                <th data-col-weight="36">Current Values to Remove</th>
                                <th data-col-weight="12">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($nonPayeeDeletes as $item)
                                <tr>
                                    <td style="font-family: monospace; font-weight: 700; color: #1e40af;">{{ $item['sheet'] }}</td>
                                    <td>{{ $item['area'] }}</td>
                                    <td><strong>{{ $item['target'] }}</strong></td>
                                    <td>{{ $item['summary'] }}</td>
                                    <td><span class="badge" style="background: #fee2e2; color: #991b1b; font-weight: 700;">− Delete</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    @else
        <div role="status" style="background: #f0fdf4; border: 1px solid #bbf7d0; padding: 18px; border-radius: 8px; margin-bottom: 20px; color: #166534; font-size: 13px;">
            <p style="margin: 0 0 6px;"><strong>No recognized changes detected.</strong></p>
            <p style="margin: 0;">Every recognized cell and row inside the bordered tables of <strong>{{ $filename }}</strong> matches the current system fee data.</p>
        </div>
    @endif

    <div style="display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 10px; margin-top: 20px;">
        <form id="cancelFeeImportForm" method="POST" action="{{ route('fees.import.cancel') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit" class="btn btn-secondary">Cancel Import</button>
        </form>
        @if($totalChanges > 0)
            <form id="confirmFeeImportForm" method="POST" action="{{ route('fees.import.confirm') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                @if(count($newBrands) > 0)
                    <input type="hidden" name="has_brand_decisions" value="1">
                @endif
                <button type="submit" class="btn btn-primary" id="confirmFeeImportButton" @if(count($newBrands) > 0) disabled @endif>
                    @if(count($newBrands) > 0)
                        Select Yes or No for New Brand(s)
                    @elseif(count($unrecognizedEntries) > 0)
                        Confirm &amp; Apply {{ number_format($totalChanges) }} Recognized Change(s)
                    @else
                        Confirm and Apply {{ number_format($totalChanges) }} Change(s)
                    @endif
                </button>
            </form>
        @endif
    </div>
</div>

<div class="gls-modal" id="feeReviewApplyingModal" role="dialog" aria-modal="true" style="display:none;">
    <div class="modal-card" style="max-width: 520px; width: 90vw; text-align: center; padding: 40px 24px; border-radius: 12px; margin: auto;">
        <div style="display:inline-block; width: 44px; height: 44px; border: 3px solid #e2e8f0; border-top-color: #16a34a; border-radius: 50%; animation: glsLoadingSpin 0.8s linear infinite; margin-bottom: 18px;"></div>
        <h3 style="margin: 0 0 8px; font-size: 17px; font-weight: 700; color: #0f172a;">Applying Fee Schedule Changes...</h3>
        <p style="margin: 0 0 16px; font-size: 13px; color: #64748b; line-height: 1.5;">
            Saving payee updates, provisioning model fee references, and updating rate presets.
        </p>
        <div class="gls-document-loading-track" style="margin: 0 auto; width: 220px;" role="progressbar" aria-label="Saving changes">
            <span class="gls-document-loading-fill" aria-hidden="true"></span>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    .import-review-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 20px; }
    .import-review-heading h2 { margin: 0 0 6px; font-size: 18px; overflow-wrap: anywhere; }
    .import-review-heading p { margin: 0; font-size: 12px; color: #64748b; }
    .import-review-actions { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 10px; }
    .fee-review-brand-prompt { background: #f0f9ff; border: 1px solid #bae6fd; border-left: 4px solid #0284c7; border-radius: 8px; padding: 16px 18px; margin-bottom: 20px; color: #0c4a6e; font-size: 13px; }
    .fee-review-brand-item { background: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px 14px; margin-top: 10px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    .fee-review-brand-choices { display: inline-flex; gap: 8px; flex-wrap: wrap; }
    .fee-review-brand-choice { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px; border: 1px solid #cbd5e1; background: #f8fafc; cursor: pointer; font-size: 12px; font-weight: 700; color: #334155; }
    .fee-review-brand-choice--yes:has(input:checked) { background: #dcfce7; border-color: #16a34a; color: #166534; }
    .fee-review-brand-choice--no:has(input:checked) { background: #fee2e2; border-color: #dc2626; color: #991b1b; }
</style>
@endpush

@push('scripts')
<script>
(() => {
    const newBrands = {{ Js::from(array_values(array_map(fn($b) => $b['brand'] ?? '', $newBrands))) }};
    const allChanges = {{ Js::from(array_values(array_map(fn($c) => ['is_new_brand' => !empty($c['is_new_brand']), 'brand' => strtoupper((string) ($c['new_brand_name'] ?? $c['brand'] ?? ''))], $changes))) }};
    const hasUnrecognized = {{ count($unrecognizedEntries) > 0 ? 'true' : 'false' }};
    const btn = document.getElementById('confirmFeeImportButton');
    const statusEl = document.getElementById('reviewNewBrandStatus');

    function syncReviewBrandDecisions() {
        if (!newBrands.length || !btn) return;
        const approved = new Set();
        let allDecided = true;
        newBrands.forEach(brand => {
            const radios = document.querySelectorAll(`input[data-review-new-brand="${CSS.escape(brand)}"]`);
            const checked = Array.from(radios).find(r => r.checked);
            if (!checked) {
                allDecided = false;
            } else if (checked.value === 'yes') {
                approved.add(brand.toUpperCase());
            }
        });
        const effectiveCount = allChanges.filter(c => !c.is_new_brand || approved.has(c.brand)).length;
        if (!allDecided) {
            btn.disabled = true;
            btn.textContent = 'Select Yes or No for New Brand(s)';
            if (statusEl) {
                statusEl.style.color = '#b45309';
                statusEl.textContent = 'Please choose Yes or No for each newly inputted brand above before confirming.';
            }
        } else if (effectiveCount === 0) {
            btn.disabled = true;
            btn.textContent = 'No Changes Selected to Apply';
            if (statusEl) {
                statusEl.style.color = '#991b1b';
                statusEl.textContent = 'All new brands were skipped and no other changes remain. Click Cancel Import to return.';
            }
        } else {
            btn.disabled = false;
            btn.textContent = hasUnrecognized
                ? 'Confirm & Apply ' + effectiveCount + ' Recognized Change(s)'
                : 'Confirm and Apply ' + effectiveCount + ' Change(s)';
            if (statusEl) {
                statusEl.style.color = '#15803d';
                statusEl.textContent = 'Brand confirmation complete. Ready to apply ' + effectiveCount + ' change(s).';
            }
        }
    }

    document.querySelectorAll('input[data-review-new-brand]').forEach(el => {
        el.addEventListener('change', syncReviewBrandDecisions);
    });
    syncReviewBrandDecisions();

    document.getElementById('confirmFeeImportForm')?.addEventListener('submit', () => {
        const modal = document.getElementById('feeReviewApplyingModal');
        if (modal) {
            modal.style.display = 'flex';
            modal.classList.add('open');
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Applying changes...';
        }
    });
})();
</script>
@endpush
