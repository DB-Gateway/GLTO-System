@can('administer-processing-records')
    @if($archivedRegistrationDocuments->isNotEmpty())
        <section class="rfp-section rfp-vehicle-details" aria-labelledby="archived-documents-title">
            <div class="rfp-section-body">
                <h2 id="archived-documents-title" class="rfp-section-title">Undone registration documents</h2>
                <p class="rfp-hint">These files were retained when an administrator undid an upload.</p>
                <ul>
                    @foreach($archivedRegistrationDocuments as $audit)
                        @php($archivedFile = $audit->previous_state['document'] ?? [])
                        <li>
                            <a href="{{ route('rfp.admin-undo-archive.download', [$rfp, $audit->id]) }}" data-loading-skip>{{ $archivedFile['original_name'] ?? 'Registration document' }}</a>
                            — {{ ($archivedFile['document_type'] ?? '') === 'official_receipt' ? 'Official Receipt' : 'Certificate of Registration' }},
                            undone by {{ $audit->actor_name ?: 'IT Admin' }} on {{ \Illuminate\Support\Carbon::parse($audit->created_at)->timezone('Asia/Manila')->format('M d, Y, g:i A') }}
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif
@endcan
