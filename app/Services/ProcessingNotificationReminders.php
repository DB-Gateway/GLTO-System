<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoNotification;
use App\Models\PaymentRequest;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessingNotificationReminders
{
    private const WAIT_DAYS = 4;

    public function __construct(private readonly ProcessingNotifications $notifications) {}

    public function run(): void
    {
        if (! Cache::add('glps:notification-reminders', true, now()->addMinute())) {
            return;
        }

        try {
            $today = today('Asia/Manila');
            LtoNotification::query()->whereNull('read_at')->whereIn('kind', ['upcoming', 'ageing'])
                ->where('created_at', '<', $today->copy()->utc())->update(['read_at' => now()]);

            $this->scan(PaymentRequest::query()->whereIn('status', [
                PaymentRequest::STATUS_FOR_APPROVAL, 'Approved', 'Paid', 'Released', 'Processing', 'To be verified',
            ]), $today, $this->payment(...));
            $this->scan(AreaTransferRequest::query()->where(fn (Builder $query) => $query
                ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                ->orWhere(fn (Builder $accepted) => $accepted
                    ->where('status', AreaTransferRequest::STATUS_ACCEPTED)->whereNull('assigned_to'))),
                $today, $this->transfer(...));
            $this->scan(CustomerTransmittal::query()->where('status', 'Pending'), $today, $this->transmittal(...));
        } catch (Throwable $exception) {
            Cache::forget('glps:notification-reminders');
            throw $exception;
        }
    }

    private function scan(Builder $query, Carbon $today, Closure $remind): void
    {
        $query->where('created_at', '<', $today->copy()->subDays(self::WAIT_DAYS - 2)->utc())
            ->select('id')->chunkById(100, function ($subjects) use ($query, $today, $remind) {
                foreach ($subjects as $subject) {
                    $subject->getConnection()->transaction(function () use ($query, $subject, $today, $remind) {
                        $current = (clone $query)->select('*')->lockForUpdate()->find($subject->id);
                        if ($current) {
                            $remind($current, $today);
                        }
                    }, 3);
                }
            });
    }

    private function payment(PaymentRequest $request, Carbon $today): void
    {
        if ($request->isAwaitingTransfer()) {
            return;
        }

        $area = RfpRates::canonicalArea((string) $request->from_region);
        $processor = fn (User $user) => $user->assignedArea() === $area;
        $approval = fn (User $user) => ($user->isITAdmin() || $processor($user)) && $user->can('approve-payment-requests');
        $payment = fn (User $user) => ($user->isITAdmin() || $processor($user)) && $request->canBeMarkedPaidBy($user);
        $reference = $request->request_series_code ?: $request->rfp_number;
        $shortPayment = $request->request_type === LtoRequestWorkflow::SHORT_PAYMENT;
        $step = match ($request->status) {
            PaymentRequest::STATUS_FOR_APPROVAL => ['Approval', $request->created_at, $approval],
            'Approved' => [$shortPayment ? 'Short payment completion' : 'Payment',
                $request->approved_date ?? $request->updated_at, $payment],
            'To be verified' => $request->allRfpsPaid()
                ? ['Registration review', $request->updated_at,
                    fn (User $user) => $processor($user) && $user->can('review-registration-documents')] : null,
            default => $request->request_type === LtoRequestWorkflow::REGISTRATION && ! $request->hasUnpaidShortPayments()
                ? ['Registration processing', $request->updated_at,
                    fn (User $user) => $processor($user) && $user->can('upload-registration-documents')] : null,
        };
        if ($step) {
            [$title, $started, $recipients] = $step;
            $this->remind($request, $today, $started, $area, $reference, $title, $recipients);
        }
    }

    private function transfer(AreaTransferRequest $transfer, Carbon $today): void
    {
        $awaiting = $transfer->isAwaitingApproval();
        $this->remind($transfer, $today, $awaiting ? $transfer->created_at : ($transfer->responded_at ?? $transfer->updated_at),
            $transfer->to_area, $transfer->request_series_code ?: 'Transfer #'.$transfer->id,
            $awaiting ? 'Transfer decision' : 'Transfer assignment',
            fn (User $user) => $awaiting ? $transfer->canBeDecidedBy($user) : $transfer->canBeAssignedBy($user));
    }

    private function transmittal(CustomerTransmittal $transmittal, Carbon $today): void
    {
        $areas = $transmittal->linkedRecordsQuery()->pluck('region')->map(fn ($area) => RfpRates::canonicalArea((string) $area))->unique();
        foreach ($areas as $area) {
            $this->remind($transmittal, $today, $transmittal->updated_at, $area, $transmittal->reference(),
                'Signed transmittal upload', fn (User $user) => $user->assignedArea() === $area && $user->can('finish-lto-requests'));
        }
    }

    private function remind(
        Model $subject,
        Carbon $today,
        ?Carbon $started,
        string $area,
        string $reference,
        string $stage,
        Closure $recipients,
    ): void {
        if (! $started) {
            return;
        }
        $target = $started->copy()->setTimezone($today->timezone)->startOfDay()->addDays(self::WAIT_DAYS);
        if ($target->gt($today->copy()->addDay())) {
            return;
        }

        $ageing = $target->lt($today);
        $kind = $ageing ? 'ageing' : 'upcoming';
        $title = $stage.($ageing ? ' overdue' : ' reminder');
        $message = $ageing
            ? "{$reference} still needs attention. This step has been open for more than ".self::WAIT_DAYS.' calendar days.'
            : "{$reference} still needs attention. This step reaches ".self::WAIT_DAYS.' calendar days on '.$target->format('M j').'.';
        $this->notifications->send($subject, $kind, $title, $message, $area, $recipients, event: implode(':', [
            $stage, $today->toDateString(), $started->timestamp,
        ]));
    }
}
