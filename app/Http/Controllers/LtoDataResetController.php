<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferRequest;
use App\Models\DealerReceiptDocument;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoNotification;
use App\Models\LtoRecord;
use App\Models\ManualVehicleDocument;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\UserActivityLog;
use App\Models\VehicleImportDraft;
use App\Models\VehicleRegistrationDocument;
use App\Services\ResetLtoData;
use App\Services\UserActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class LtoDataResetController extends Controller
{
    public function index(): View
    {
        return view('admin.lto-data-reset', [
            'title' => 'Reset LTO Data',
            'targets' => ResetLtoData::targetOptions(),
            'counts' => [
                'LTO processing records' => LtoRecord::count(),
                'Saved import drafts' => VehicleImportDraft::count(),
                'Payment requests (RFP)' => PaymentRequest::count(),
                'Payment request items' => PaymentRequestItem::count(),
                'Registration documents' => VehicleRegistrationDocument::count() + ImportedRegistrationDocument::count() + DealerReceiptDocument::count() + ManualVehicleDocument::count(),
                'Timeline transfer history' => AreaTransferRequest::count(),
                'LTO notifications' => LtoNotification::count(),
                'RFP number sequences' => DB::table('payment_request_sequences')->count(),
                'Activity logs' => Schema::hasTable('user_activity_logs') ? UserActivityLog::count() : 0,
            ],
        ]);
    }

    public function destroy(Request $request, ResetLtoData $reset): RedirectResponse
    {
        $validated = $request->validate([
            'reset_targets' => [
                'required', 'array', 'min:1',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_array($value) && in_array(ResetLtoData::TARGET_ALL, $value, true) && count($value) > 1) {
                        $fail('Choose either All operational LTO data or one or more specific reset options.');
                    }
                },
            ],
            'reset_targets.*' => ['required', 'string', 'distinct', Rule::in(ResetLtoData::targetValues())],
            'password' => ['required', 'string', 'current_password'],
            'confirmation' => ['required', 'string', Rule::in(['RESET LTO DATA'])],
        ], [
            'confirmation.in' => 'Type RESET LTO DATA exactly to confirm the reset.',
        ]);

        // The reset request itself must not recreate an activity log after the
        // selected logs have just been deleted by the reset service.
        UserActivityLogger::skipRequest($request);

        try {
            $counts = $reset->reset($validated['reset_targets']);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('admin.lto-data-reset.index')
                ->with('error', 'LTO data could not be reset. No changes were saved. Please try again.');
        }

        Log::notice('LTO data reset completed.', [
            'administrator_id' => $request->user()->id,
            'targets' => $validated['reset_targets'],
            'deleted' => $counts,
        ]);

        $issues = [];
        if ($counts['failed_file_deletions'] > 0) {
            $issues[] = 'Some uploaded document files could not be removed. Check storage permissions and the application log.';
        }
        if ($counts['failed_id_resets'] > 0) {
            $issues[] = 'Some database IDs could not restart at 1. Review the application log and retry Request numbering and database IDs for empty tables.';
        }
        if ($issues) {
            return redirect()->route('admin.lto-data-reset.index')->with('error', 'The selected data was reset. '.implode(' ', $issues));
        }

        $targets = $validated['reset_targets'];
        if ($targets !== [ResetLtoData::TARGET_ALL]) {
            return redirect()->route('admin.lto-data-reset.index')->with('success', sprintf(
                'Reset completed for %s.',
                implode(', ', ResetLtoData::targetTitles($targets)),
            ));
        }

        return redirect()->route('admin.lto-data-reset.index')->with('success', sprintf(
            'LTO reset removed %d records, %d saved import drafts, %d payment requests, %d payment items, %d registration documents, %d timeline transfers, %d notifications, %d activity logs, and %d saved RFP sequences. Uploaded OR/CR files and staged import files were also removed. Request numbers, series, and operational database IDs restart at 1.',
            $counts['lto_records'],
            $counts['vehicle_import_drafts'],
            $counts['payment_requests'],
            $counts['payment_request_items'],
            $counts['vehicle_registration_documents'] + $counts['imported_registration_documents'] + $counts['dealer_receipt_documents'] + $counts['manual_vehicle_documents'],
            $counts['area_transfer_requests'],
            $counts['lto_notifications'],
            $counts['user_activity_logs'],
            $counts['payment_request_sequences'],
        ));
    }
}
