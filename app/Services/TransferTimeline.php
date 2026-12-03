<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class TransferTimeline
{
    /** All attempts remain visible when a vehicle is later included in an RFP. */
    public function forTarget(LtoRecord|PaymentRequest $target): array
    {
        $relations = ['requestedBy', 'respondedBy', 'documents', 'vehicle'];
        $target->loadMissing(array_map(fn ($relation) => 'transferRequests.'.$relation, $relations));
        $transfers = collect($target->transferRequests);

        if ($target instanceof PaymentRequest) {
            $target->loadMissing('items.record');
            foreach ($target->items->pluck('record')->filter()->unique('id') as $record) {
                $record->loadMissing(array_map(fn ($relation) => 'transferRequests.'.$relation, $relations));
                $transfers = $transfers->concat($record->transferRequests);
            }
        } else {
            $target->loadMissing('paymentRequests');
            foreach ($target->paymentRequests as $request) {
                $request->loadMissing(array_map(fn ($relation) => 'transferRequests.'.$relation, $relations));
                $transfers = $transfers->concat($request->transferRequests);
            }
        }

        return $this->steps($transfers);
    }

    /** Keep initiation, area review, and decision, continuing their numbers on each retry. */
    public function steps(iterable $transfers): array
    {
        $attempts = collect($transfers)->filter(fn ($transfer) => $transfer instanceof AreaTransferRequest)
            ->unique('id')->sortBy('id')->values();
        $lastByTarget = $attempts->groupBy(fn ($transfer) => $transfer->lto_record_id
            ? 'vehicle-'.$transfer->lto_record_id : 'request-'.$transfer->payment_request_id)
            ->map(fn (Collection $group) => $group->last()->id);
        $steps = [];

        foreach ($attempts as $index => $transfer) {
            $transfer->loadMissing('requestedBy', 'respondedBy', 'documents', 'vehicle');
            $targetKey = $transfer->lto_record_id ? 'vehicle-'.$transfer->lto_record_id : 'request-'.$transfer->payment_request_id;
            $isLatest = (int) $lastByTarget->get($targetKey) === (int) $transfer->id;
            $cancellation = collect($transfer->undo_history ?? [])->last(fn ($event) => ($event['action'] ?? null) === 'cancel_rejected'
                && empty($event['undone_at']));
            $rejected = $transfer->isRejected() || $cancellation !== null;
            $ongoing = $isLatest && ($transfer->isAwaitingApproval() || $transfer->isRejected());
            $previous = $attempts->take($index)->last(fn ($attempt) => $attempt->lto_record_id === $transfer->lto_record_id
                && $attempt->payment_request_id === $transfer->payment_request_id);
            $retry = $previous?->isRejected() ?? false;
            $route = $transfer->from_area.' → '.$transfer->to_area;
            $outcome = $rejected ? 'Rejected' : ($transfer->isAccepted() ? 'Approved' : ($transfer->isCancelled() ? 'Cancelled' : 'Awaiting approval'));
            $reviewed = $rejected || $transfer->isAccepted() || (! $transfer->isCancelled() && $transfer->responded_at !== null);
            $reviewSkipped = $transfer->isCancelled() && ! $reviewed;
            $decisionTime = $reviewed || $transfer->isCancelled()
                ? ($transfer->responded_at ?? $transfer->updated_at) : null;
            $context = [
                'transfer_id' => $transfer->id,
                'url' => route('transfers.show', $transfer).($rejected ? '#transfer-reason' : ''),
                'route' => $route,
                'outcome' => $outcome,
                'requested_at' => $this->displayTime($transfer->created_at),
                'reviewed_at' => $this->displayTime($transfer->responded_at),
                'remarks' => $transfer->transfer_notes,
                'reason' => $transfer->response_notes,
                'documents' => $transfer->documents->map(fn ($document) => [
                    'name' => $document->original_name,
                    'mime_type' => $document->mime_type,
                    'is_image' => in_array(strtolower($document->mime_type), ['image/jpeg', 'image/png'], true),
                    'size' => number_format($document->size / 1024, 1).' KB',
                    'url' => route('transfers.documents.download', [$transfer, $document]),
                    'preview_url' => route('transfers.documents.preview', [$transfer, $document]),
                    'preview_supported' => in_array(strtolower($document->mime_type), ['application/pdf', 'image/jpeg', 'image/png'], true),
                ])->all(),
            ];
            $base = [
                'is_transfer' => true,
                'section' => 'transfer',
                'transfer_id' => $transfer->id,
                'transfer_outcome' => $outcome,
                'meta' => ['From Area' => $transfer->from_area, 'To Area' => $transfer->to_area, 'Status' => $outcome],
                'short_payments' => [],
                'show_undo' => false,
            ];
            $initiationTitle = $retry ? 'Resubmitted' : 'Initiated';
            $steps[] = array_merge($base, [
                'step_number' => count($steps) + 1,
                'title' => ($retry ? 'Transfer resubmitted: ' : 'Transfer initiated: ').$route,
                'transfer_phase_title' => $initiationTitle,
                'transfer_phase' => 'initiation',
                'status' => 'completed',
                'event_at' => $transfer->created_at?->toIso8601String(),
                'date_time' => $this->displayTime($transfer->created_at),
                'actor' => $transfer->requestedBy?->name ?: 'LTO Staff',
                'role_label' => $initiationTitle.' by source area',
                'details' => $transfer->transfer_notes,
                'transfer_context' => array_merge($context, ['outcome' => $initiationTitle, 'reviewed_at' => null, 'reason' => null]),
            ]);
            $steps[] = array_merge($base, [
                'step_number' => count($steps) + 1,
                'title' => 'Area review: '.$route,
                'transfer_phase_title' => 'Area review',
                'transfer_phase' => 'review',
                'status' => $reviewed || $reviewSkipped || ! $isLatest ? 'completed' : 'current',
                'event_at' => ($decisionTime ?? $transfer->created_at)?->toIso8601String(),
                'date_time' => $reviewed ? $this->displayTime($decisionTime) : null,
                'actor' => $reviewSkipped ? 'Not reviewed' : ($transfer->respondedBy?->name ?: 'Awaiting '.$transfer->to_area),
                'role_label' => $reviewSkipped ? 'Review skipped' : ($reviewed ? 'Reviewed by receiving area' : 'Awaiting Receiving Region Acceptance'),
                'details' => $route,
            ]);
            $decisionTitle = $rejected ? 'Rejected' : ($transfer->isAccepted() ? 'Accepted' : ($transfer->isCancelled() ? 'Cancelled' : 'Awaiting decision'));
            $steps[] = array_merge($base, [
                'step_number' => count($steps) + 1,
                'title' => 'Transfer '.strtolower($decisionTitle).': '.$route,
                'transfer_phase_title' => $decisionTitle,
                'transfer_phase' => 'decision',
                'status' => $ongoing ? ($rejected ? 'current' : 'pending') : 'completed',
                'transfer_rejected' => $rejected,
                'event_at' => ($decisionTime ?? $transfer->created_at)?->toIso8601String(),
                'date_time' => $this->displayTime($decisionTime),
                'actor' => $transfer->respondedBy?->name ?: 'Awaiting '.$transfer->to_area,
                'role_label' => $ongoing
                    ? ($rejected ? 'Awaiting correction or cancellation' : 'Awaiting decision')
                    : 'Transfer '.$outcome,
                'details' => $ongoing && $rejected
                    ? 'This transfer is still ongoing. Fix and continue the transfer or cancel it before submitting an RFP.'
                    : ($ongoing ? 'Awaiting acceptance by '.$transfer->to_area.'.' : 'Transfer '.$outcome.'.'),
                'transfer_context' => array_merge($context, ['requested_at' => null, 'remarks' => null, 'documents' => []]),
                'show_undo' => $cancellation === null,
            ]);

            if ($cancellation !== null) {
                $cancelledAt = isset($cancellation['cancelled_at']) ? Carbon::parse($cancellation['cancelled_at']) : $transfer->updated_at;
                $steps[] = [
                    'step_number' => count($steps) + 1,
                    'title' => 'Area Transfer Cancelled: '.$route,
                    'transfer_phase_title' => 'Cancelled',
                    'transfer_phase' => 'cancellation',
                    'status' => 'completed',
                    'is_transfer' => true,
                    'section' => 'transfer',
                    'transfer_id' => $transfer->id,
                    'transfer_outcome' => 'Cancelled',
                    'event_at' => $cancelledAt?->toIso8601String(),
                    'date_time' => $this->displayTime($cancelledAt),
                    'actor' => $cancellation['cancelled_by_name'] ?? 'LTO Staff',
                    'role_label' => 'Cancelled by source area',
                    'details' => $cancellation['reason'] ?? 'Cancelled by requester.',
                    'transfer_context' => ['outcome' => 'Cancelled', 'remarks' => $cancellation['reason'] ?? null,
                        'url' => route('transfers.show', $transfer), 'documents' => []],
                    'short_payments' => [],
                    'show_undo' => true,
                ];
            }
        }

        return $steps;
    }

    private function displayTime(?\DateTimeInterface $time): ?string
    {
        return $time ? Carbon::instance($time)->timezone('Asia/Manila')->format('M d, Y · g:i A') : null;
    }
}
