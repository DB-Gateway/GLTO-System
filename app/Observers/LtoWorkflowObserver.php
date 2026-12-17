<?php

namespace App\Observers;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\DealerReceiptWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\ProcessingNotifications;
use App\Services\RfpRates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Throwable;

class LtoWorkflowObserver
{
    public function __construct(private readonly ProcessingNotifications $notifications) {}

    public function created(Model $subject): void
    {
        if ($subject instanceof PaymentRequest || $subject instanceof AreaTransferRequest || $subject instanceof CustomerTransmittal) {
            $this->publishAfterCommit($subject, ['status' => $subject->status]);
        }
    }

    public function updated(Model $subject): void
    {
        $fields = match ($subject::class) {
            PaymentRequest::class => ['status', 'short_payment_decision', 'from_region', 'transfer_status'],
            AreaTransferRequest::class => ['status', 'assigned_to'],
            CustomerTransmittal::class => ['status', 'transmitted_at', 'path'],
            LtoRecord::class => [
                'dealer_receipt_completed_at',
                'dealer_receipt_saved_at',
                'dealer_received_plate_at',
                'has_physical_plate',
                'has_original_cr',
                'bank_transmittal_completed_at',
                'imported_closed_at',
            ],
        };
        $changes = array_intersect_key($subject->getChanges(), array_flip($fields));
        if ($changes !== []) {
            $this->publishAfterCommit($subject, $changes);
        }
    }

    private function publishAfterCommit(Model $subject, array $changes): void
    {
        $previousStatus = $subject->getRawOriginal('status');
        $actor = Auth::id();

        // The workflow may still be linking vehicles or documents when the model fires its event.
        $subject->getConnection()->afterCommit(function () use ($subject, $changes, $previousStatus, $actor) {
            try {
                $current = $subject->fresh();
                if (! $current || (isset($changes['status']) && $changes['status'] !== $current->status)) {
                    return;
                }

                match ($current::class) {
                    PaymentRequest::class => $this->payment($current, $changes, $previousStatus, $actor),
                    AreaTransferRequest::class => $this->transfer($current, $changes, $actor),
                    CustomerTransmittal::class => $this->transmittal($current, $actor),
                    LtoRecord::class => $this->vehicle($current, $changes, $actor),
                };
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function payment(PaymentRequest $request, array $changes, ?string $previousStatus, ?int $actor): void
    {
        $area = RfpRates::canonicalArea((string) $request->from_region);
        $reference = $request->request_series_code ?: $request->rfp_number;
        $short = $request->request_type === LtoRequestWorkflow::SHORT_PAYMENT;
        $label = $short ? 'RFP Short Payment' : 'RFP Registration';
        $processor = fn (User $user) => $user->canAccessArea($area) && $user->can('finish-lto-requests');
        $approver = fn (User $user) => ($user->isITAdmin() || $user->canAccessArea($area))
            && $user->can('approve-payment-requests');
        $payer = fn (User $user) => ($user->isITAdmin() || $user->canAccessArea($area))
            && $request->canBeMarkedPaidBy($user);
        $registrationViewer = fn (User $user) => $processor($user) || $user->isDealerPortalViewer();

        if (array_intersect_key($changes, array_flip(['status', 'from_region', 'transfer_status']))) {
            $this->notifications->retireReminders($request, match ($changes['status'] ?? null) {
                PaymentRequest::STATUS_FOR_APPROVAL => [],
                'Approved' => ['new_request'],
                default => ['new_request', 'rfp_approved'],
            });
        }
        $status = $changes['status'] ?? null;
        $notice = match ($status) {
            PaymentRequest::STATUS_FOR_APPROVAL => ['new_request', "{$label} awaiting approval", 'is ready for approval', $approver],
            'Approved' => ['rfp_approved', "{$label} approved", $short ? 'has an RFP Short Payment' : 'is ready for payment', $short ? $processor : $payer],
            'Paid' => $short
                ? ['stage_completed', 'RFP Short Payment requested', 'has an RFP Short Payment', $processor]
                : ['rfp_paid', 'Payment recorded', 'has been paid. Registration can continue', $processor],
            'To be verified' => ['registration_review', 'Registration documents ready for review', 'has documents ready to verify', $processor],
            'Registered', 'Closed', 'Completed' => $short ? null
                : ['request_completed', 'Registration completed', 'has been registered', $registrationViewer],
            'Finished' => in_array($previousStatus, ['Registered', 'Completed', 'Closed'], true) ? null
                : ['request_completed', 'Registration completed', 'has been finalized', $registrationViewer],
            'Rejected', 'Cancelled' => ['rfp_rejected', $label.' '.strtolower($status), 'was '.strtolower($status), $processor],
            'Processing' => in_array($previousStatus, ['Registered', 'Completed', 'Closed', 'Finished'], true)
                ? ['registration_review', 'Registration reopened', 'has returned to processing', $registrationViewer] : null,
            default => array_key_exists('short_payment_decision', $changes)
                ? ['short_payment_decision', 'Short payment decision updated',
                    match ($request->short_payment_decision) {
                        'allowed' => 'allows additional short payments',
                        'none' => 'has no further short payments planned',
                        default => 'has a reopened short payment decision',
                    }, $processor]
                : null,
        };
        if ($notice) {
            [$kind, $title, $message, $audience] = $notice;
            $this->notifications->send($request, $kind, $title, "{$reference} {$message}.", $area, $audience, $actor);
        }
    }

    private function transfer(AreaTransferRequest $transfer, array $changes, ?int $actor): void
    {
        $from = RfpRates::canonicalArea($transfer->from_area);
        $to = RfpRates::canonicalArea($transfer->to_area);
        $reference = $transfer->request_series_code ?: 'Transfer #'.$transfer->id;
        $message = "{$reference} from {$from} to {$to}";
        $origin = fn (User $user) => $user->canAccessArea($from) && $user->can('request-area-transfers')
            && ($user->isLTOSupervisor() || (int) $transfer->requested_by === $user->id || (int) $transfer->vehicle?->created_by === $user->id);
        $destination = fn (User $user) => $user->canAccessArea($to) && $user->can('transfer-area-requests');

        if (array_key_exists('status', $changes) || array_key_exists('assigned_to', $changes)) {
            $this->notifications->retireReminders($transfer, $transfer->isAwaitingApproval() ? [] : ['transfer_review']);
        }
        switch ($changes['status'] ?? null) {
            case AreaTransferRequest::STATUS_AWAITING_APPROVAL:
                $this->notifications->send($transfer, 'transfer_review', 'Incoming area transfer', "{$message} needs a decision.", $to,
                    fn (User $user) => $transfer->canBeDecidedBy($user), $actor);
                break;
            case AreaTransferRequest::STATUS_ACCEPTED:
                $this->notifications->send($transfer, 'transfer_accepted', 'Area transfer accepted', "{$message} was accepted.", $from, $origin, $actor);
                if (! $transfer->assigned_to) {
                    $this->notifications->send($transfer, 'transfer_accepted', 'Area transfer ready to assign', "{$message} needs an assigned processor.", $to,
                        fn (User $user) => $transfer->canBeAssignedBy($user), $actor);
                }
                break;
            case AreaTransferRequest::STATUS_REJECTED:
                $this->notifications->send($transfer, 'transfer_rejected', 'Area transfer rejected', "{$message} was rejected.", $from, $origin, $actor);
                break;
            case AreaTransferRequest::STATUS_CANCELLED:
                $this->notifications->send($transfer, 'transfer_cancelled', 'Area transfer cancelled', "{$message} was cancelled.", $from, $origin, $actor);
                break;
        }

        if ((($changes['status'] ?? null) === AreaTransferRequest::STATUS_ACCEPTED || array_key_exists('assigned_to', $changes))
            && $transfer->isAccepted() && $transfer->assigned_to) {
            $this->notifications->send($transfer, 'transfer_assigned', 'Area transfer assigned to you', "{$message} is ready for you to process.", $to,
                fn (User $user) => $user->id === $transfer->assigned_to && $user->canAccessArea($to)
                    && $user->can('manage-vehicle-records'), $actor);
        }
    }

    private function transmittal(CustomerTransmittal $transmittal, ?int $actor): void
    {
        $transmitted = $transmittal->isTransmitted();
        if (! $transmitted && $transmittal->status !== 'Pending') {
            return;
        }
        $this->notifications->retireReminders($transmittal, [$transmitted ? 'transmittal_pending' : 'transmitted']);
        $reference = $transmittal->reference();
        $records = $transmittal->linkedRecordsQuery()->get();
        if (! $transmitted) {
            $this->notifications->retireRemindersMany(
                LtoRecord::class,
                $records->modelKeys(),
                ['dealer_receipt_ready']
            );
        }

        $eligibleDealerReceiptIds = [];
        if ($transmitted && ! $transmittal->isOriginalCr() && ! $transmittal->isTransferred()) {
            $candidateIds = $records
                ->filter(fn (LtoRecord $vehicle) => match (true) {
                    $transmittal->isMixedFollowUp() => ! $vehicle->transmittalReceiptConfirmed($transmittal),
                    $transmittal->isPhysicalPlate() => $vehicle->dealer_received_plate_at === null,
                    default => ! $vehicle->dealerReceiptSaved(),
                })
                ->modelKeys();
            if ($candidateIds !== []) {
                $eligibleDealerReceiptIds = array_flip(
                    app(DealerReceiptWorkflow::class)
                        ->eligibleUnits(LtoRecord::query()->whereKey($candidateIds))
                        ->pluck('lto_records.id')
                        ->all()
                );
            }
        }

        if ($transmittal->isTransferred()) {
            if ($transmitted) {
                $toArea = RfpRates::canonicalArea((string) ($transmittal->document_plan['to_area'] ?? ''));
                $fromArea = RfpRates::canonicalArea((string) ($transmittal->document_plan['from_area'] ?? ''));
                if ($toArea !== '') {
                    $this->notifications->send(
                        $transmittal,
                        'transfer_returned',
                        'Returned transfer ready in Area Transfers',
                        "{$reference} from {$fromArea} LTO is ready to Transmit in Area Transfers.",
                        $toArea,
                        fn (User $user) => $user->canAccessArea($toArea) && $user->can('view-area-transfers'),
                        $actor
                    );
                }
            }

            return;
        }

        $originArea = $transmittal->document_plan['origin_area'] ?? null;
        foreach ($records->groupBy(fn (LtoRecord $record) => $originArea ?? RfpRates::canonicalArea((string) $record->region)) as $area => $vehicles) {
            $isCncTransmittal = $transmittal->isCncDestination();
            $this->notifications->send($transmittal, $transmitted ? 'transmitted' : 'transmittal_pending',
                $transmitted ? 'Signed transmittal uploaded' : 'Transmittal awaiting signed copy',
                $transmitted ? "{$reference} has a signed transmittal on file." : "{$reference} needs a signed copy.",
                $area, fn (User $user) => ($user->canAccessArea($area) && $user->can('finish-lto-requests'))
                    || ($transmitted && $isCncTransmittal && $user->isCNC() && in_array($area, $user->cncAreas(), true))
                    || ($transmitted && ! $isCncTransmittal && ($user->isCentralAdmin() || $user->isGM())), $actor);

            if ($eligibleDealerReceiptIds !== []) {
                $readyVehicles = $vehicles->filter(fn (LtoRecord $vehicle) => isset($eligibleDealerReceiptIds[$vehicle->id]))->values();
                if ($readyVehicles->isNotEmpty()) {
                    $isPhysicalPlate = $transmittal->isPhysicalPlate();
                    $this->notifications->sendToVehicles(
                        $readyVehicles,
                        'dealer_receipt_ready',
                        fn () => $isPhysicalPlate ? 'Physical plate ready for receiving' : 'Customer receiving ready',
                        fn (LtoRecord $vehicle) => $isPhysicalPlate
                            ? "Confirm physical plate receipt for CS #{$vehicle->cs_no}."
                            : "Confirm receiving for CS #{$vehicle->cs_no}.",
                        $area,
                        fn (User $user) => $user->can('upload-dealer-receipt-documents'),
                        $actor
                    );
                }
            }
        }
    }

    private function vehicle(LtoRecord $vehicle, array $changes, ?int $actor): void
    {
        $area = RfpRates::canonicalArea((string) $vehicle->region);
        $reference = 'CS #'.$vehicle->cs_no;
        $processor = fn (User $user) => $user->canAccessArea($area) && $user->can('finish-lto-requests');
        if (array_key_exists('dealer_receipt_completed_at', $changes)
            || array_key_exists('dealer_receipt_saved_at', $changes)
            || array_key_exists('dealer_received_plate_at', $changes)) {
            $complete = $vehicle->dealer_receipt_completed_at !== null;
            $saved = $vehicle->dealerReceiptSaved() || $vehicle->dealer_received_plate_at !== null;
            if ($saved || $complete) {
                $this->notifications->retireReminders($vehicle, ['dealer_receipt_ready']);
            }
            $this->notifications->send($vehicle, 'dealer_receipt_changed',
                $complete ? 'Customer receiving completed' : ($saved ? 'Customer receiving updated' : 'Customer receiving reopened'),
                $complete ? "{$reference} is complete." : "{$reference} has a customer receiving update.", $area,
                fn (User $user) => $processor($user) || $user->isDealerPortalViewer(), $actor);

            return;
        }

        if (array_key_exists('bank_transmittal_completed_at', $changes)) {
            $confirmed = $vehicle->bank_transmittal_completed_at !== null;
            $this->notifications->send($vehicle, 'bank_transmittal_changed',
                $confirmed ? 'Bank/Company transmittal confirmed by CNC' : 'Bank/Company transmittal confirmation undone',
                $confirmed
                    ? "{$reference} bank/company transmittal was confirmed by CNC."
                    : "{$reference} bank/company transmittal confirmation was undone.",
                $area, $processor, $actor);

            return;
        }

        if (array_key_exists('has_original_cr', $changes) && (bool) $vehicle->has_original_cr && (float) ($vehicle->outstanding_balance ?? 0) > 0) {
            $this->notifications->send($vehicle, 'original_cr_confirmed', 'Original CR copy confirmed',
                "{$reference} Original CR copy is confirmed and ready for CNC transmittal.",
                $area, fn (User $user) => $user->isCNC() && in_array($area, $user->cncAreas(), true), $actor);
        }

        if (app(CustomerTransmittalWorkflow::class)->eligible($vehicle)) {
            $this->notifications->send($vehicle, 'pending_transit', 'Vehicle ready for transmittal',
                "{$reference} has its registration documents and physical plate.", $area, $processor, $actor);
        }
    }
}
