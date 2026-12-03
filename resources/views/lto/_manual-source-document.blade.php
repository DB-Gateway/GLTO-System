@if($record->manualSourceDocuments->isNotEmpty())
    <div class="table-card" style="padding:16px 20px;margin-bottom:18px;">
        <strong style="font-size:13px;">Manual entry OR/CR source</strong>
        @foreach($record->manualSourceDocuments as $document)
            <a href="{{ route('lto.manual-source.preview', ['record' => $record, 'document' => $document->id]) }}" target="_blank" rel="noopener" style="display:block;font-size:13px;margin-top:6px;overflow-wrap:anywhere;">{{ $document->original_name }}</a>
        @endforeach
    </div>
@endif
