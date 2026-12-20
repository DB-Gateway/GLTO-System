<div class="table-responsive">
    <table class="gls-table" style="width:100%;margin:0;">
        <thead>
            <tr>
                <th style="width:155px;">Date &amp; Time (PHT)</th>
                <th style="width:160px;">User</th>
                <th style="width:105px;">Module</th>
                <th style="width:110px;text-align:center;">Request group</th>
                <th>Action &amp; Description</th>
                <th style="width:135px;">Subject</th>
                <th style="width:120px;">Status</th>
                <th style="width:170px;text-align:right;">Controls</th>
            </tr>
        </thead>
        <tbody>
            @forelse($logs as $log)
                @php
                    $timestamp = $log->created_at?->timezone('Asia/Manila')->format('M d, Y, g:i:s A') ?? '—';
                    $meta = $logMeta[$log->id] ?? [
                        'step_label' => null,
                        'allowed' => $log->canBeUndone(),
                        'status' => $log->undone_at ? 'undone' : ($log->canBeUndone() ? 'ready' : 'readonly'),
                        'blockers' => [],
                        'blocker_summary' => null,
                    ];
                    $stepLabel = $meta['step_label'] ?? null;
                    $firstBlocker = $meta['blockers'][0] ?? null;
                    $isGrouped = (bool) ($meta['grouped'] ?? false);
                    $groupCount = (int) ($meta['group_count'] ?? 0);
                    $groupEntries = $meta['group_entries'] ?? [];
                    $detailPayload = [
                        'id' => $log->id,
                        'step_label' => $stepLabel,
                        'grouped' => $isGrouped,
                        'group_count' => $groupCount,
                        'group_entries' => $groupEntries,
                        'timestamp' => $timestamp.' PHT',
                        'user' => $log->user_name.($log->user_role ? ' ('.$log->user_role.')' : ''),
                        'module' => $log->module,
                        'action' => $log->action,
                        'description' => $log->description,
                        'subject' => $log->subject_label ?: '—',
                        'method' => $log->method ?: '—',
                        'route' => $log->route_name ?: '—',
                        'ip' => $log->ip_address ?: '—',
                        'before' => $log->before_state,
                        'after' => $log->after_state,
                        'undone_at' => $log->undone_at?->timezone('Asia/Manila')->format('M d, Y, g:i:s A'),
                        'undone_by' => $log->undone_by_name,
                        'undo_notes' => $log->undo_notes,
                        'blocker' => $meta['blocker_summary'] ?? null,
                    ];
                @endphp
                <tr>
                    <td style="font-size:12px;white-space:nowrap;">{{ $timestamp }}</td>
                    <td>
                        <div style="font-weight:700;font-size:12.5px;color:#0f172a;">{{ $log->user_name }}</div>
                        @if($log->user_role)
                            <div style="font-size:11px;color:#64748b;">{{ $log->user_role }}</div>
                        @endif
                    </td>
                    <td><span class="activity-log-badge activity-log-badge--module">{{ $log->module }}</span></td>
                    <td style="text-align:center;white-space:nowrap;">
                        @if($isGrouped)
                            <span class="activity-log-badge activity-log-badge--step"
                                title="{{ $groupCount }} actions are represented by one request log. The next eligible action is checked against its prerequisites.">
                                {{ $groupCount }} actions
                            </span>
                        @elseif($stepLabel)
                            <span class="activity-log-badge {{ $meta['status'] === 'undone' ? 'activity-log-badge--step-undone' : 'activity-log-badge--step' }}"
                                title="Action {{ $meta['step'] }} of {{ $meta['total'] }} done on {{ $log->subject_label ?: 'this record' }}">
                                {{ $stepLabel }}
                            </span>
                        @elseif($meta['status'] === 'admin_undo')
                            <span class="activity-log-badge activity-log-badge--readonly">Undo Log</span>
                        @else
                            <span style="color:#94a3b8;font-size:12px;">—</span>
                        @endif
                    </td>
                    <td>
                        <div style="font-weight:600;font-size:12.5px;color:#0f172a;">
                            @if($isGrouped)
                                Request action group ({{ $groupCount }} actions)
                                <div style="font-size:11.5px;font-weight:500;color:#475569;margin-top:2px;">Next: {{ $log->description }}</div>
                            @else
                                {{ $log->description }}
                            @endif
                        </div>
                        <div style="font-size:11px;color:#64748b;font-family:monospace;">{{ $log->action }}@if($log->ip_address) · {{ $log->ip_address }}@endif</div>
                        @if($meta['status'] === 'blocked' && $firstBlocker)
                            <div class="activity-log-prereq">
                                Prerequisite: {{ $firstBlocker['message'] }}
                                @if(!empty($firstBlocker['url']))
                                    <a href="{{ $firstBlocker['url'] }}" style="color:#92400e;text-decoration:underline;margin-left:4px;">Open {{ $firstBlocker['link_label'] ?: 'item' }} &rarr;</a>
                                @endif
                            </div>
                        @endif
                    </td>
                    <td style="font-family:monospace;font-size:12px;">
                        @if($log->payment_request_id)
                            <a href="{{ route('admin.activity-logs.index', ['request_id' => $log->payment_request_id]) }}" title="Filter all actions for this request" style="color:#1d4ed8;text-decoration:underline;">{{ $log->subject_label ?: ('RFP #'.$log->payment_request_id) }}</a>
                        @else
                            {{ $log->subject_label ?: '—' }}
                        @endif
                    </td>
                    <td>
                        @if($meta['status'] === 'undone')
                            <span class="activity-log-badge activity-log-badge--undone" title="Undone by {{ $log->undone_by_name }} on {{ $log->undone_at?->timezone('Asia/Manila')->format('M d, Y g:i A') }} PHT">Undone</span>
                        @elseif($meta['status'] === 'ready')
                            <span class="activity-log-badge activity-log-badge--active">Ready to Undo</span>
                        @elseif($meta['status'] === 'blocked')
                            <span class="activity-log-badge activity-log-badge--blocked" title="{{ $meta['blocker_summary'] }}">Prerequisite</span>
                        @elseif($meta['status'] === 'admin_undo')
                            <span class="activity-log-badge activity-log-badge--readonly">Admin Undo</span>
                        @else
                            <span class="activity-log-badge activity-log-badge--readonly">Logged</span>
                        @endif
                    </td>
                    <td style="text-align:right;white-space:nowrap;">
                        <div style="display:inline-flex;gap:6px;align-items:center;justify-content:flex-end;">
                            <button type="button" class="btn btn-secondary btn-sm"
                                data-activity-detail="{{ json_encode($detailPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) }}">
                                Details
                            </button>
                            @if($meta['status'] === 'ready')
                                @php
                                    $confirmPrereqNote = $isGrouped
                                        ? " This request contains {$groupCount} logged actions; only the next eligible action will be undone."
                                        : '';
                                @endphp
                                <form method="POST" action="{{ route('admin.activity-logs.undo', $log) }}" style="margin:0;"
                                    data-confirm-password
                                    data-confirm="Undo {{ $stepLabel ? 'step '.$stepLabel.' · ' : '' }}action #{{ $log->id }} ({{ $log->description }})? This reverts the recorded change.{{ $confirmPrereqNote }}"
                                    data-confirm-title="Undo User Action{{ $stepLabel ? ' ('.$stepLabel.')' : '' }}"
                                    data-confirm-accept="Confirm Undo"
                                    data-confirm-tone="danger">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm" style="color:#dc2626;border-color:#fca5a5;">Undo{{ $isGrouped ? ' next' : ($stepLabel ? ' ('.$stepLabel.')' : '') }}</button>
                                </form>
                            @elseif($meta['status'] === 'blocked' && $firstBlocker)
                                <span class="activity-log-badge activity-log-badge--blocked" title="{{ $meta['blocker_summary'] }}">Undo blocked</span>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" style="text-align:center;padding:36px;color:#64748b;">No activity logs matched the current filters.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
@if($logs->hasPages() && empty($isModalFragment))
    <div style="padding:12px 16px;border-top:1px solid #e2e8f0;">
        {{ $logs->links('pagination.gls') }}
    </div>
@endif
