@can('administer-processing-records')
    @php
        $adminUndoPlan = app(\App\Services\AdminUndoPrerequisiteService::class)->forRequest($rfp, auth()->user());
        $adminRequestReference = $rfp->request_series_code ?: $rfp->rfp_number;
        $adminRequestStateToken = ($adminStateTokens ?? [])[$rfp->id]
            ?? app(\App\Services\AdminRecordMaintenance::class)->stateToken($rfp);
        $adminStepBadge = $adminUndoPlan['step_label'] ?? null;
        $adminUndoBlocker = $adminUndoPlan['blockers'][0] ?? null;
        $adminRemoveBlocker = $adminUndoPlan['remove_blockers'][0] ?? null;
        $activityUndoBlocked = $adminUndoPlan['mode'] === 'activity_log' && ! $adminUndoPlan['allowed'];
    @endphp
    @if($adminUndoPlan['can_undo'])
        @php
            $undoPrereqNote = $activityUndoBlocked && $adminUndoBlocker
                ? ' Undo is blocked until this prerequisite is undone: '.$adminUndoBlocker['message']
                : ($adminUndoBlocker
                ? ' Prerequisite(s) will be resolved automatically first: '.$adminUndoBlocker['message']
                : '');
            $undoConfirmMsg = ($adminUndoPlan['mode'] === 'activity_log'
                ? ($adminUndoPlan['will_delete_request']
                    ? "Undo step {$adminStepBadge} ({$adminUndoPlan['action_description']})? Because this is the creation step for {$adminRequestReference}, undoing it will remove the request and return its vehicle(s) to For Request."
                    : "Undo step {$adminStepBadge} ({$adminUndoPlan['action_description']}) on {$adminRequestReference}?")
                : "Undo step {$adminStepBadge} for {$adminRequestReference} and return it to {$adminUndoPlan['target_label']}? This applies to every vehicle in this request. Existing files will be kept.")
                .$undoPrereqNote;
            $undoTooltip = $adminUndoBlocker
                ? ($activityUndoBlocked
                    ? "Blocked until prerequisite is undone: {$adminUndoBlocker['message']}"
                    : "Step {$adminStepBadge} (auto-resolves prerequisite: {$adminUndoBlocker['message']})")
                : ($adminUndoPlan['mode'] === 'activity_log'
                    ? "Step {$adminStepBadge}: {$adminUndoPlan['action_description']}"
                    : "Step {$adminStepBadge}: Return {$adminRequestReference} to {$adminUndoPlan['target_label']}");
        @endphp
        <span class="no-print" style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <form method="POST" action="{{ route('rfp.undo', $rfp) }}" style="margin:0"
                data-confirm="{{ $undoConfirmMsg }}"
                data-confirm-title="Undo step {{ $adminStepBadge }}?" data-confirm-accept="Undo step {{ $adminStepBadge }}" data-confirm-tone="{{ $adminUndoPlan['will_delete_request'] ? 'danger' : 'warning' }}" data-confirm-password>
                @csrf
                <input type="hidden" name="state_token" value="{{ $adminRequestStateToken }}">
                <input type="hidden" name="resolve_prerequisites" value="1">
                @if(!empty($adminUndoPlan['log_id']))
                    <input type="hidden" name="activity_log_id" value="{{ $adminUndoPlan['log_id'] }}">
                @endif
                <button type="submit" class="btn btn-secondary" title="{{ $undoTooltip }}" aria-label="Undo last processing step ({{ $adminStepBadge }}) for request {{ $adminRequestReference }}" style="display:inline-flex;align-items:center;gap:6px;{{ $activityUndoBlocked ? 'opacity:0.6;cursor:not-allowed;' : '' }}" @if($activityUndoBlocked) disabled @endif>
                    <span>Undo Last Step</span>
                    @if($adminStepBadge)
                        <span style="display:inline-flex;align-items:center;padding:1px 6px;border-radius:9999px;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;background:{{ $adminUndoBlocker ? '#fef3c7' : '#eff6ff' }};color:{{ $adminUndoBlocker ? '#92400e' : '#1d4ed8' }};border:1px solid {{ $adminUndoBlocker ? '#fcd34d' : '#bfdbfe' }};">{{ $adminStepBadge }}</span>
                    @endif
                </button>
            </form>
            @if($adminUndoBlocker)
                <span style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;" role="status">
                    <span>Prerequisite: {{ $adminUndoBlocker['message'] }}</span>
                    @if(!empty($adminUndoBlocker['url']))
                        <a href="{{ $adminUndoBlocker['url'] }}" style="color:#b45309;text-decoration:underline;font-weight:700;">Open {{ $adminUndoBlocker['link_label'] ?: 'prerequisite' }} &rarr;</a>
                    @endif
                </span>
            @endif
        </span>
    @endif
    @if($adminUndoPlan['has_logs'] && ($showRemoval ?? false))
        <button type="button"
                class="btn btn-secondary no-print"
                data-admin-action-log-open
                data-action-log-url="{{ route('admin.activity-logs.index', ['request_id' => $rfp->id, 'modal' => 1]) }}"
                data-action-log-full-url="{{ $adminUndoPlan['logs_url'] }}"
                data-action-log-title="Action Log &middot; {{ $adminRequestReference }}{{ $adminStepBadge ? ' ('.$adminStepBadge.')' : '' }}"
                aria-haspopup="dialog"
                aria-controls="admin-request-action-log-modal"
                title="View all {{ $adminUndoPlan['total'] }} logged user action(s) for {{ $adminRequestReference }}"
                style="display:inline-flex;align-items:center;gap:5px;font-size:12px;">
            <span>Action Log</span>
            @if($adminStepBadge)
                <span style="font-variant-numeric:tabular-nums;font-weight:700;color:#475569;">({{ $adminStepBadge }})</span>
            @endif
        </button>
        @once
            @push('styles')
                <style>
                    .activity-log-badge { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 9999px; font-size: 11px; font-weight: 600; white-space: nowrap; }
                    .activity-log-badge--module { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
                    .activity-log-badge--active { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
                    .activity-log-badge--undone { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
                    .activity-log-badge--blocked { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
                    .activity-log-badge--step { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; font-variant-numeric: tabular-nums; font-weight: 700; }
                    .activity-log-badge--step-undone { background: #f8fafc; color: #94a3b8; border: 1px solid #e2e8f0; font-variant-numeric: tabular-nums; text-decoration: line-through; }
                    .activity-log-badge--readonly { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
                    .activity-log-prereq { margin-top: 4px; font-size: 11px; color: #b45309; font-weight: 600; }
                    .activity-log-pre { margin: 0; padding: 10px 12px; background: #0f172a; color: #e2e8f0; border-radius: 8px; font-size: 11.5px; overflow-x: auto; max-height: 260px; white-space: pre-wrap; word-break: break-word; }
                </style>
            @endpush
            <div class="gls-modal rfp-document-modal no-print" id="admin-request-action-log-modal" data-admin-action-log-modal role="dialog" aria-modal="true" aria-labelledby="admin-request-action-log-title">
                <div class="modal-card rfp-document-modal-card" style="width:min(1180px, calc(100vw - 32px));max-width:1180px;">
                    <div class="modal-header">
                        <h3 class="modal-title" id="admin-request-action-log-title" data-action-log-modal-title>Action Log</h3>
                        <button type="button" class="modal-close" data-admin-action-log-close aria-label="Close action log">&times;</button>
                    </div>
                    <div class="modal-body" data-action-log-modal-body style="padding:0;max-height:74vh;overflow:auto;">
                        <div style="padding:32px;text-align:center;color:#64748b;font-size:13px;">Loading action logs…</div>
                    </div>
                    <div class="modal-footer rfp-actions" style="justify-content:space-between;">
                        <a href="{{ route('admin.activity-logs.index') }}" class="btn btn-secondary btn-sm" data-action-log-full-link>Open Full Activity Logs &rarr;</a>
                        <button type="button" class="btn btn-primary btn-sm" data-admin-action-log-close>Close</button>
                    </div>
                </div>
            </div>
            <dialog id="activity-log-detail-modal" class="accepted-document-mismatch-modal no-print" style="width:min(720px, calc(100vw - 32px));" aria-labelledby="activity-log-detail-title">
                <div class="accepted-document-mismatch-header">
                    <div>
                        <h2 id="activity-log-detail-title" data-activity-modal-title>Action Details</h2>
                        <p class="accepted-document-mismatch-description" data-activity-modal-subtitle></p>
                    </div>
                    <button type="button" class="accepted-document-mismatch-close" data-activity-modal-close aria-label="Close details">&times;</button>
                </div>
                <div class="accepted-document-mismatch-body" data-activity-modal-body></div>
                <div class="accepted-document-mismatch-footer">
                    <button type="button" class="btn btn-primary" data-activity-modal-close>Close</button>
                </div>
            </dialog>
            @push('scripts')
            <script>
            (() => {
                const modal = document.getElementById('admin-request-action-log-modal');
                if (!modal || modal.dataset.initialized === '1') return;
                modal.dataset.initialized = '1';

                const titleEl = modal.querySelector('[data-action-log-modal-title]');
                const bodyEl = modal.querySelector('[data-action-log-modal-body]');
                const fullLinkEl = modal.querySelector('[data-action-log-full-link]');

                const closeModal = () => modal.classList.remove('open');
                modal.querySelectorAll('[data-admin-action-log-close]').forEach(btn => btn.addEventListener('click', closeModal));
                modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
                document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('open')) closeModal(); });

                document.addEventListener('click', async (event) => {
                    const trigger = event.target instanceof Element ? event.target.closest('[data-admin-action-log-open]') : null;
                    if (!trigger) return;
                    event.preventDefault();

                    const url = trigger.getAttribute('data-action-log-url');
                    const fullUrl = trigger.getAttribute('data-action-log-full-url');
                    const title = trigger.getAttribute('data-action-log-title') || 'Action Log';
                    if (titleEl) titleEl.innerHTML = title;
                    if (fullLinkEl && fullUrl) fullLinkEl.href = fullUrl;
                    if (bodyEl) bodyEl.innerHTML = '<div style="padding:36px;text-align:center;color:#64748b;font-size:13px;">Loading action logs…</div>';
                    modal.classList.add('open');

                    if (!url) return;
                    try {
                        const res = await fetch(url, {
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
                            credentials: 'same-origin',
                        });
                        if (!res.ok) throw new Error('HTTP ' + res.status);
                        const html = await res.text();
                        if (bodyEl) bodyEl.innerHTML = html;
                    } catch (err) {
                        if (bodyEl) bodyEl.innerHTML = '<div style="padding:28px;text-align:center;color:#dc2626;font-size:13px;">Could not load action logs. Use "Open Full Activity Logs" below.</div>';
                    }
                });

                const detailDialog = document.getElementById('activity-log-detail-modal');
                if (detailDialog && detailDialog.dataset.initialized !== '1') {
                    detailDialog.dataset.initialized = '1';
                    const dTitle = detailDialog.querySelector('[data-activity-modal-title]');
                    const dSubtitle = detailDialog.querySelector('[data-activity-modal-subtitle]');
                    const dBody = detailDialog.querySelector('[data-activity-modal-body]');
                    detailDialog.querySelectorAll('[data-activity-modal-close]').forEach(btn => btn.addEventListener('click', () => detailDialog.close()));
                    detailDialog.addEventListener('click', e => { if (e.target === detailDialog) detailDialog.close(); });

                    document.addEventListener('click', (event) => {
                        const trigger = event.target instanceof Element ? event.target.closest('[data-activity-detail]') : null;
                        if (!trigger) return;
                        let data = null;
                        try { data = JSON.parse(trigger.getAttribute('data-activity-detail') || 'null'); } catch { return; }
                        if (!data) return;

                        dTitle.textContent = data.grouped
                            ? `Request action group (${data.group_count} actions) · ${data.module}`
                            : `Log #${data.id}${data.step_label ? ` (Step ${data.step_label})` : ''} · ${data.module} · ${data.action}`;
                        dSubtitle.textContent = `${data.timestamp} · ${data.user} · IP: ${data.ip}`;

                        const nodes = [];
                        const addCard = (heading, content, isPre = false) => {
                            const sec = document.createElement('section');
                            sec.className = 'accepted-document-mismatch-card';
                            const h = document.createElement('h3');
                            h.textContent = heading;
                            sec.appendChild(h);
                            if (isPre) {
                                const pre = document.createElement('pre');
                                pre.className = 'activity-log-pre';
                                pre.textContent = JSON.stringify(content, null, 2);
                                sec.appendChild(pre);
                            } else {
                                const p = document.createElement('p');
                                p.style.margin = '0';
                                p.style.fontSize = '13px';
                                p.textContent = content;
                                sec.appendChild(p);
                            }
                            nodes.push(sec);
                        };

                        addCard('Summary', `${data.description} (Subject: ${data.subject}, Route: ${data.method} ${data.route})`);
                        if (data.grouped && Array.isArray(data.group_entries)) {
                            const history = data.group_entries.map(entry => `${entry.step_label} · ${entry.description}${entry.undone ? ' (undone)' : ''}`).join('\n');
                            addCard(`All actions in this request (${data.group_count})`, history || 'No request actions found.');
                        }
                        if (data.blocker) addCard('Undo Prerequisite', data.blocker);
                        if (data.undone_at) addCard('Undo Record', `Undone on ${data.undone_at} PHT by ${data.undone_by || 'IT Admin'}${data.undo_notes ? ` — Notes: ${data.undo_notes}` : ''}`);
                        if (data.before !== null && data.before !== undefined) addCard('Previous State (Before)', data.before, true);
                        if (data.after !== null && data.after !== undefined) addCard('Updated State (After)', data.after, true);
                        dBody.replaceChildren(...nodes);
                        detailDialog.showModal();
                    });
                }
            })();
            </script>
            @endpush
        @endonce
    @endif
    @if($showRemoval ?? false)
        @php
            $removePrereqNote = $adminRemoveBlocker
                ? ' Prerequisite(s) will be resolved automatically first: '.$adminRemoveBlocker['message']
                : '';
        @endphp
        <form method="POST" action="{{ route('rfp.destroy', $rfp) }}" class="no-print" style="margin:0"
            data-confirm-password
            data-confirm="Permanently remove request {{ $adminRequestReference }} and its attached documents? The vehicle records will remain. This can be restored from Activity Logs.{{ $removePrereqNote }}"
            data-confirm-title="Remove request?" data-confirm-accept="Remove request" data-confirm-tone="danger">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state_token" value="{{ $adminRequestStateToken }}">
            <input type="hidden" name="resolve_prerequisites" value="1">
            <button type="submit" class="btn btn-secondary" style="color:#dc2626" @if($adminRemoveBlocker) title="Will auto-resolve prerequisite: {{ $adminRemoveBlocker['message'] }}" @endif aria-label="Remove request {{ $adminRequestReference }}">Remove Request</button>
        </form>
        @if(!$adminUndoBlocker && $adminRemoveBlocker)
            <span class="no-print" style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;" role="status">
                <span>Prerequisite: {{ $adminRemoveBlocker['message'] }}</span>
                @if(!empty($adminRemoveBlocker['url']))
                    <a href="{{ $adminRemoveBlocker['url'] }}" style="color:#b45309;text-decoration:underline;font-weight:700;">Open {{ $adminRemoveBlocker['link_label'] ?: 'prerequisite' }} &rarr;</a>
                @endif
            </span>
        @endif
    @endif
@endcan
