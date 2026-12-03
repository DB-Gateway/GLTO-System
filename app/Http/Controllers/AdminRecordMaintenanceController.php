<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferRequest;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\VehicleRegistrationDocument;
use App\Services\AdminRecordMaintenance;
use App\Services\AdminRegistrationUndo;
use App\Services\AdminTransferUndo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class AdminRecordMaintenanceController extends Controller
{
    public function downloadArchivedDocument(PaymentRequest $rfp, int $audit)
    {
        Gate::authorize('administer-processing-records');
        $entry = DB::table('admin_timeline_undo_audits')->where('id', $audit)->where('payment_request_id', $rfp->id)
            ->where('action', 'document')->first();
        abort_unless($entry, 404);
        $state = json_decode($entry->previous_state, true);
        $file = $state['document'] ?? [];
        abort_unless(is_string($file['disk'] ?? null) && is_string($file['path'] ?? null) && Storage::disk($file['disk'])->exists($file['path']), 404);

        return Storage::disk($file['disk'])->download($file['path'], $file['original_name'] ?? 'registration-document', [
            'Content-Type' => $file['mime_type'] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function undoRegistration(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, string $action, AdminRegistrationUndo $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password'],
            'document_id' => ['nullable', 'integer']]);
        $document = $action === 'document' ? VehicleRegistrationDocument::findOrFail($data['document_id'] ?? 0) : null;
        $maintenance->undo($rfp, $item, $request->user(), $data['state_token'], $action, $document);

        return back()->with('success', 'Registration step undone.');
    }

    public function undoTransfer(Request $request, AreaTransferRequest $transfer, AdminTransferUndo $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password']]);
        $target = $maintenance->undo($transfer, $request->user(), $data['state_token']);

        return back()->with('success', "Transfer returned to {$target}.");
    }

    public function undo(Request $request, PaymentRequest $rfp, AdminRecordMaintenance $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password']]);
        $target = $maintenance->undo($rfp, $request->user(), $data['state_token']);

        return back()->with('success', "Request {$rfp->rfp_number} moved back to {$target}. Linked vehicle statuses were updated.");
    }

    public function destroy(Request $request, PaymentRequest $rfp, AdminRecordMaintenance $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate([
            'state_token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'current_password'],
        ]);
        $maintenance->remove($rfp, $request->user(), $data['state_token']);

        return redirect()->route('lto.index')->with('success', "Request {$rfp->rfp_number} was removed. Its vehicle records were kept.");
    }
}
