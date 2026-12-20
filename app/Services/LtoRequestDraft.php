<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Keep table-entered request details in the staff member's session until submission. */
class LtoRequestDraft
{
    public function __construct(private readonly LtoRequestWorkflow $workflow) {}

    public function composer(Request $request): ?array
    {
        if (! $request->filled('compose_record') && ! $request->filled('compose_type')) {
            return null;
        }
        Gate::authorize('create-payment-requests');
        $data = $request->validate([
            'compose_record' => 'nullable|integer|min:1',
            'compose_type' => ['nullable', Rule::in(['registration', 'short_payment'])],
            'record_ids' => 'nullable|array|min:1|max:1000',
            'record_ids.*' => 'integer|min:1|distinct',
            'composer_resume' => ['nullable', 'string', 'max:80', 'regex:/\A[A-Za-z0-9-]+\z/'],
            'sp_draft' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9-]+\z/'],
        ]);
        $ids = isset($data['compose_record']) ? [$data['compose_record']] : ($data['record_ids'] ?? []);
        $type = ($data['compose_type'] ?? 'registration') === 'short_payment'
            ? LtoRequestWorkflow::SHORT_PAYMENT : LtoRequestWorkflow::REGISTRATION;
        $context = $this->context($request->user(), $ids, $type);
        $context['values'] = $context['defaults'];
        $context['short_payment_draft'] = null;
        if ($type === LtoRequestWorkflow::SHORT_PAYMENT) {
            $spDraft = app(ShortPaymentDraftService::class)->findActiveForRecords(
                $context['records']->modelKeys(),
                $data['sp_draft'] ?? null,
            );
            if ($spDraft) {
                $context['short_payment_draft'] = $spDraft;
                $saved = is_array($spDraft->payload) ? $spDraft->payload : [];
                foreach (array_keys($context['defaults']) as $field) {
                    if ($field === 'request_series_code' && empty($saved['request_series_code_manual'])) {
                        continue;
                    }
                    if (array_key_exists($field, $saved) && is_scalar($saved[$field]) && (string) $saved[$field] !== '') {
                        $context['values'][$field] = (string) $saved[$field];
                    }
                }
                if (! empty($saved['request_series_code_manual'])) {
                    $context['values']['request_series_code_manual'] = true;
                }
                if (! empty($saved['short_payments']) && is_array($saved['short_payments'])) {
                    $context['values']['short_payments'] = $saved['short_payments'];
                }
            }
        }
        foreach (array_keys($context['defaults']) as $field) {
            $value = $request->old($field);
            if (is_scalar($value)) {
                $context['values'][$field] = (string) $value;
            }
        }

        return $context;
    }

    public function context(User $user, array $ids, string $type): array
    {
        if (! in_array($type, [LtoRequestWorkflow::REGISTRATION, LtoRequestWorkflow::SHORT_PAYMENT], true)) {
            throw ValidationException::withMessages(['request_type' => 'Choose registration or short payment.']);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === [] || count($ids) > 1000) {
            throw ValidationException::withMessages(['record_ids' => 'Select at least one vehicle for this request.']);
        }
        $visibleRecords = $type === LtoRequestWorkflow::REGISTRATION
            ? $this->workflow->visibleRecordsForRegistration($user)
            : $this->workflow->visibleRecords($user);
        $records = $visibleRecords->whereKey($ids)->orderBy('id')->get();
        abort_unless($records->count() === count($ids), 404);
        $this->workflow->ensureSameRequestGroup($records);
        if ($this->workflow->eligibleRecords($type, $user)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['record_ids' => $type === LtoRequestWorkflow::SHORT_PAYMENT
                ? 'Short payment requires an existing registration request (or closed import) and no active short-payment request.'
                : 'One or more vehicles are no longer available for a registration request.']);
        }
        $record = $records->first();
        $region = RfpRates::canonicalArea((string) $record->region);
        $brand = strtoupper(trim($record->brand));
        $branch = $records->pluck('branch')
            ->map(fn ($b) => trim((string) $b))
            ->filter()
            ->unique(fn ($b) => mb_strtoupper($b))
            ->implode(', ');
        $areaRates = RfpRates::all();
        if (! isset($areaRates[$region])) {
            throw ValidationException::withMessages(['from_region' => 'The selected vehicle has no configured area.']);
        }
        $sourceRfp = null;
        if ($type === LtoRequestWorkflow::SHORT_PAYMENT) {
            $records->load(['paymentRequestItems.registrationDocuments', 'paymentRequestItems.paymentRequest']);
            $sources = $records->map(fn ($unit) => $unit->registrationItem()?->paymentRequest)->filter()->unique('id');
            if ($sources->count() === 1) {
                $candidate = $sources->first();
                if ($candidate->canCreateShortPayment() && $this->workflow->visibleRequests($user)->whereKey($candidate->id)->exists()) {
                    $sourceRfp = $candidate;
                }
            }
        }
        $fromArea = $user->canAccessArea($region) ? $region : ($user->assignedArea() ?? $region);
        $processors = RfpRates::composerPayeesForArea($fromArea, $brand);
        $defaultPayee = RfpRates::ltoPayeeFor($fromArea, $brand, $record->model);
        $regionRate = $areaRates[$region] ?? [];
        $defaultConvenienceFee = number_format((float) ($regionRate['convenience_fee'] ?? 60.00), 2, '.', '');
        $defaults = [
            'requested_date' => '',
            'request_series_code' => RfpSeries::code($brand, $region),
            'to_department' => 'Finance Department',
            'from_department' => 'LTO '.$fromArea.' Department',
            'check_pay_to' => $type === LtoRequestWorkflow::REGISTRATION
                ? ''
                : (in_array($defaultPayee, $processors, true) ? $defaultPayee : ($processors[0] ?? '')),
            'liaison_officer_other' => '',
            'convenience_fee' => $defaultConvenienceFee,
        ];

        $modelErrorByRecord = $type === LtoRequestWorkflow::REGISTRATION
            ? app(RegistrationFeeValidation::class)->errorsByRecord($records)
            : [];

        return [
            'record' => $record, 'records' => $records, 'type' => $type,
            'branch' => $branch, 'region' => $region, 'brand' => $brand,
            'source_rfp' => $sourceRfp, 'regions' => array_keys($areaRates), 'processors' => $processors,
            'suggested_series_code' => $defaults['request_series_code'], 'defaults' => $defaults,
            'model_errors' => array_values($modelErrorByRecord),
            'model_error_by_record' => $modelErrorByRecord,
        ];
    }

    public function stage(Request $request, array $values): string
    {
        $drafts = array_filter($request->session()->get('lto_request_drafts', []), fn ($draft) => ($draft['expires_at'] ?? 0) > now()->timestamp);
        $token = (string) Str::uuid();
        $drafts[$token] = ['user_id' => $request->user()->id, 'expires_at' => now()->addMinutes(30)->timestamp, 'values' => $values];
        $request->session()->put('lto_request_drafts', array_slice($drafts, -10, null, true));

        return $token;
    }

    public function get(Request $request, string $token): array
    {
        $draft = $request->session()->get('lto_request_drafts.'.$token);
        if (! is_array($draft) || ($draft['user_id'] ?? null) !== $request->user()->id
            || ($draft['expires_at'] ?? 0) <= now()->timestamp) {
            throw ValidationException::withMessages(['draft_token' => 'This request preview has expired or is unavailable. Enter the request details from the LTO table again.']);
        }

        return $draft['values'];
    }

    public function forget(Request $request, string $token): void
    {
        $request->session()->forget('lto_request_drafts.'.$token);
    }
}
