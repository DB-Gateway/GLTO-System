@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <style>
        .activity-log-page { display: flex; flex-direction: column; gap: 18px; }
        .activity-log-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
        .activity-log-stat { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 18px; }
        .activity-log-stat-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #64748b; }
        .activity-log-stat-value { font-size: 24px; font-weight: 800; color: #0f172a; margin-top: 4px; font-variant-numeric: tabular-nums; }
        .activity-log-filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; align-items: end; }
        .activity-log-filters label { display: block; font-size: 11px; font-weight: 700; color: #475569; margin-bottom: 4px; text-transform: uppercase; }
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

@section('content')
<div class="activity-log-page">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
        <div>
            <h1 style="margin:0;font-size:22px;font-weight:800;color:#0f172a;">User Activity Logs</h1>
        </div>
        @if(!empty($requestId))
            <div style="display:flex;align-items:center;gap:8px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:6px 12px;font-size:12.5px;color:#1e40af;font-weight:600;">
                <span>Filtered to Request: <strong>{{ $filteredRequest ? ($filteredRequest->request_series_code ?: $filteredRequest->rfp_number) : ('#'.$requestId) }}</strong></span>
                @if($filteredRequest)
                    <a href="{{ route('rfp.show', $filteredRequest) }}" class="btn btn-secondary btn-sm" style="padding:2px 8px;font-size:11.5px;">Open Request</a>
                @endif
                <a href="{{ route('admin.activity-logs.index') }}" class="btn btn-secondary btn-sm" style="padding:2px 8px;font-size:11.5px;">Show All</a>
            </div>
        @endif
    </div>

    <div class="activity-log-stats">
        <div class="activity-log-stat">
            <div class="activity-log-stat-label">Total Logged Actions</div>
            <div class="activity-log-stat-value">{{ number_format($stats['total']) }}</div>
        </div>
        <div class="activity-log-stat">
            <div class="activity-log-stat-label">Ready to Undo</div>
            <div class="activity-log-stat-value" style="color:#1d4ed8;">{{ number_format($stats['undoable']) }}</div>
        </div>
        <div class="activity-log-stat">
            <div class="activity-log-stat-label">Already Undone</div>
            <div class="activity-log-stat-value" style="color:#b45309;">{{ number_format($stats['undone']) }}</div>
        </div>
    </div>

    <div class="table-card" style="padding:16px;">
        <form method="GET" action="{{ route('admin.activity-logs.index') }}" class="activity-log-filters">
            @if(!empty($requestId))
                <input type="hidden" name="request_id" value="{{ $requestId }}">
            @endif
            <div style="grid-column: span 2; min-width: 220px;">
                <label for="logSearch">Search</label>
                <input type="text" id="logSearch" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="User, CS no, series code, action, description...">
            </div>
            <div>
                <label for="logModule">Module</label>
                <select id="logModule" name="module" class="form-control form-control-sm">
                    <option value="">All modules</option>
                    @foreach($modules as $mod)
                        <option value="{{ $mod }}" @selected($module === $mod)>{{ $mod }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="logRole">Role</label>
                <select id="logRole" name="role" class="form-control form-control-sm">
                    <option value="">All roles</option>
                    @foreach($roles as $r)
                        <option value="{{ $r }}" @selected($role === $r)>{{ $r }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="logUser">User</label>
                <select id="logUser" name="user_id" class="form-control form-control-sm">
                    <option value="">All users</option>
                    @foreach($users as $u)
                        <option value="{{ $u->id }}" @selected($userId === $u->id)>{{ $u->name }} ({{ $u->role }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="logStatus">State</label>
                <select id="logStatus" name="status" class="form-control form-control-sm">
                    <option value="all" @selected($status === 'all')>All</option>
                    <option value="undoable" @selected($status === 'undoable')>Undoable only</option>
                    <option value="active" @selected($status === 'active')>Active (not undone)</option>
                    <option value="undone" @selected($status === 'undone')>Undone</option>
                </select>
            </div>
            <div>
                <label for="logDateFrom">From date</label>
                <input type="date" id="logDateFrom" name="date_from" value="{{ $dateFrom }}" class="form-control form-control-sm">
            </div>
            <div>
                <label for="logDateTo">To date</label>
                <input type="date" id="logDateTo" name="date_to" value="{{ $dateTo }}" class="form-control form-control-sm">
            </div>
            <div style="display:flex;gap:8px;">
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ route('admin.activity-logs.index') }}" class="btn btn-secondary btn-sm">Reset</a>
            </div>
        </form>
    </div>

    <div class="table-card" style="padding:0;overflow:hidden;">
        @include('admin._activity-logs-table', ['logs' => $logs, 'logMeta' => $logMeta, 'isModalFragment' => false])
    </div>
</div>

<dialog id="activity-log-detail-modal" class="accepted-document-mismatch-modal" style="width:min(720px, calc(100vw - 32px));" aria-labelledby="activity-log-detail-title">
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
    const dialog = document.getElementById('activity-log-detail-modal');
    if (!dialog) return;
    const titleEl = dialog.querySelector('[data-activity-modal-title]');
    const subtitleEl = dialog.querySelector('[data-activity-modal-subtitle]');
    const bodyEl = dialog.querySelector('[data-activity-modal-body]');
    dialog.querySelectorAll('[data-activity-modal-close]').forEach(btn => btn.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-activity-detail]') : null;
        if (!trigger) return;
        let data = null;
        try { data = JSON.parse(trigger.getAttribute('data-activity-detail') || 'null'); } catch { return; }
        if (!data) return;

        titleEl.textContent = data.grouped
            ? `Request action group (${data.group_count} actions) · ${data.module}`
            : `Log #${data.id}${data.step_label ? ` (Step ${data.step_label})` : ''} · ${data.module} · ${data.action}`;
        subtitleEl.textContent = `${data.timestamp} · ${data.user} · IP: ${data.ip}`;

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
        if (data.blocker) {
            addCard('Undo Prerequisite', data.blocker);
        }
        if (data.undone_at) {
            addCard('Undo Record', `Undone on ${data.undone_at} PHT by ${data.undone_by || 'IT Admin'}${data.undo_notes ? ` — Notes: ${data.undo_notes}` : ''}`);
        }
        if (data.before !== null && data.before !== undefined) {
            addCard('Previous State (Before)', data.before, true);
        }
        if (data.after !== null && data.after !== undefined) {
            addCard('Updated State (After)', data.after, true);
        }
        bodyEl.replaceChildren(...nodes);
        dialog.showModal();
    });
})();
</script>
@endpush
@endsection
