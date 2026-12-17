@can('administer-processing-records')
    @php
        $adminDealerPlan = app(\App\Services\AdminUndoPrerequisiteService::class)->forDealerReceipt($record);
    @endphp
    @if($adminDealerPlan['has_any'])
        <div class="table-card no-print" style="margin:0 0 16px;padding:14px 16px;border-color:#fde68a;background:#fffbeb;">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:8px;">
                <strong style="font-size:12.5px;color:#92400e;">IT Admin · Uploaded Receipt &amp; Confirmation Undo Controls</strong>
                @if(!$adminDealerPlan['undo_document']['allowed'] && $adminDealerPlan['documents']->isNotEmpty())
                    <span style="font-size:11.5px;font-weight:600;color:#b45309;">Prerequisite: {{ $adminDealerPlan['undo_document']['blocker_summary'] }}</span>
                @endif
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                @if($adminDealerPlan['has_confirmation'])
                    <form method="POST" action="{{ route('lto.admin.undo-dealer-receipt', $record) }}" style="margin:0;"
                        data-confirm="Undo saved Dealer Receipt confirmation for CS #{{ $record->cs_no }}? This allows undoing uploaded receipt documents and signed transmittals step by step."
                        data-confirm-title="Undo Dealer Receipt Confirmation?"
                        data-confirm-accept="Undo confirmation"
                        data-confirm-tone="warning"
                        data-confirm-password>
                        @csrf
                        <button type="submit" class="btn btn-secondary btn-sm">Undo Dealer Receipt Confirmation</button>
                    </form>
                @endif

                @foreach($adminDealerPlan['documents'] as $adminDealerDoc)
                    @php
                        $docLabel = match (true) {
                            str_contains((string) $adminDealerDoc->document_type, 'authorization') => 'Authorization Letter',
                            str_contains((string) $adminDealerDoc->document_type, 'signed_receipt') => 'Signed Receipt',
                            default => ucwords(str_replace('_', ' ', (string) $adminDealerDoc->document_type)),
                        };
                    @endphp
                    <form method="POST" action="{{ route('lto.admin.undo-dealer-receipt-document', [$record, $adminDealerDoc]) }}" style="margin:0;"
                        data-confirm="Undo uploaded {{ $docLabel }} ({{ $adminDealerDoc->original_name }}) for CS #{{ $record->cs_no }}? The file will be archived and can be restored from Activity Logs.{{ !$adminDealerPlan['undo_document']['allowed'] ? ' Saved Dealer Receipt confirmation will also be cleared.' : '' }}"
                        data-confirm-title="Undo Uploaded {{ $docLabel }}?"
                        data-confirm-accept="Undo upload"
                        data-confirm-tone="warning"
                        data-confirm-password>
                        @csrf
                        <button type="submit" class="btn btn-secondary btn-sm">Undo {{ $docLabel }} ({{ \Illuminate\Support\Str::limit($adminDealerDoc->original_name, 26) }})</button>
                    </form>
                @endforeach

                @if($adminDealerPlan['has_bank_transmittal'])
                    <form method="POST" action="{{ route('lto.admin.undo-bank-transmittal', $record) }}" style="margin:0;"
                        data-confirm="Undo Bank/Company Transmittal confirmation for CS #{{ $record->cs_no }}?"
                        data-confirm-title="Undo Bank/Company Transmittal?"
                        data-confirm-accept="Undo bank transmittal"
                        data-confirm-tone="warning"
                        data-confirm-password>
                        @csrf
                        <button type="submit" class="btn btn-secondary btn-sm">Undo Bank Transmittal</button>
                    </form>
                @endif
            </div>
        </div>
    @endif
@endcan
