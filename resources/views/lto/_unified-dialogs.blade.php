@can('create-payment-requests')
<button type="button" data-open-dialog="emptyRequestModal" data-open-empty-request-modal hidden></button>
<div class="gls-modal" id="emptyRequestModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="emptyRequestModalTitle" aria-describedby="emptyRequestModalMessage">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="emptyRequestModalTitle">Cancel payment request?</h3>
            <button type="button" class="modal-close" data-close-dialog aria-label="Keep payment request">&times;</button>
        </div>
        <div class="modal-body"><p id="emptyRequestModalMessage" data-empty-request-message></p></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog data-keep-empty-request data-modal-autofocus>Cancel</button>
            <button type="button" class="btn btn-primary" data-confirm-empty-request>Continue</button>
        </div>
    </div>
</div>

<div class="gls-modal" id="selectRfpTypeModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="selectRfpTypeModalTitle" aria-describedby="selectRfpTypeModalDescription">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="selectRfpTypeModalTitle">Select RFP type</h3>
            <button type="button" class="modal-close" data-close-dialog aria-label="Close RFP type selection">&times;</button>
        </div>
        <div class="modal-body">
            <p id="selectRfpTypeModalDescription" style="margin:0 0 12px;color:#475569;font-size:13.5px;line-height:1.45;">
                Choose which RFP type you want to select all available vehicles for.
            </p>
            <div data-select-rfp-type-list style="display:flex;flex-direction:column;gap:8px;max-height:320px;overflow-y:auto;"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog data-modal-autofocus>Cancel</button>
        </div>
    </div>
</div>

<div class="gls-modal" id="selectRequestGroupModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="selectRequestGroupModalTitle" aria-describedby="selectRequestGroupModalDescription">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="selectRequestGroupModalTitle" data-select-group-title>Multiple groups available</h3>
            <button type="button" class="modal-close" data-close-dialog aria-label="Close group selection">&times;</button>
        </div>
        <div class="modal-body">
            <p id="selectRequestGroupModalDescription" data-select-group-description style="margin:0 0 12px;color:#475569;font-size:13.5px;line-height:1.45;">
                Select one brand and area below to select all of its available vehicles across branches.
            </p>
            <div data-select-group-list style="display:flex;flex-direction:column;gap:8px;max-height:320px;overflow-y:auto;"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog data-modal-autofocus>Cancel</button>
        </div>
    </div>
</div>
@endcan

@can('manage-vehicle-records')
<div class="gls-modal" id="importModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="importModalTitle">
    <div class="modal-card unified-import-card">
        <div class="modal-header">
            <h3 class="modal-title" id="importModalTitle">Import YANA report</h3>
            <button type="button" class="modal-close" data-close-dialog aria-label="Close import dialog">&times;</button>
        </div>
        <form method="POST" action="{{ route('lto.import') }}" enctype="multipart/form-data" data-loading-skip>
            @csrf
            <input type="hidden" name="save_as_draft" value="1">
            <div class="modal-body">
                <div id="unified-import-concurrency-alert" class="unified-import-concurrency-alert" role="alert" style="display:none;background:#fffbeb;border:1px solid #fde68a;border-left:4px solid #f59e0b;padding:10px 14px;border-radius:6px;margin-bottom:14px;color:#92400e;font-size:12.5px;line-height:1.4;">
                    <strong>Area import in progress:</strong> <span id="unified-import-concurrency-message"></span>
                </div>
                <div data-import-file-picker>
                    <label for="vehicleImportFile">Select your YANA released report (.xlsx)</label>
                    <label for="vehicleImportFile" class="unified-import-dropzone" data-import-dropzone>
                        <svg class="unified-import-dropzone-icon" data-import-upload-icon viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                        <svg class="unified-import-dropzone-icon unified-import-excel-icon" data-import-excel-icon viewBox="0 0 24 24" aria-hidden="true" hidden>
                            <rect x="6" y="2" width="15" height="20" rx="1.5" fill="#217346"/>
                            <path d="M11 7h8M11 11h8M11 15h8M15 7v12M19 7v12" stroke="#fff" stroke-width=".8"/>
                            <rect x="2" y="8" width="11" height="9" rx="1" fill="#185c37"/>
                            <path d="m4.8 10.2 5.3 4.6m0-4.6-5.3 4.6" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                        <span class="unified-import-dropzone-title">Drag and drop your YANA report here</span>
                        <span class="unified-import-dropzone-hint">or <span>browse files</span></span>
                        <span class="unified-import-dropzone-meta">One .xlsx file at a time</span>
                        <input type="file" id="vehicleImportFile" name="file" class="unified-import-file-input" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" aria-describedby="vehicleImportFileStatus vehicleImportFileError" required>
                    </label>
                    <p class="unified-import-file-status" id="vehicleImportFileStatus" data-import-file-status role="status">No file selected.</p>
                    <button type="button" class="btn btn-secondary unified-import-file-undo" data-import-file-undo hidden>Undo selection</button>
                    <p class="unified-import-file-error" id="vehicleImportFileError" data-import-file-error role="alert" hidden></p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
                <button type="submit" class="btn btn-primary">Start Import</button>
            </div>
        </form>
    </div>
</div>
<script>
(() => {
    const importModal = document.getElementById('importModal');
    if (!importModal) return;
    const alertBox = document.getElementById('unified-import-concurrency-alert');
    const msgBox = document.getElementById('unified-import-concurrency-message');
    const submitBtn = importModal.querySelector('button[type="submit"]');

    async function checkImportActivity() {
        try {
            const res = await fetch(@json(route('lto.import.activity')), {
                headers: { 'Accept': 'application/json' }
            });
            if (!res.ok) return;
            const data = await res.json();
            if (data.in_conflict && data.conflict) {
                const text = 'Another user (' + (data.conflict.user_name || 'Someone') + ') in the ' + (data.area || '') + ' area is currently ' + (data.conflict.action || 'importing') + ' vehicle records. Please wait until they finish to avoid conflicts.';
                if (msgBox) msgBox.textContent = text;
                if (alertBox) alertBox.style.display = 'block';
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.title = text;
                }
            } else {
                if (alertBox) alertBox.style.display = 'none';
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.removeAttribute('title');
                }
            }
        } catch (e) {}
    }

    const observer = new MutationObserver(() => {
        if (!importModal.hasAttribute('hidden') && importModal.getAttribute('aria-hidden') !== 'true') {
            checkImportActivity();
        }
    });
    observer.observe(importModal, { attributes: true, attributeFilter: ['hidden', 'aria-hidden', 'class'] });
})();
</script>
@include('lto._import-errors')
@endcan

@can('approve-payment-requests')
<div class="gls-modal" id="singleApproveModal" role="dialog" aria-modal="true" aria-labelledby="singleApproveTitle">
    <div class="modal-card">
        <div class="modal-header"><h3 class="modal-title" id="singleApproveTitle">Approve Payment Request</h3><button type="button" class="modal-close" data-close-dialog aria-label="Close dialog">&times;</button></div>
        <form id="singleApproveForm" method="POST" action="">
            @csrf
            <div class="modal-body">
                <p data-modal-series></p>
                <label>Short payment decision (optional)
                    <select class="form-control" name="short_payment_decision"><option value="">No decision</option><option value="allowed">Allowed</option><option value="none">No short payment</option></select>
                </label>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Confirm &amp; Approve</button></div>
        </form>
    </div>
</div>
<div class="gls-modal" id="singleRejectModal" role="dialog" aria-modal="true" aria-labelledby="singleRejectTitle">
    <div class="modal-card">
        <div class="modal-header"><h3 class="modal-title" id="singleRejectTitle">Reject Payment Request</h3><button type="button" class="modal-close" data-close-dialog aria-label="Close dialog">&times;</button></div>
        <form id="singleRejectForm" method="POST" action="">
            @csrf
            <div class="modal-body"><p data-modal-series></p><label>Reason for rejection (optional)<textarea name="reason" class="form-control" rows="3" maxlength="500"></textarea></label></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Confirm &amp; Reject</button></div>
        </form>
    </div>
</div>
<div class="gls-modal" id="batchApproveModal" role="dialog" aria-modal="true" aria-labelledby="batchApproveTitle">
    <div class="modal-card">
        <div class="modal-header"><h3 class="modal-title" id="batchApproveTitle">Approve Selected Requests</h3><button type="button" class="modal-close" data-close-dialog aria-label="Close dialog">&times;</button></div>
        <form method="POST" action="{{ route('rfp.batch.approve') }}">
            @csrf
            <div class="modal-body"><p data-modal-series></p><div data-selected-ids></div><label>Short payment decision (optional)<select class="form-control" name="short_payment_decision"><option value="">No decision</option><option value="allowed">Allowed</option><option value="none">No short payment</option></select></label></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Approve Selected</button></div>
        </form>
    </div>
</div>
<div class="gls-modal" id="batchRejectModal" role="dialog" aria-modal="true" aria-labelledby="batchRejectTitle">
    <div class="modal-card">
        <div class="modal-header"><h3 class="modal-title" id="batchRejectTitle">Reject Selected Requests</h3><button type="button" class="modal-close" data-close-dialog aria-label="Close dialog">&times;</button></div>
        <form method="POST" action="{{ route('rfp.batch.reject') }}">
            @csrf
            <div class="modal-body"><p data-modal-series></p><div data-selected-ids></div><label>Reason for rejection (optional)<textarea name="reason" class="form-control" rows="3" maxlength="500"></textarea></label></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Reject Selected</button></div>
        </form>
    </div>
</div>
@endcan
