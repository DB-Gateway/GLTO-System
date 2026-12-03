<?php

namespace App\Http\Controllers;

use App\Models\LtoRecord;
use App\Services\AdminImportedTimelineUndo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AdminImportedTimelineController extends Controller
{
    public function undo(Request $request, LtoRecord $record, AdminImportedTimelineUndo $undo)
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate([
            'password' => ['required', 'string', 'current_password'],
            'state_token' => ['required', 'string', 'size:64'],
            'action' => ['required', Rule::in(['physical_plate', 'official_receipt', 'certificate_of_registration'])],
        ]);
        $undo->undo($record, $request->user(), $data['action'], $data['state_token']);

        return back()->with('success', 'Registration step undone. Previous details were saved in the audit history.');
    }

    public function download(LtoRecord $record, int $audit)
    {
        Gate::authorize('administer-processing-records');
        $entry = DB::table('imported_timeline_undo_audits')->where('lto_record_id', $record->id)->where('id', $audit)->first();
        abort_unless($entry, 404);
        $document = json_decode($entry->previous_state, true)['document'] ?? null;
        abort_unless(is_array($document) && isset($document['disk'], $document['path']), 404);
        $stream = Storage::disk($document['disk'])->readStream($document['path']);
        abort_unless(is_resource($stream), 404);
        $filename = basename(str_replace('\\', '/', $document['original_name'] ?? 'registration-document'));

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, ['Content-Type' => $document['mime_type'] ?? 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
