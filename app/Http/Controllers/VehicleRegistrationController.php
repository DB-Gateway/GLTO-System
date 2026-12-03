<?php

namespace App\Http\Controllers;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\VehicleRegistrationDocument;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Services\VehicleRegistrationWorkflow;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class VehicleRegistrationController extends Controller
{
    public function __construct(
        private readonly VehicleRegistrationWorkflow $workflow,
        private readonly RequestActivityLock $activityLock = new RequestActivityLock
    ) {}

    public function activityStatus(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeDocumentViewer($request, $rfp);
        $conflict = $this->activityLock->checkRequest($rfp, $request->user());

        return response()->json([
            'in_conflict' => $conflict !== null,
            'conflict' => $conflict,
        ]);
    }

    public function acquireActivity(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $action = (string) $request->input('action', 'uploading registration documents');
        $conflict = $this->activityLock->acquireRequest($rfp, $request->user(), $action);

        return response()->json([
            'success' => $conflict === null,
            'in_conflict' => $conflict !== null,
            'conflict' => $conflict,
        ], $conflict !== null ? 422 : 200);
    }

    public function releaseActivity(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->activityLock->releaseRequest($rfp, $request->user());

        return response()->json(['success' => true]);
    }

    public function store(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'uploading registration documents', function () use ($request, $rfp, $item) {
            return $this->mutate($rfp, function () use ($request, $rfp, $item) {
                $request->validate([
                    'official_receipt' => ['nullable', 'required_without:certificate_of_registration', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
                    'certificate_of_registration' => ['nullable', 'required_without:official_receipt', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
                    'validation_only' => ['sometimes', 'boolean'],
                    'has_physical_plate' => ['nullable', 'boolean'],
                    'physical_plate_confirmed' => ['nullable', 'boolean'],
                    'mismatch_acknowledged' => ['sometimes', 'boolean'],
                ]);
                $files = [];
                foreach (array_keys(VehicleRegistrationDocument::TYPES) as $type) {
                    if ($request->hasFile($type)) {
                        $files[$type] = $request->file($type);
                    }
                }
                if ($request->boolean('validation_only')) {
                    $this->workflow->checkDocuments($rfp, $item, $files, $request->user(), $request->boolean('mismatch_acknowledged'));

                    return;
                }
                $hasPhysicalPlate = $request->has('has_physical_plate') ? $request->boolean('has_physical_plate') : null;
                $this->workflow->store($rfp, $item, $files, $request->user(),
                    $request->hasFile('certificate_of_registration') ? $hasPhysicalPlate : null,
                    $request->boolean('mismatch_acknowledged'),
                    $request->boolean('physical_plate_confirmed'));
            }, $request->boolean('validation_only')
                ? 'OR and CR checked. The documents are ready to upload.'
                : 'Vehicle registration documents saved. Requests without a confirmed physical plate are Partially Registered.',
                function () use ($item, $request) {
                    if ($request->boolean('validation_only')) {
                        return ['validated' => true];
                    }
                    $savedItem = $item->fresh('record');

                    return ['values' => $savedItem->record?->only(['model', 'color', 'address', 'mv_file_no', 'plate_assignment'])
                        ?? array_intersect_key($savedItem->unit_snapshot ?? [], array_flip(['model', 'color', 'address', 'mv_file_no', 'plate_assignment']))];
                });
        });
    }

    public function updatePhysicalPlate(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        $request->validate([
            'has_physical_plate' => ['required', 'boolean'],
            'physical_plate_confirmed' => ['accepted'],
        ], [
            'physical_plate_confirmed.accepted' => 'Confirm whether this vehicle has a physical plate before saving the change.',
        ]);

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'confirming physical plate', function () use ($request, $rfp, $item) {
            return $this->mutate($rfp,
                fn () => $this->workflow->updatePhysicalPlate($rfp, $item, $request->user(), $request->boolean('has_physical_plate')),
                'Physical plate availability saved.',
                fn () => ['has_physical_plate' => (bool) $item->fresh()->has_physical_plate]);
        });
    }

    public function updateOriginalCr(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        $request->validate([
            'has_original_cr' => ['required', 'boolean'],
            'original_cr_confirmed' => ['accepted'],
        ], [
            'original_cr_confirmed.accepted' => 'Confirm whether this vehicle has an Original CR copy before saving the change.',
        ]);

        $hasOriginalCr = $request->boolean('has_original_cr');

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'confirming original CR copy', function () use ($request, $rfp, $item, $hasOriginalCr) {
            return $this->mutate($rfp,
                fn () => $this->workflow->updateOriginalCr($rfp, $item, $request->user(), $hasOriginalCr),
                $hasOriginalCr ? 'Original CR copy confirmed.' : 'Original CR copy confirmation undone.',
                fn () => ['has_original_cr' => $hasOriginalCr]);
        });
    }

    public function reopenRequest(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        return $this->saveRequestState($request, $rfp, $item, true);
    }

    public function saveRequest(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        return $this->saveRequestState($request, $rfp, $item, false);
    }

    private function saveRequestState(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, bool $reopen): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item);
        return $this->activityLock->runWithRequestLock($rfp, $request->user(), $reopen ? 'reopening registration request' : 'saving registration request', function () use ($request, $rfp, $item, $reopen) {
            return $this->mutate($rfp, fn () => $this->workflow->setRequestReopened($rfp, $item, $request->user(), $reopen),
                $reopen ? 'Registration request reopened and is in progress.' : 'Registration request saved.');
        });
    }

    public function undo(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document): Response
    {
        $this->authorizeProcessor($request, $rfp);
        $this->assertOwnership($rfp, $item, $document);

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'removing a registration document', function () use ($request, $rfp, $item, $document) {
            return $this->mutate($rfp, fn () => $this->workflow->undo($rfp, $item, $document, $request->user()),
                'The uploaded document was removed. You can now choose a replacement.');
        });
    }

    public function download(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document)
    {
        $this->authorizeDocumentViewer($request, $rfp);
        $this->assertOwnership($rfp, $item, $document);

        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('Registration document is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('rfp.show', $rfp)->with('error', 'This document could not be retrieved. The LTO team should check storage or upload it again.');
        }

        $filename = basename(str_replace('\\', '/', $document->original_name));
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?: 'registration-document';

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Stream an uploaded OR/CR inline so authorized users can preview it inside the review or viewer modal. */
    public function preview(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, VehicleRegistrationDocument $document)
    {
        $this->authorizeDocumentViewer($request, $rfp);
        $this->assertOwnership($rfp, $item, $document);
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        try {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('Registration document is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);
            abort(404, 'This document could not be retrieved.');
        }

        return response()->stream(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="registration-document"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function finish(Request $request, PaymentRequest $rfp): Response
    {
        $user = $request->user();
        abort_unless($this->isActive($request) && ($user->isLTOSupervisor() || $user->isLTOStaff()), 403);
        $this->ensureScopedRequestVisible($rfp, $request);
        $request->validate(['verified' => 'accepted'], [
            'verified.accepted' => 'Confirm that you have verified all documents are accurate before finishing this request.',
        ]);

        return $this->activityLock->runWithRequestLock($rfp, $user, 'finalizing registration request', function () use ($rfp, $user) {
            return $this->mutate($rfp, fn () => $this->workflow->finish($rfp, $user),
                'The registration request was finalized and marked REGISTERED.');
        });
    }

    public function verify(Request $request, PaymentRequest $rfp, PaymentRequestItem $item): Response
    {
        $this->authorizeSupervisor($request, $rfp);
        $this->assertOwnership($rfp, $item);

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'verifying registration documents', function () use ($rfp, $item, $request) {
            return $this->mutate($rfp, fn () => $this->workflow->verify($rfp, $item, $request->user()),
                'The Official Receipt and Certificate of Registration for this vehicle have been verified.');
        });
    }

    public function close(Request $request, PaymentRequest $rfp): Response
    {
        $this->authorizeSupervisor($request, $rfp);

        return $this->activityLock->runWithRequestLock($rfp, $request->user(), 'closing registration request', function () use ($rfp, $request) {
            return $this->mutate($rfp, fn () => $this->workflow->close($rfp, $request->user()),
                'The LTO registration request has been marked REGISTERED.');
        });
    }

    private function authorizeDocumentViewer(Request $request, PaymentRequest $rfp): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request)
            && ($user->canProcessLTO() || $user->isDealerPortalViewer() || $user->isDealerGM() || $user->isCNC() || $user->isLTOAdmin() || $user->isGM() || (int) $rfp->requested_by === (int) $user->id), 403);
        $this->ensureScopedRequestVisible($rfp, $request);
    }

    private function authorizeProcessor(Request $request, PaymentRequest $rfp): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request) && ($user->isLTOStaff() || $user->isLTOSupervisor()), 403);
        $this->ensureScopedRequestVisible($rfp, $request);
    }

    private function authorizeSupervisor(Request $request, ?PaymentRequest $rfp = null): void
    {
        $user = $request->user();
        abort_unless($this->isActive($request) && ($user->isLTOSupervisor() || $user->isLTOStaff()), 403);
        if ($rfp) {
            $this->ensureScopedRequestVisible($rfp, $request);
        }
    }

    private function ensureScopedRequestVisible(PaymentRequest $rfp, Request $request): void
    {
        $user = $request->user();
        if ($user && ($user->isCNC() || $user->isDealerPortalViewer() || $user->isBrandScopedViewer() || $user->isDealerGM() || $user->isLTOStaff() || $user->isLTOSupervisor())) {
            abort_unless(app(LtoRequestWorkflow::class)->visibleRequests($user)->whereKey($rfp->id)->exists(), 403);
        }
    }

    private function isActive(Request $request): bool
    {
        return $request->user() !== null && strtolower(trim((string) $request->user()->status)) === 'active';
    }

    private function assertOwnership(PaymentRequest $rfp, PaymentRequestItem $item, ?VehicleRegistrationDocument $document = null): void
    {
        abort_unless((int) $item->payment_request_id === (int) $rfp->id, 404);
        abort_if($document && (int) $document->payment_request_item_id !== (int) $item->id, 404);
    }

    private function mutate(PaymentRequest $rfp, Closure $action, string $message, ?Closure $details = null): Response
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            if (request()->expectsJson()) {
                throw $exception;
            }
            throw $exception->redirectTo(route('rfp.show', $rfp));
        }

        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                ...($details ? $details() : []),
            ]);
        }

        return redirect()->route('rfp.show', $rfp)->with('success', $message);
    }
}
