@php($importErrors = $importErrors ?? session('vehicle_import_errors'))
@if($importErrors)
    <div class="gls-modal" id="importErrorsModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="importErrorsTitle" aria-describedby="importErrorsDescription" data-auto-open-dialog>
        <div class="modal-card unified-import-card">
            <div class="modal-header">
                <h3 class="modal-title" id="importErrorsTitle" tabindex="-1" data-modal-autofocus>Import failed</h3>
                <button type="button" class="modal-close" data-close-dialog aria-label="Close import errors">&times;</button>
            </div>
            <div class="modal-body">
                <p id="importErrorsDescription">{{ $importErrors['description'] ?? 'No records were saved. Correct the errors below, then upload the file again.' }}</p>
                @if(!empty($importErrors['messages']))
                    <ul class="unified-import-error-summary">
                        @foreach($importErrors['messages'] as $importMessage)
                            <li>{{ $importMessage }}</li>
                        @endforeach
                    </ul>
                @endif
                @if(!empty($importErrors['rows']))
                    <ol class="unified-import-errors">
                        @foreach($importErrors['rows'] as $importError)
                            <li class="unified-import-error-row">
                                <h4>Worksheet row {{ $importError['row'] }}@if(!empty($importError['cs_has_space'])) — CS No. <code class="unified-import-cs-space">{{ $importError['cs_no'] }}</code>@elseif(filled($importError['cs_no'] ?? null)) — CS No. {{ $importError['cs_no'] }}@endif</h4>
                                <dl>
                                    @if(filled($importError['brand'] ?? null))
                                        <div><dt>Brand</dt><dd>{{ $importError['brand'] }}</dd></div>
                                    @endif
                                    <div><dt>Branch</dt><dd>{{ filled($importError['branch'] ?? null) ? $importError['branch'] : '(blank)' }}</dd></div>
                                    @if(filled($importError['model'] ?? null))
                                        <div><dt>Product Description</dt><dd>{{ $importError['model'] }}</dd></div>
                                    @endif
                                    <div><dt>Area Region</dt><dd>{{ filled($importError['region'] ?? null) ? $importError['region'] : '(blank)' }}</dd></div>
                                </dl>
                                <ul class="unified-import-error-reasons">
                                    @foreach($importError['reasons'] ?? [] as $importReason)
                                        <li>{{ $importReason }}</li>
                                    @endforeach
                                </ul>
                                @if(!empty($importError['hints']))
                                    <div class="unified-import-error-hints">
                                        <strong>Hints</strong>
                                        <ul>
                                            @foreach($importError['hints'] as $importHint)
                                                <li>{{ $importHint }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>
            <div class="modal-footer">
                @if($importErrors['review_pending'] ?? false)
                    <button type="button" class="btn btn-primary" data-close-dialog>Return to pending import</button>
                @else
                    <button type="button" class="btn btn-secondary" data-close-dialog>Close</button>
                    <button type="button" class="btn btn-primary" data-open-dialog="importModal">Correct and upload again</button>
                @endif
            </div>
        </div>
    </div>
@endif
