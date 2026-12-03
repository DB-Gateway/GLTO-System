<?php

namespace App\Http\Controllers;

use App\Models\LtoRecord;
use App\Services\LtoRequestWorkflow;
use App\Services\ManualVehicleEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ManualVehicleDocumentController extends Controller
{
    public function extract(Request $request, ManualVehicleEntry $entries)
    {
        Gate::authorize('manage-vehicle-records');
        $result = $entries->stage($request);

        $documents = [];
        foreach ($result['source']['documents'] as $type => $document) {
            $documents[$type] = ['filename' => $document['original_name'], 'mime_type' => $document['mime_type'],
                'preview_url' => route('lto.manual-document.preview', ['document_token' => $result['source']['token'], 'type' => $type])];
        }

        return response()->json(['token' => $result['source']['token'], 'values' => $result['values'], 'matched' => true, 'documents' => $documents]);
    }

    public function preview(Request $request, ManualVehicleEntry $entries)
    {
        Gate::authorize('manage-vehicle-records');

        $source = $entries->source($request);
        $type = (string) $request->input('type', 'official_receipt');
        abort_unless(isset($source['documents'][$type]), 404);

        return $this->stream($source['documents'][$type]);
    }

    public function savedPreview(Request $request, LtoRecord $record)
    {
        abort_unless(app(LtoRequestWorkflow::class)->visibleRecords($request->user())->whereKey($record->id)->exists(), 404);
        $source = $record->manualSourceDocuments()->when($request->filled('document'), fn ($query) => $query->whereKey($request->input('document')))->first();
        abort_unless($source, 404);

        return $this->stream($source->toArray());
    }

    private function stream(array $source)
    {
        try {
            $stream = Storage::disk($source['disk'])->readStream($source['path']);
        } catch (\Throwable $exception) {
            report($exception);
            abort(404, 'The OR/CR source is unavailable.');
        }
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, ['Content-Type' => $source['mime_type'], 'Content-Disposition' => 'inline; filename="or-cr-source"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
