<?php

namespace App\Http\Controllers;

use App\Models\LtoRecord;
use App\Models\AreaTransferRequest;
use App\Models\LtoReferenceOption;
use App\Models\PaymentRequest;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use App\Rules\UppercaseCustomerName;
use App\Services\EmergencyUploadBackup;
use App\Services\ExcelTheme;
use App\Services\LtoRequestDraft;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Services\RequestTimelineService;
use App\Services\RfpPdf;
use App\Services\RfpRates;
use App\Services\RfpSeries;
use App\Services\RegistrationFeeValidation;
use App\Services\ShortPaymentDraftService;
use App\Services\UserActivityLogger;
use App\Support\ExportFilename;
use App\Support\NavigationContext;
use App\Support\UnifiedShowUrl;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PaymentRequestController extends Controller
{
    private const TYPES = ['LTO Registration Fees', 'LTO Fees - Short Payment'];

    private const UNIT_FIELDS = ['brand', 'branch', 'customer', 'cs_no', 'engine_no', 'chassis_no', 'model', 'plate_assignment', 'plate_ending_request', 'plate_request_type', 'plate_request_value', 'mv_file_no', 'address'];

    private const YANA_SNAPSHOT_FIELDS = ['bu', 'site', 'release_date', 'color', 'financing_company', 'business_unit', 'outstanding_balance', 'transmittal_type'];

    public function __construct(
        private readonly LtoRequestWorkflow $workflow,
        private readonly RequestTimelineService $timelineService,
    ) {}

    public function timeline(Request $request)
    {
        $request->validate([
            'timeline_area' => 'nullable|string|max:80',
            'timeline_status' => 'nullable|string|max:50',
            'timeline_search' => 'nullable|string|max:255',
            'selected_rfp' => 'nullable|integer',
        ]);

        $timelineRequests = $this->timelineService->getTimelineRequests(
            user: $request->user(),
            areaFilter: $request->input('timeline_area'),
            statusFilter: $request->input('timeline_status'),
            search: $request->input('timeline_search'),
        );
        $userTimelineArea = $this->timelineService->getUserArea($request->user());
        $isAreaLocked = $this->timelineService->isAreaLocked($request->user());
        $timelineAreas = \App\Support\VehicleBranches::filterOptionsFor($request->user())['regions'];
        $selectedRfpId = (int) $request->input('selected_rfp', $timelineRequests->first()?->id ?? 0);
        $adminStateTokens = $request->user()->can('administer-processing-records')
            ? app(\App\Services\AdminRecordMaintenance::class)->stateTokensFor(
                $timelineRequests->whereInstanceOf(PaymentRequest::class)
            )
            : [];

        return view('rfp.timeline', compact(
            'timelineRequests', 'userTimelineArea', 'isAreaLocked', 'timelineAreas', 'selectedRfpId', 'adminStateTokens'
        ));
    }

    public function queue(Request $request)
    {
        $filters = $request->except('tab', 'status');
        if (($filters['scope'] ?? null) === 'requests') {
            unset($filters['scope']);
        }
        if (! $request->filled('rfp_status') && $request->filled('status')) {
            $filters['rfp_status'] = $request->input('status');
        }

        return redirect()->route('lto.index', $filters);
    }

    public function index(Request $request)
    {
        if ($request->input('tab') === 'timeline') {
            return redirect()->route('rfp.timeline', $request->except('tab'));
        }
        if (in_array($request->input('tab'), ['queue', 'requests'], true)) {
            return $this->queue($request);
        }

        $filters = $request->except('tab', 'status');
        if (($filters['scope'] ?? null) === 'requests') {
            unset($filters['scope']);
        }
        if (! $request->filled('rfp_status') && $request->filled('status')) {
            $filters['rfp_status'] = $request->input('status');
        }

        return redirect()->route('lto.index', $filters);
    }

    public function create(Request $request)
    {
        $this->sanitizeOldInput($request);
        $request->validate(['draft' => 'nullable|string|uuid']);
        $requestDraft = [];
        $draftToken = $request->input('draft') ?: $request->old('draft_token');
        if ($draftToken) {
            try {
                $requestDraft = app(LtoRequestDraft::class)->get($request, (string) $draftToken);
                $context = app(LtoRequestDraft::class)->context($request->user(), $requestDraft['record_ids'], $requestDraft['request_type']);
                $requestDraft['branch'] = $context['branch'];
                $request->merge([
                    ...$requestDraft,
                    'type' => $requestDraft['request_type'],
                    'region' => $context['region'],
                    'brand' => $context['brand'],
                    'source_rfp' => $context['source_rfp']?->id,
                    'draft' => $draftToken,
                ]);
            } catch (ValidationException $exception) {
                return redirect()->route('lto.index')->withErrors($exception->errors());
            }
        }
        $request->validate([
            'type' => ['nullable', 'string', Rule::in(self::TYPES)],
            'brand' => 'nullable|string|max:80',
            'region' => 'nullable|string|max:80',
            'record_ids' => 'nullable|array|max:1000',
            'record_ids.*' => 'integer',
            'source_rfp' => 'nullable|integer',
        ]);
        $sourceRfp = null;
        $sourceRecordIds = collect();
        if ($request->filled('source_rfp')) {
            $sourceRfp = PaymentRequest::query()->with(['items.registrationDocuments', 'items.registrationVerifiedBy', 'items.record'])->whereKey((int) $request->input('source_rfp'))->first();
            if ($sourceRfp) {
                $this->ensureRfpVisible($sourceRfp, $request->user());
                if (! $sourceRfp->canCreateShortPayment()) {
                    $msg = 'Short payments cannot be requested for a cancelled or rejected registration request, or while its transfer is awaiting approval.';

                    return redirect(UnifiedShowUrl::forRfp($sourceRfp, user: $request->user()))
                        ->with('error', $msg);
                }
                $sourceRecordIds = LtoRecord::query()->withoutPendingTransfer()
                    ->whereKey($sourceRfp->items->pluck('lto_record_id')->filter()->all())
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->flip();
            }
        }
        $user = $request->user();
        $areaRates = RfpRates::all();
        $accessibleAreas = $user->usesAreaCheckboxes() ? $user->accessibleAreas() : array_keys($areaRates);
        $assignedArea = ($user->isLTOStaff() || $user->isLTOSupervisor()) && count($accessibleAreas) === 1 ? $accessibleAreas[0] : null;
        $regions = array_values(array_intersect(array_keys($areaRates), $accessibleAreas));

        $requestType = old('request_type', $request->input('type', self::TYPES[0]));
        $processingChannel = old('processing_channel', $request->input('processing_channel')) === 'Rehistro PH' ? 'Rehistro PH' : 'Gateway Liason';
        $feePayee = old('check_pay_to', $request->input('check_pay_to'));
        $prelimRegion = RfpRates::canonicalArea((string) old('from_region', $request->input('region', $assignedArea ?: ($regions[0] ?? 'NCR'))));
        $prelimBrand = strtoupper(trim((string) old('brand', $request->input('brand', ''))));
        $isRehistroPayee = is_string($feePayee) && RfpRates::isThirdPartyPayee($feePayee, array_key_exists($prelimRegion, $areaRates) ? $prelimRegion : '', $prelimBrand ?: null);
        $usesRequestConvenienceFee = $isRehistroPayee
            && ($request->has('convenience_fee') || $request->session()->hasOldInput('convenience_fee'));
        if (! in_array($requestType, self::TYPES, true)) {
            $requestType = self::TYPES[0];
        }
        $hasOldSelection = $request->session()->hasOldInput('record_ids');
        $requestedRecordIds = collect((array) old('record_ids', $request->input('record_ids', [])))
            ->filter(fn ($id) => is_scalar($id) && preg_match('/^\d+$/', (string) $id) && (int) $id > 0)
            ->map(fn ($id) => (string) (int) $id)->unique()->values();
        $selectionVisibility = $requestType === self::TYPES[0]
            ? $this->workflow->visibleRecordsForRegistration($request->user())
            : $this->workflow->visibleRecords($request->user());
        $selectedRecords = $requestedRecordIds->isNotEmpty()
            ? $selectionVisibility->whereKey($requestedRecordIds->all())->get()
            : collect();
        $this->workflow->annotate($selectedRecords, $requestType, $request->user());
        if ($sourceRfp && $requestType === self::TYPES[1]) {
            foreach ($selectedRecords as $record) {
                if ($sourceRecordIds->has((int) $record->id)) {
                    $record->rfp_selectable = true;
                }
            }
        }
        $eligibleSelectedRecords = $selectedRecords->where('rfp_selectable', true);
        if (! $hasOldSelection && $eligibleSelectedRecords->map(fn ($record) => $this->workflow->requestGroupKey($record))->unique()->count() > 1) {
            return redirect()->route('lto.index')->withErrors([
                'record_ids' => 'Select vehicles with the same brand and area for each request. Create a separate request for each group.',
            ])->withInput(['record_ids' => $requestedRecordIds->all()]);
        }
        $selected = $eligibleSelectedRecords->first() ?? $selectedRecords->first();
        $defaultRegion = $assignedArea ?: ($selected?->region && in_array(RfpRates::canonicalArea((string) $selected->region), $regions, true) ? RfpRates::canonicalArea((string) $selected->region) : ($regions[0] ?? 'NCR'));
        $region = $assignedArea ?: RfpRates::canonicalArea((string) old('from_region', $request->input('region', $defaultRegion)));
        if (! isset($areaRates[$region]) || ($regions !== [] && ! in_array($region, $regions, true))) {
            $region = $assignedArea ?: ($regions[0] ?? 'NCR');
        }
        $areaRate = $areaRates[$region] ?? ($areaRates['NCR'] ?? []);
        $defaultAreaConvenienceFee = number_format((float) ($areaRate['convenience_fee'] ?? 60.00), 2, '.', '');
        $defaultAreaServiceFee = number_format((float) ($areaRate['service_fee'] ?? 1399.00), 2, '.', '');
        if ($selected && $isRehistroPayee && $requestType === self::TYPES[0]) {
            $selectedTpSchedule = \App\Services\ThirdPartyFeeSchedule::forVehicle($selected, is_string($feePayee) ? $feePayee : null);
            $defaultAreaConvenienceFee = number_format((float) ($selectedTpSchedule['convenience_fee'] ?? $defaultAreaConvenienceFee), 2, '.', '');
            $defaultAreaServiceFee = number_format((float) ($selectedTpSchedule['service_fee'] ?? $defaultAreaServiceFee), 2, '.', '');
        }
        $feeInput = old('convenience_fee', $request->input('convenience_fee'));
        $requestConvenienceFee = $isRehistroPayee && is_scalar($feeInput) && is_numeric($feeInput)
            ? number_format(max(0, min(99999999.99, (float) $feeInput)), 2, '.', '') : $defaultAreaConvenienceFee;
        $liaisonConvenienceFee = $requestType === self::TYPES[0] && ! $isRehistroPayee
            && old('registration_plate_request_composer', $request->boolean('registration_plate_request_composer'))
            && is_scalar($feeInput) && is_numeric($feeInput)
            ? round(max(0, min(99999999.99, (float) $feeInput)), 2) : null;
        $requestServiceFee = $requestType === self::TYPES[0] && $isRehistroPayee
            ? round(max(0, min(99999999.99, (float) $defaultAreaServiceFee)), 2) : 0.0;
        $brands = LtoReferenceOption::optionsFor('brand')->map(fn ($value) => strtoupper(trim($value)))->unique()->sort()->values();
        $brand = strtoupper(trim((string) old('brand', $request->input('brand', $selected?->brand ?: ($brands->first() ?: 'HONDA')))));
        if (! $brands->contains($brand)) {
            $brands->push($brand);
        }
        RfpRates::ensureModelFeeReferences();
        $availableRecordsQuery = ($requestType === self::TYPES[0]
                ? $this->workflow->visibleRecordsForRegistration($request->user())
                : $this->workflow->visibleRecords($request->user())->withoutPendingTransfer())
            ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $this->areaAliases($region));

        if ($requestType === self::TYPES[0]) {
            $availableRecordsQuery->where(function ($query) use ($requestedRecordIds) {
                if ($requestedRecordIds->isNotEmpty()) {
                    $query->whereIn('lto_records.id', $requestedRecordIds);
                }
                $query->orWhere(function ($activeSub) {
                    $activeSub->whereDoesntHave('paymentRequests', function ($sub) {
                        $sub->where('request_type', self::TYPES[0])
                            ->where(function ($inner) {
                                $inner->where('payment_requests.status', PaymentRequest::STATUS_FOR_APPROVAL)
                                    ->orWhere(function ($deep) {
                                        $deep->whereNull('payment_requests.approved_by')
                                            ->whereNull('payment_requests.approved_date')
                                            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), [
                                                'APPROVED', 'PAID', 'RELEASED', 'PROCESSING', 'TO BE VERIFIED', 'CLOSED', 'REGISTERED', 'FINISHED', 'CANCELLED',
                                            ]);
                                    });
                            });
                    })->where(function ($sub) {
                        $sub->whereNull('lto_records.status')
                            ->orWhereRaw("UPPER(TRIM(lto_records.status)) <> 'FUNDS REQUESTED'")
                            ->orWhereHas('paymentRequests', function ($approved) {
                                $approved->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), [
                                    'APPROVED', 'PAID', 'RELEASED', 'PROCESSING', 'TO BE VERIFIED', 'CLOSED', 'REGISTERED', 'FINISHED',
                                ]);
                            });
                    });
                });
            });
        }

        $availableRecords = $availableRecordsQuery->with([
            'paymentRequests.items.registrationDocuments',
            'importedRegistrationDocuments',
            'activeTransferRequest',
            'latestTransferRequest',
            'paymentRequestItems.paymentRequest:id,request_type,status',
            'paymentRequestItems.registrationDocuments:id,payment_request_item_id,document_type',
        ])->latest('id')->get();
        app(\App\Services\VehicleFeeCatalog::class)->preloadBrands([$brand]);
        $this->workflow->annotate($availableRecords, $requestType, $request->user());
        if ($sourceRfp && $requestType === self::TYPES[1]) {
            foreach ($availableRecords as $record) {
                if ($sourceRecordIds->has((int) $record->id) && ! $record->isAwaitingTransfer() && ! $record->rfp_transfer_pending) {
                    $record->rfp_selectable = true;
                }
            }
        }
        $availableEligibleIds = $availableRecords->where('rfp_selectable', true)
            ->filter(fn ($record) => ! $selected || $this->workflow->requestGroupKey($record) === $this->workflow->requestGroupKey($selected))
            ->pluck('id')->map(fn ($id) => (string) $id);
        $selectedRecordIds = $requestedRecordIds->intersect($availableEligibleIds)->values()->all();
        $selectionWarnings = [];
        $unavailableCount = $requestedRecordIds->diff($eligibleSelectedRecords->pluck('id')->map(fn ($id) => (string) $id))->count();
        if ($unavailableCount > 0) {
            $selectionWarnings[] = "{$unavailableCount} selected vehicle(s) could not be selected because they are registered, unavailable, already requested, missing a brand or supported area, or outside your access.";
        }
        $outsideGroupCount = $eligibleSelectedRecords->count() - count($selectedRecordIds);
        if ($outsideGroupCount > 0) {
            $selectionWarnings[] = "{$outsideGroupCount} selected vehicle(s) belong to another brand or area. Create a separate request for each group.";
        }
        $currentChannel = $isRehistroPayee ? 'Rehistro PH' : 'Gateway Liason';
        $isRegistration = $requestType !== self::TYPES[1];
        $feeValidator = app(RegistrationFeeValidation::class);
        foreach ($availableRecords as $record) {
            $breakdown = RfpRates::validatedRegistrationBreakdownFor(
                $record,
                $requestType,
                $currentChannel,
                null,
                $isRehistroPayee && is_string($feePayee) ? $feePayee : null,
                $request->input('registration_fees.'.$record->id, []),
                ($isRegistration && $isRehistroPayee) ? (float) $requestConvenienceFee : $liaisonConvenienceFee
            );
            $record->rfp_fee_configured = (bool) ($breakdown['configured'] ?? true);
            $record->rfp_fee_error = ($isRegistration && ! $record->rfp_fee_configured)
                ? $feeValidator->messageForRecord($record)
                : null;
            $record->rfp_lto_fee = (float) $breakdown['lto_fee'];
            $record->rfp_pnp_fee = (float) $breakdown['pnp_fee'];
            $record->rfp_misc_fee = (float) $breakdown['misc_fee'];
            $record->rfp_pnp_sop = (float) $breakdown['pnp_sop'];
            $record->rfp_lto_sop = (float) $breakdown['lto_sop'];
            $record->rfp_convenience_fee = (float) $breakdown['convenience_fee'];
            $record->rfp_service_fee = (float) $breakdown['service_fee'];
            $record->rfp_amount = (float) $breakdown['total'];
        }
        $userFromArea = $request->user()->assignedArea();
        $payeeArea = $userFromArea ?: $region;
        $processors = RfpRates::composerPayeesForArea($payeeArea, $brand);
        $thirdPartyPayees = RfpRates::thirdPartyPayees($region, $brand);
        $areaRate = $areaRates[$region];
        $dateParam = $request->input('requested_date') ?: old('requested_date');
        if (! is_string($dateParam) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateParam, $dateParts)
            || ! checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1])) {
            $dateParam = null;
        }
        $suggestedSeriesCode = RfpSeries::code($brand, $region, $dateParam);
        $suggestedRfpNumber = RfpSeries::number($dateParam, false);
        if (! empty($requestDraft['request_series_code'])) {
            try {
                $requestDraft['request_series_code'] = RfpSeries::validateCode(
                    (string) $requestDraft['request_series_code'],
                    $brand,
                    $region,
                    $dateParam ?? RfpSeries::date()->format('Y-m-d')
                );
            } catch (ValidationException) {
                $requestDraft['request_series_code'] = $suggestedSeriesCode;
                $requestDraft['request_series_code_manual'] = false;
            }
        }

        if ($request->expectsJson() || $request->ajax()) {
            $displayText = fn ($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
            $isRegistration = $requestType !== self::TYPES[1];
            $selectedPayee = is_string($feePayee) ? $feePayee : '';
            $unitsHtml = view('rfp._create-unit-rows', compact(
                'availableRecords', 'areaRate', 'requestType', 'isRegistration', 'selectedRecordIds', 'displayText', 'brand', 'sourceRfp', 'processingChannel', 'selectedPayee', 'thirdPartyPayees', 'usesRequestConvenienceFee', 'requestConvenienceFee', 'requestServiceFee', 'liaisonConvenienceFee'
            ))->render();

            return response()->json([
                'region' => $region,
                'brand' => $brand,
                'request_type' => $requestType,
                'area_rate' => $areaRate,
                'processors' => $processors,
                'third_party_payees' => $thirdPartyPayees,
                'suggested_series_code' => $suggestedSeriesCode,
                'suggested_rfp_number' => $suggestedRfpNumber,
                'eligible_record_count' => $availableRecords->filter(fn ($unit) => (bool) $unit->rfp_selectable)->count(),
                'from_department' => 'LTO '.$region.' Department',
                'units_html' => $unitsHtml,
                'uses_request_convenience_fee' => $usesRequestConvenienceFee,
                'request_convenience_fee' => $requestConvenienceFee,
                'request_service_fee' => $requestServiceFee,
            ]);
        }

        return view('rfp.create', compact('requestType', 'brand', 'region', 'availableRecords', 'brands', 'regions',
            'processors', 'thirdPartyPayees', 'suggestedSeriesCode', 'suggestedRfpNumber', 'areaRate', 'areaRates', 'selectedRecordIds', 'selectionWarnings', 'sourceRfp', 'processingChannel', 'requestDraft', 'usesRequestConvenienceFee', 'requestConvenienceFee', 'requestServiceFee', 'liaisonConvenienceFee'));
    }

    public function storeShortPaymentDraft(Request $request, ShortPaymentDraftService $spDrafts)
    {
        $data = $request->validate([
            'record_ids' => 'required|array|min:1|max:1000',
            'record_ids.*' => 'required|integer|min:1|distinct',
            'source_rfp_id' => 'nullable|integer|min:1|exists:payment_requests,id',
        ]);

        $draft = $spDrafts->startOrResume(
            $request->user(),
            $data['record_ids'],
            isset($data['source_rfp_id']) ? (int) $data['source_rfp_id'] : null,
            $request->except(['_token', 'record_ids', 'source_rfp_id']),
        );

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'id' => $draft->id,
                'token' => $draft->token,
                'status' => $draft->status,
                'record_ids' => $draft->records->pluck('id')->values()->all(),
                'update_url' => route('rfp.short-payment-draft.update', $draft->token),
            ]);
        }

        return redirect()->route('lto.index', [
            'rfp_type' => 'short_payment',
            'compose_type' => 'short_payment',
            'record_ids' => $draft->records->pluck('id')->values()->all(),
            'sp_draft' => $draft->token,
        ]);
    }

    public function updateShortPaymentDraft(Request $request, string $draft, ShortPaymentDraftService $spDrafts)
    {
        $model = ShortPaymentDraft::query()
            ->with('records:id')
            ->where('token', $draft)
            ->firstOrFail();

        $recordIds = $model->records->pluck('id')->all();
        if ($recordIds !== [] && $this->workflow->visibleRecords($request->user())->whereKey($recordIds)->count() !== count($recordIds)) {
            abort(403);
        }

        $updated = $spDrafts->savePayload($model, $request->except(['_token', '_method', 'record_ids', 'short_payment_draft_token']));

        return response()->json([
            'id' => $updated->id,
            'token' => $updated->token,
            'status' => $updated->status,
        ]);
    }

    public function previewDraft(Request $request, LtoRequestDraft $drafts)
    {
        try {
            $values = $this->validateHeader($request, [
                'record_ids' => 'required|array|min:1|max:1000',
                'record_ids.*' => 'required|integer|min:1|distinct',
                'requested_date' => 'required|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2099-12-31',
                'request_series_code' => 'required|string|max:120',
                'request_series_code_manual' => 'sometimes|boolean',
                'short_payment_draft_token' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9-]+\z/'],
                'to_department' => 'required|string|max:120',
                'from_department' => ['required', 'string', Rule::in(array_map(fn ($area) => 'LTO '.$area.' Department', array_keys(RfpRates::all())))],
                'liaison_officer_other' => 'required_if:check_pay_to,Others|nullable|string|max:100',
                'registration_plate_request_composer' => 'sometimes|boolean',
                ...$this->shortPaymentRules($request, true),
            ], true);
            $context = $drafts->context($request->user(), $values['record_ids'], $values['request_type']);
            if ($values['request_type'] === self::TYPES[0]) {
                app(RegistrationFeeValidation::class)->validate($context['records']);
            }
            if ($values['from_region'] !== $context['region'] || $values['brand'] !== $context['brand']) {
                throw ValidationException::withMessages(['from_region' => 'Branch, brand and area are set by the selected vehicles.']);
            }
            $this->validateComposerPayeeForFromArea($values);
            $isManualSeries = ! $request->has('request_series_code_manual') || $request->boolean('request_series_code_manual');
            if (RfpSeries::exists($values['request_series_code'])) {
                if ($isManualSeries) {
                    throw ValidationException::withMessages(['request_series_code' => 'This request series code is already in use. Choose another series number.']);
                }
                // Refresh non-reserving preview suggestion when another user already claimed the old one.
                $values['request_series_code'] = RfpSeries::nextAvailable($values['brand'], $values['from_region'], $values['requested_date']);
            }
            $values['request_series_code_manual'] = $request->has('request_series_code_manual') ? $request->boolean('request_series_code_manual') : false;
            $values['branch'] = $context['branch'];
            $values['registration_plate_request_composer'] = $request->boolean('registration_plate_request_composer');
            $originalRecordIds = $context['records']->modelKeys();
            $values['record_ids'] = $originalRecordIds;
            $values['source_rfp_id'] = $context['source_rfp']?->id;
            $values['processing_channel'] = RfpRates::processingChannelForPayee($values['check_pay_to'], $values['from_region'], $values['brand']);
            if ($values['request_type'] === self::TYPES[1]) {
                $valuedRecordIds = collect($values['short_payments'] ?? [])
                    ->filter(fn (array $sp) => (float) ($sp['amount'] ?? 0) > 0)
                    ->pluck('lto_record_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
                if ($valuedRecordIds !== []) {
                    $values['record_ids'] = $valuedRecordIds;
                    $valuedBranch = $context['records']
                        ->whereIn('id', $valuedRecordIds)
                        ->pluck('branch')
                        ->map(fn ($b) => trim((string) $b))
                        ->filter()
                        ->unique(fn ($b) => mb_strtoupper($b))
                        ->implode(', ');
                    if ($valuedBranch !== '') {
                        $values['branch'] = $valuedBranch;
                    }
                }
                $previewedDraft = DB::transaction(fn () => app(ShortPaymentDraftService::class)->markPreviewed(
                    $originalRecordIds,
                    $values['short_payment_draft_token'] ?? null,
                    $values,
                ), RfpSeries::TRANSACTION_ATTEMPTS);
                if ($previewedDraft) {
                    $values['short_payment_draft_token'] = $previewedDraft->token;
                }
            }
            $token = $drafts->stage($request, $values);
        } catch (ValidationException $exception) {
            $exception->redirectTo(route('lto.index', array_filter([
                'compose_type' => $request->input('request_type') === self::TYPES[1] ? 'short_payment' : 'registration',
                'record_ids' => array_values(array_filter((array) $request->input('record_ids', []), 'is_scalar')),
                'sp_draft' => $request->input('short_payment_draft_token') ?: null,
            ], fn ($v) => $v !== null && $v !== [])));
            throw $exception;
        }

        return redirect()->route('rfp.create', ['draft' => $token]);
    }

    public function store(Request $request)
    {
        if ($request->filled('draft_token')) {
            $request->validate(['draft_token' => 'required|string|uuid']);
            app(LtoRequestDraft::class)->get($request, $request->input('draft_token'));
        }
        $validated = $this->validateHeader($request, [
            'record_ids' => 'required|array|min:1|max:1000',
            'record_ids.*' => 'required|integer|distinct|exists:lto_records,id',
            'source_rfp_id' => 'nullable|integer|exists:payment_requests,id',
            'short_payment_decision' => ['nullable', 'string', Rule::in(['allowed', 'none'])],
            'track_vehicle_paid' => 'nullable|boolean',
            'vehicle_paid' => 'nullable|array',
            ...$this->shortPaymentRules($request, $request->filled('draft_token')),
            'accounts' => 'nullable|array|max:50',
            'accounts.*.account_no' => 'nullable|string|max:80',
            'accounts.*.description' => 'nullable|string|max:255',
            'accounts.*.amount' => 'nullable|string|max:40',
            'processing_channel' => 'nullable|string|max:80',
            'liaison_officer' => 'nullable|string|max:100',
            'liaison_officer_other' => 'required_if:check_pay_to,Others|nullable|string|max:100',
            'registration_plate_request_composer' => 'sometimes|boolean',
            'requested_date' => ($request->filled('draft_token') ? 'required' : 'nullable').'|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2099-12-31',
            'request_series_code' => ($request->filled('draft_token') ? 'required' : 'nullable').'|string|max:120',
            'request_series_code_manual' => 'sometimes|boolean',
            'short_payment_draft_token' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9-]+\z/'],
            'to_department' => ($request->filled('draft_token') ? 'required' : 'nullable').'|string|max:120',
        ], $request->filled('draft_token'));
        if ($request->filled('draft_token')) {
            $this->validateComposerPayeeForFromArea($validated);
        }
        if (! empty($validated['source_rfp_id'])) {
            $sourceRfp = PaymentRequest::query()->whereKey($validated['source_rfp_id'])->first();
            if ($sourceRfp) {
                $this->ensureRfpVisible($sourceRfp, $request->user());
                if (! $sourceRfp->canCreateShortPayment()) {
                    $msg = 'Short payments cannot be requested for a cancelled or rejected RFP Registration, or while its transfer is awaiting approval.';
                    throw ValidationException::withMessages(['source_rfp_id' => $msg]);
                }
            }
        }
        $isThirdPartySelected = RfpRates::isThirdPartyPayee($validated['check_pay_to'], $validated['from_region'], $validated['brand']);
        $processingChannel = $isThirdPartySelected
            ? 'Rehistro PH'
            : (in_array($validated['check_pay_to'], RfpRates::composerPayees($validated['from_region'], $validated['brand']), true)
                ? 'Gateway Liason'
                : ($request->input('processing_channel') === 'Rehistro PH' ? 'Rehistro PH' : 'Gateway Liason'));
        $previewedSeriesCode = trim((string) ($validated['request_series_code'] ?? ''));
        $seriesExplicitlyAuto = $request->has('request_series_code_manual') && ! $request->boolean('request_series_code_manual');
        if ($seriesExplicitlyAuto) {
            $validated['request_series_code'] = null;
        }
        $beforeVehicleStates = [];
        $sourceRfpBeforeNotes = null;
        $generatedDraftRefs = [];
        $rfp = DB::transaction(function () use ($validated, $request, $processingChannel, $isThirdPartySelected, &$beforeVehicleStates, &$sourceRfpBeforeNotes, &$generatedDraftRefs) {
            $unitFeeChannel = $processingChannel;
            $unitServiceFee = null;
            $unitConvenienceFee = $validated['request_type'] === self::TYPES[0] && isset($validated['convenience_fee'])
                ? (float) $validated['convenience_fee'] : null;
            // Serialize requests for the same units before reading request eligibility.
            $recordVisibility = $validated['request_type'] === self::TYPES[0]
                ? $this->workflow->visibleRecordsForRegistration($request->user())
                : $this->workflow->visibleRecords($request->user());
            $recordVisibility->whereKey($validated['record_ids'])
                ->orderBy('id')->lockForUpdate()->get();
            $sourceRecordIds = ! empty($validated['source_rfp_id']) && $validated['request_type'] === self::TYPES[1]
                ? DB::table('payment_request_items')
                    ->where('payment_request_id', $validated['source_rfp_id'])
                    ->whereNotNull('lto_record_id')
                    ->pluck('lto_record_id')
                    ->map(fn ($id) => (int) $id)
                    ->all()
                : [];
            if (! empty($sourceRecordIds)) {
                $records = $this->workflow->visibleRecords($request->user())
                    ->withoutPendingTransfer()
                    ->whereKey($validated['record_ids'])
                    ->where(function ($q) use ($validated, $request, $sourceRecordIds) {
                        $q->whereIn('lto_records.id', $sourceRecordIds)
                            ->orWhereIn('lto_records.id', $this->workflow->eligibleRecords($validated['request_type'], $request->user())->select('lto_records.id'));
                    })
                    ->orderBy('id')->lockForUpdate()->get();
            } else {
                $records = $this->workflow->eligibleRecords($validated['request_type'], $request->user())
                    ->whereKey($validated['record_ids'])->orderBy('id')->lockForUpdate()->get();
            }
            if ($records->count() !== count($validated['record_ids'])) {
                throw ValidationException::withMessages(['record_ids' => 'One or more vehicles are no longer eligible or already have an active request of this type. Refresh the vehicle list.']);
            }

            $rejectedTransferRetriesByRecord = [];
            if ($validated['request_type'] === self::TYPES[0]) {
                foreach ($records as $record) {
                    $latestTransfer = $record->latestTransferRequest()->lockForUpdate()->first();
                    if ($latestTransfer?->isRejected()) {
                        $latestTransfer->setRelation('vehicle', $record);
                        if (! $latestTransfer->canStartRegistrationBy($request->user())) {
                            throw ValidationException::withMessages(['record_ids' => 'The rejected transfer changed and this vehicle is no longer available for RFP Registration. Refresh the vehicle list.']);
                        }
                        $rejectedTransferRetriesByRecord[(int) $record->id] = $latestTransfer;
                    }
                }
            }

            $this->workflow->ensureSameRequestGroup($records);
            if ($request->filled('draft_token')) {
                app(LtoRequestDraft::class)->context($request->user(), $validated['record_ids'], $validated['request_type']);
            }
            $validated['branch'] = $records->pluck('branch')
                ->map(fn ($b) => trim((string) $b))
                ->filter()
                ->unique(fn ($b) => mb_strtoupper($b))
                ->implode(', ');

            $items = [];
            $rate = RfpRates::forArea($validated['from_region']);
            foreach ($records as $record) {
                if (strtoupper(trim($record->brand)) !== strtoupper(trim($validated['brand']))
                    || RfpRates::canonicalArea((string) $record->region) !== $validated['from_region']) {
                    throw ValidationException::withMessages(['record_ids' => 'All selected vehicles must match the selected brand and area.']);
                }
            }

            $submittedShortPayments = collect($validated['short_payments'] ?? []);
            if ($validated['request_type'] === self::TYPES[0]) {
                app(RegistrationFeeValidation::class)->validate($records);
            }

            if ($validated['request_type'] === self::TYPES[1] && $submittedShortPayments->isNotEmpty()) {
                foreach ($submittedShortPayments as $sp) {
                    $record = $records->firstWhere('id', $sp['lto_record_id']);
                    $desc = $this->clean($sp['item_description'] ?? $sp['item_name']);
                    $amount = number_format((float) $sp['amount'], 2, '.', '');
                    $items[] = [
                        'lto_record_id' => $record?->id,
                        'short_type' => $sp['item_name'],
                        'plate_number' => $sp['plate_number'],
                        'item_description' => mb_substr($desc, 0, 255),
                        'amount' => $amount,
                        'unit_snapshot' => $record ? $this->vehicleSnapshot($record) : null,
                    ];
                }
            } else {
                foreach ($records as $record) {
                    $breakdown = RfpRates::feeBreakdownFor(
                        $record,
                        $validated['request_type'],
                        $unitFeeChannel,
                        $unitServiceFee,
                        $validated['check_pay_to'],
                        $validated['registration_fees'][$record->id] ?? [],
                        $unitConvenienceFee
                    );
                    $amount = (float) $breakdown['total'];
                    $descConvenience = $breakdown['convenience_fee'];
                    $description = "Registration: {$record->model} / CS {$record->cs_no} (LTO ".number_format($breakdown['lto_fee'], 2)
                        .'; PNP '.number_format($breakdown['pnp_fee'], 2).'; MISC '.number_format($breakdown['misc_fee'], 2)
                        .'; PNP(SOP) '.number_format($breakdown['pnp_sop'], 2).'; LTO(SOP) '.number_format($breakdown['lto_sop'], 2)
                        .'; Convenience '.number_format($descConvenience, 2).'; Service '.number_format($breakdown['service_fee'], 2).')';
                    $items[] = [
                        'lto_record_id' => $record->id,
                        'item_description' => mb_substr($this->clean($description), 0, 255),
                        'amount' => $amount,
                        'unit_snapshot' => $this->vehicleSnapshot($record),
                    ];
                    if ($validated['request_type'] === self::TYPES[0]) {
                        $fees = $submittedShortPayments->where('lto_record_id', $record->id)->values()->all();
                        $itemIndex = array_key_last($items);
                        $feeCents = array_sum(array_map(fn ($fee) => (int) round((float) $fee['amount'] * 100), $fees));
                        $items[$itemIndex]['amount'] = number_format(((int) round($amount * 100) + $feeCents) / 100, 2, '.', '');
                        $items[$itemIndex]['unit_snapshot'] += array_intersect_key($breakdown, array_flip(RfpRates::FEE_FIELDS));
                        if ($fees !== []) {
                            $items[$itemIndex]['unit_snapshot']['additional_fees'] = $fees;
                            $plateFee = collect($fees)->last(fn ($fee) => in_array($fee['item_name'], ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'], true));
                            if ($plateFee && filled($plateFee['plate_number'])) {
                                $plateField = $plateFee['item_name'] === 'Regular Plate Request' ? 'plate_ending_request' : 'plate_assignment';
                                $items[$itemIndex]['unit_snapshot'][$plateField] = $plateFee['plate_number'];
                            }
                        }
                    }
                }
            }

            $submittedAccounts = collect($request->input('accounts', []))
                ->filter(fn ($acc) => is_array($acc) && (
                    trim((string) ($acc['account_no'] ?? '')) !== ''
                    || trim((string) ($acc['description'] ?? '')) !== ''
                    || trim((string) ($acc['amount'] ?? '')) !== ''
                ))
                ->map(function ($acc) {
                    $rawAmount = preg_replace('/[^0-9.-]/', '', (string) ($acc['amount'] ?? ''));

                    return [
                        'account_no' => mb_substr($this->clean((string) ($acc['account_no'] ?? '')), 0, 80),
                        'description' => mb_substr($this->clean((string) ($acc['description'] ?? '')), 0, 255),
                        'amount' => $rawAmount !== '' && is_numeric($rawAmount) ? number_format((float) $rawAmount, 2, '.', '') : '',
                    ];
                })
                ->values();
            if ($submittedAccounts->isNotEmpty()) {
                $firstWithNo = $submittedAccounts->first(fn ($acc) => $acc['account_no'] !== '');
                if ($firstWithNo) {
                    foreach ($items as &$it) {
                        $it['account_number'] = $firstWithNo['account_no'];
                    }
                    unset($it);
                }
                $rate['account_rows'] = $submittedAccounts->all();
            }

            if ($processingChannel === 'Rehistro PH') {
                $liaisonOfficer = $isThirdPartySelected ? $validated['check_pay_to'] : 'Rehistro PH';
            } else {
                $composerPayees = RfpRates::composerPayees($validated['from_region'], $validated['brand']);
                $selectedOfficer = in_array($validated['check_pay_to'], $composerPayees, true)
                    ? $validated['check_pay_to']
                    : $this->clean((string) $request->input('liaison_officer', RfpRates::ltoPayeeFor($validated['from_region'], $validated['brand'])));
                if (strcasecmp($selectedOfficer, 'Others') === 0 && $request->filled('liaison_officer_other')) {
                    $liaisonOfficer = $this->clean((string) $request->input('liaison_officer_other'));
                } else {
                    $liaisonOfficer = $selectedOfficer ?: RfpRates::ltoPayeeFor($validated['from_region'], $validated['brand']);
                }
            }

            $rate['processing_channel'] = $processingChannel;
            $rate['rehistro_charge'] = 0;
            $rate['liaison_officer'] = $liaisonOfficer;
            $rate['liaison_officer_select'] = $request->input('liaison_officer');
            $rate['liaison_officer_other'] = $request->input('liaison_officer_other');
            $validated['liaison_officer'] = $liaisonOfficer;
            if ($validated['check_pay_to'] === 'Others') {
                $validated['check_pay_to'] = $liaisonOfficer;
            }

            if ($records->isNotEmpty()) {
                $breakdowns = $records->map(fn ($record) => RfpRates::feeBreakdownFor(
                    $record,
                    $validated['request_type'],
                    $unitFeeChannel,
                    $unitServiceFee,
                    $validated['check_pay_to'],
                    $validated['registration_fees'][$record->id] ?? [],
                    $unitConvenienceFee
                ));
                foreach (RfpRates::FEE_FIELDS as $field) {
                    $rate[$field] = round((float) $breakdowns->avg($field), 2);
                }
                $rate['rehistro_charge'] = $processingChannel === 'Rehistro PH' ? ($rate['service_fee'] ?? 0.0) : 0;
                $rate['total'] = RfpRates::feeTotal($rate);
            }

            if ($validated['request_type'] === self::TYPES[1]) {
                $rate['short_payment_record_ids'] = $records->modelKeys();
            } else {
                $rate['convenience_fee_mode'] = 'vehicle';
            }
            $rfp = $this->saveRequest($validated, $items, $request, $rate);

            $beforeVehicleStates = [];
            foreach ($records as $index => $record) {
                $beforeVehicleStates[$record->id] = $record->only([
                    'status', 'request_series_code', 'processor_name', 'processor_type', 'check_pay_to',
                    'lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee',
                    'service_fee', 'total_fee', 'short_payment_amount', 'short_payment_status',
                    'plate_ending_fee', 'plate_ending_request', 'plate_assignment', 'updated_by',
                ]);
                $breakdown = RfpRates::feeBreakdownFor(
                    $record,
                    $validated['request_type'],
                    $unitFeeChannel,
                    $unitServiceFee,
                    $validated['check_pay_to'],
                    $validated['registration_fees'][$record->id] ?? [],
                    $unitConvenienceFee
                );
                $procType = $processingChannel === 'Rehistro PH' ? 'outsource' : 'in_house';
                $procName = $processingChannel === 'Rehistro PH' ? 'Rehistro PH' : $liaisonOfficer;
                $changes = [
                    'request_series_code' => $rfp->request_series_code,
                    'processor_name' => $procName,
                    'processor_type' => $procType,
                    'check_pay_to' => $rfp->check_pay_to,
                    'lto_fee' => $breakdown['lto_fee'],
                    'pnp_fee' => $breakdown['pnp_fee'],
                    'misc_fee' => $breakdown['misc_fee'],
                    'pnp_sop' => $breakdown['pnp_sop'],
                    'lto_sop' => $breakdown['lto_sop'],
                    'convenience_fee' => $breakdown['convenience_fee'],
                    'service_fee' => $validated['request_type'] === self::TYPES[1] ? $record->service_fee : $breakdown['service_fee'],
                    'total_fee' => $validated['request_type'] === self::TYPES[1]
                        ? round($breakdown['total'] + (float) $record->service_fee, 2)
                        : $breakdown['total'],
                    'updated_by' => $request->user()->id,
                ];
                if ($validated['request_type'] === self::TYPES[1]) {
                    $recordItems = collect($items)->where('lto_record_id', $record->id);
                    if ($recordItems->isEmpty() && $records->count() === 1) {
                        $recordItems = collect($items);
                    }
                    $recAmount = $recordItems->isNotEmpty() ? $recordItems->sum('amount') : 0;
                    $plateEndingFee = $submittedShortPayments
                        ->filter(fn ($sp) => (int) $sp['lto_record_id'] === $record->id && in_array($sp['item_name'], ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'], true))
                        ->sum('amount');

                    $changes += [
                        'status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT,
                        'short_payment_amount' => $recAmount,
                        'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL,
                    ];
                    if ($plateEndingFee > 0) {
                        $changes['plate_ending_fee'] = $plateEndingFee;
                    }
                } else {
                    $changes += ['status' => 'Funds Requested'];
                    $recordFees = $submittedShortPayments->where('lto_record_id', $record->id);
                    $plateEndingFee = $recordFees->filter(fn ($fee) => in_array($fee['item_name'], ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'], true))->sum('amount');
                    if ($plateEndingFee > 0) {
                        $changes['plate_ending_fee'] = $plateEndingFee;
                    }
                }

                $rejectedTransfer = $rejectedTransferRetriesByRecord[(int) $record->id] ?? null;
                if ($rejectedTransfer) {
                    $beforeTransfer = $rejectedTransfer->getAttributes();
                    $beforeRecord = $record->getAttributes();
                    $cancelReason = 'Closed when the origin area submitted RFP Registration '.$rfp->rfp_number.'.';
                    $history = $rejectedTransfer->undo_history ?? [];
                    $history[] = [
                        'action' => 'registration_retry',
                        'cancelled_at' => now()->toIso8601String(),
                        'cancelled_by' => $request->user()->id,
                        'cancelled_by_name' => $request->user()->name,
                        'reason' => $cancelReason,
                        'previous_status' => AreaTransferRequest::STATUS_REJECTED,
                    ];
                    $rejectedTransfer->update([
                        'status' => AreaTransferRequest::STATUS_CANCELLED,
                        'undo_history' => $history,
                    ]);
                    $changes['transfer_status'] = AreaTransferRequest::STATUS_CANCELLED;

                    UserActivityLogger::record(
                        module: 'Transfer',
                        action: 'transfer.cancelled',
                        description: "Closed rejected transfer #{$rejectedTransfer->id} after RFP Registration {$rfp->rfp_number} was submitted.",
                        subject: $rejectedTransfer,
                        subjectLabel: $rejectedTransfer->request_series_code ?: "Transfer #{$rejectedTransfer->id}",
                        beforeState: ['status' => $beforeTransfer['status'] ?? null],
                        afterState: ['status' => AreaTransferRequest::STATUS_CANCELLED, 'reason' => $cancelReason],
                        undoHandler: 'undo_transfer_state',
                        undoPayload: [
                            'transfer_id' => $rejectedTransfer->id,
                            'transfer_before' => $beforeTransfer,
                            'record_id' => $record->id,
                            'record_before' => $beforeRecord,
                        ],
                        actor: $request->user(),
                        request: $request,
                    );
                }

                $plateFee = $submittedShortPayments->where('lto_record_id', $record->id)
                    ->last(fn ($fee) => in_array($fee['item_name'], ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'], true));
                if ($plateFee && filled($plateFee['plate_number'])) {
                    $plateField = $plateFee['item_name'] === 'Regular Plate Request' ? 'plate_ending_request' : 'plate_assignment';
                    $changes[$plateField] = $plateFee['plate_number'];
                }
                $record->update($changes);
            }

            if (! empty($validated['source_rfp_id'])) {
                $sourceRfp = PaymentRequest::with(['items.registrationDocuments'])->lockForUpdate()->find($validated['source_rfp_id']);
                if ($sourceRfp) {
                    $sourceRfpBeforeNotes = $sourceRfp->notes;
                    $sourceRfp->update([
                        'notes' => trim(($sourceRfp->notes ? $sourceRfp->notes."\n" : '')."RFP Short Payment {$rfp->rfp_number} requested by {$request->user()->name} on ".now('Asia/Manila')->format('M d, Y · g:i A').'.'),
                    ]);
                }
            }

            if ($validated['request_type'] === self::TYPES[1]) {
                $generatedDraftRefs = app(ShortPaymentDraftService::class)->markGenerated(
                    $records->modelKeys(),
                    $rfp,
                    $validated['short_payment_draft_token'] ?? null,
                );
            }

            return $rfp;
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        if ($request->filled('draft_token')) {
            app(LtoRequestDraft::class)->forget($request, $request->input('draft_token'));
        }

        UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.created',
            description: "Generated {$rfp->request_type} ({$rfp->request_series_code} / {$rfp->rfp_number}) for ".count($beforeVehicleStates).' vehicle(s), total ₱'.number_format((float) $rfp->total_amount, 2).'.',
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            beforeState: ['vehicles' => $beforeVehicleStates],
            afterState: [
                'id' => $rfp->id,
                'rfp_number' => $rfp->rfp_number,
                'request_series_code' => $rfp->request_series_code,
                'request_type' => $rfp->request_type,
                'status' => $rfp->status,
                'total_amount' => (float) $rfp->total_amount,
            ],
            undoHandler: 'undo_rfp_created',
            undoPayload: [
                'rfp_id' => $rfp->id,
                'vehicles' => $beforeVehicleStates,
                'source_rfp_id' => $rfp->source_rfp_id,
                'source_rfp_notes' => $sourceRfpBeforeNotes,
                'short_payment_drafts' => $generatedDraftRefs,
            ],
            actor: $request->user(),
            request: $request,
        );

        $seriesChangedNote = ($seriesExplicitlyAuto && $previewedSeriesCode !== '' && RfpSeries::canonicalCode($previewedSeriesCode) !== RfpSeries::canonicalCode($rfp->request_series_code))
            ? " Series code updated to {$rfp->request_series_code} because {$previewedSeriesCode} was claimed by another user."
            : '';

        $selectedVehicleCount = $rfp->items()->pluck('lto_record_id')->filter()->unique()->count();
        $redirectParams = $selectedVehicleCount >= 2 ? ['group_view' => 1] : [];

        return redirect(UnifiedShowUrl::forRfp($rfp, user: auth()->user(), params: $redirectParams))->with('success', "Request for Payment {$rfp->rfp_number} created.{$seriesChangedNote}");
    }

    public function series(Request $request)
    {
        $data = $request->validate([
            'brand' => 'required|string|max:80',
            'from_region' => ['required', 'string', Rule::in(array_keys(RfpRates::all()))],
            'requested_date' => 'nullable|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2099-12-31',
        ]);

        $user = $request->user();
        if (($user->isLTOStaff() || $user->isLTOSupervisor() || ! $user->hasAllAreaAccess())
            && ! $user->canAccessArea($data['from_region'])) {
            abort(403, 'You can only request series codes for your assigned area.');
        }

        return response()->json([
            'request_series_code' => RfpSeries::code($data['brand'], $data['from_region'], $data['requested_date'] ?? null),
            'rfp_number' => RfpSeries::number($data['requested_date'] ?? null, false),
        ]);
    }

    public function show(Request $request, PaymentRequest $rfp)
    {
        $user = $request->user();
        $this->ensureRfpVisible($rfp, $user);

        $recordId = filter_var($request->query('record_id'), FILTER_VALIDATE_INT);
        $preferredRecord = $recordId !== false
            ? $rfp->items()->where('lto_record_id', $recordId)->first()?->record
            : null;
        $record = $preferredRecord ?? UnifiedShowUrl::resolveRecordForRfp($rfp, $user);
        if ($record !== null) {
            $params = NavigationContext::queryParams($request, $user);
            if ($recordId !== false) {
                $params['record_id'] = $recordId;
            }
            if ($request->boolean('group_view')) {
                $params['group_view'] = 1;
            }

            return redirect(UnifiedShowUrl::forRfp($rfp, $record, $user, $params));
        }

        $rfpSection = app(\App\Services\UnifiedShowData::class)->rfpSectionData($rfp, $user);

        return view('lto.show', [
            ...$rfpSection,
            'record' => null,
            'activeSection' => 'request',
            'requestedSection' => 'request',
            'rfpSection' => $rfpSection,
        ]);
    }

    public function export(Request $request, PaymentRequest $rfp, RfpPdf $pdf)
    {
        $this->ensureRfpVisible($rfp, auth()->user(), allowReturnedTransferOriginView: true);
        abort_unless(auth()->user()->canViewRfpFees(), 403, 'You are not authorized to view payment request fees.');
        $rfp->load(['requestedBy', 'approvedBy', 'items.record']);
        $orientation = $request->query('orientation') === 'landscape' ? 'landscape' : 'portrait';

        return response($pdf->render($rfp, $orientation), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.ExportFilename::make($rfp->rfp_number, auth()->user(), 'pdf').'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function exportQueue(Request $request)
    {
        $request->validate([
            'scope' => ['nullable', Rule::in(['queue', 'timeline'])],
            'request_type' => ['nullable', 'string', Rule::in(self::TYPES)],
            'status' => ['nullable', 'string', Rule::in(PaymentRequest::STATUSES)],
            'from_region' => 'nullable|string|max:80',
            'search' => 'nullable|string|max:255',
            'timeline_area' => 'nullable|string|max:80',
            'timeline_status' => ['nullable', Rule::in(['processing', 'processed', 'on_going', 'all'])],
            'timeline_search' => 'nullable|string|max:255',
        ]);

        if ($request->input('scope') === 'timeline') {
            $requests = $this->timelineService->getTimelineRequests(
                user: $request->user(),
                areaFilter: $request->input('timeline_area'),
                statusFilter: $request->input('timeline_status'),
                search: $request->input('timeline_search'),
            );
        } else {
            $visibleRequestIds = $this->workflow->visibleRequests($request->user())->select('payment_requests.id');
            $visibleChildRfps = fn () => $this->workflow->visibleRequests($request->user())
                ->whereNotNull('payment_requests.source_rfp_id');
            $query = $this->workflow->visibleRequests($request->user())->with([
                'requestedBy', 'approvedBy',
                'shortPaymentRfps' => fn ($q) => $q
                    ->whereIn('payment_requests.id', clone $visibleRequestIds)
                    ->with(['requestedBy', 'approvedBy'])->withCount('items'),
            ])->withCount('items');
            if ($request->filled('request_type')) {
                $query->where('request_type', $request->input('request_type'));
            } else {
                // The queue groups short payments under their source request by default.
                $query->whereNull('source_rfp_id');
            }
            if ($request->filled('from_region')) {
                $query->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $this->areaAliases($request->string('from_region')->toString()));
            }
            if ($request->filled('search')) {
                $search = '%'.$request->string('search')->toString().'%';
                $query->where(function ($q) use ($search, $visibleChildRfps) {
                    $q->where('rfp_number', 'like', $search)->orWhere('request_series_code', 'like', $search)
                        ->orWhere('check_pay_to', 'like', $search)->orWhere('purpose', 'like', $search)
                        ->orWhereIn('payment_requests.id', $visibleChildRfps()
                            ->where(fn ($match) => $match->where('payment_requests.rfp_number', 'like', $search)->orWhere('payment_requests.request_series_code', 'like', $search))
                            ->select('payment_requests.source_rfp_id'));
                });
            }
            if ($request->filled('status')) {
                $status = $request->input('status');
                $statusIds = match ($status) {
                    'Completed' => app(\App\Services\DealerReceiptWorkflow::class)
                        ->doneRequests($this->workflow->visibleRequests($request->user()))->select('payment_requests.id'),
                    'Registered' => $this->workflow->registeredRequests(
                        $this->workflow->visibleRequests($request->user()))->select('payment_requests.id'),
                    default => null,
                };
                $matchesStatus = fn ($q) => $statusIds
                    ? $q->whereIn($q->getModel()->qualifyColumn('id'), $statusIds)
                    : $q->where('status', $status);
                $query->where(function ($q) use ($matchesStatus, $visibleChildRfps) {
                    $q->where($matchesStatus)
                        ->orWhereIn('payment_requests.id', $matchesStatus($visibleChildRfps())->select('payment_requests.source_rfp_id'));
                });
            }

            $requests = $query->latest('id')->get();
        }

        // Timeline entries can include imported registrations, which have no RFP
        // document to export. Keep this RFP-only export limited to requests.
        $exportRows = $requests->filter(fn ($entry) => $entry instanceof PaymentRequest)
            ->flatMap(function (PaymentRequest $rfp) use ($request) {
            $rfp->loadMissing(['shortPaymentRfps' => fn ($q) => $q
                ->whereIn('payment_requests.id', $this->workflow->visibleRequests($request->user())->select('payment_requests.id'))
                ->with(['requestedBy', 'approvedBy'])->withCount('items')]);

            return collect([$rfp])->concat($rfp->shortPaymentRfps);
        });
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Payment Requests');
        $headers = ['RFP Number', 'Series Code', 'Request Type', 'Status', 'Region', 'Requested Date', 'Pay To', 'Purpose', 'Total Amount', 'Vehicle Count', 'Requested By', 'Approved By'];
        $sheet->fromArray($headers, null, 'A1');
        foreach ($exportRows as $rowIndex => $rfp) {
            $values = [
                $rfp->rfp_number,
                $rfp->request_series_code,
                $rfp->request_type,
                $rfp->displayStatus(),
                $rfp->from_region,
                $rfp->requested_date?->format('Y-m-d') ?? $rfp->created_at?->format('Y-m-d'),
                $rfp->check_pay_to,
                $rfp->purpose,
                number_format((float) $rfp->total_amount, 2, '.', ''),
                (string) $rfp->items_count,
                $rfp->requestedBy?->name,
                $rfp->approvedBy?->name,
            ];
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $rowIndex + 2], (string) ($value ?? ''), DataType::TYPE_STRING);
            }
        }

        (new ExcelTheme)->apply($sheet, $exportRows->count() + 1, [
            'A' => 20, 'B' => 22, 'C' => 28, 'D' => 18, 'E' => 20, 'F' => 16,
            'G' => 32, 'H' => 44, 'I' => 18, 'J' => 14, 'K' => 24, 'L' => 24,
        ], 'Payment Request Export');
        $writer = new Xlsx($book);
        $filename = ExportFilename::make('RFPs', $request->user());

        return response()->streamDownload(function () use ($writer, $book) {
            try {
                $writer->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function print(Request $request, PaymentRequest $rfp, RfpPdf $pdf)
    {
        $this->ensureRfpVisible($rfp, auth()->user(), allowReturnedTransferOriginView: true);
        abort_unless(auth()->user()->canViewRfpFees(), 403, 'You are not authorized to view payment request fees.');
        $rfp->load(['requestedBy', 'approvedBy', 'items.record']);
        $orientation = $request->query('orientation') === 'landscape' ? 'landscape' : 'portrait';

        return response($pdf->render($rfp, $orientation), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$rfp->rfp_number.'.pdf"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function import(Request $request)
    {
        $this->sanitizeOldInput($request);

        return view('rfp.import', $this->importOptions());
    }

    public function importPreview(Request $request, RfpPdf $pdf, EmergencyUploadBackup $backup)
    {
        try {
            $request->validate(['pdf_file' => 'required|file|mimes:pdf|max:10240']);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('rfp.import'));
        }
        $file = $request->file('pdf_file');
        try {
            $draft = $pdf->parse($file->getRealPath());
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('rfp.import')->withErrors(['pdf_file' => 'This PDF could not be read. Upload an unencrypted, valid PDF file.'])->withInput();
        }
        try {
            $backup->capture($file, 'rfp-imports');
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('rfp.import')->withErrors(['pdf_file' => 'The PDF backup could not be saved. Try uploading the PDF again.'])->withInput();
        }

        return view('rfp.import', [...$this->importOptions(), 'draft' => $draft]);
    }

    public function importStore(Request $request)
    {
        // Imported document codes are references; this flow keeps automatic numbering.
        $request->merge(['request_series_code' => null]);
        try {
            return $this->storeImportedRequest($request);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('rfp.import'));
        }
    }

    private function storeImportedRequest(Request $request)
    {
        if ($request->filled('items_json')) {
            $request->validate(['items_json' => 'required|string|max:8000000']);
            try {
                $items = json_decode($request->input('items_json'), true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['items' => 'The account lines could not be read. Review the form and try again.']);
            }
            $request->merge(['items' => $items]);
        }
        $validated = $this->validateHeader($request, [
            'source_reference' => 'nullable|string|max:255',
            'items' => 'required|array|min:1|max:1000',
            'item_count' => 'nullable|integer|min:1|max:1000',
            'items.*.account_number' => 'nullable|string|max:80',
            'items.*.item_description' => 'required|string|max:255',
            'items.*.amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'items.*.unit_snapshot' => 'nullable|array:'.implode(',', self::UNIT_FIELDS),
            ...collect(self::UNIT_FIELDS)->mapWithKeys(fn ($field) => ['items.*.unit_snapshot.'.$field => 'nullable|string|max:255'])->all(),
            'items.*.unit_snapshot.plate_request_type' => ['nullable', Rule::in(['special', 'ending'])],
            'items.*.unit_snapshot.customer' => ['nullable', 'string', 'max:255', new UppercaseCustomerName],
            'items.*.unit_snapshot.address' => 'nullable|string|max:1000',
        ]);
        if (isset($validated['item_count']) && (int) $validated['item_count'] !== count($validated['items'])) {
            throw ValidationException::withMessages(['items' => 'Some account lines were missing from the submission. Enable JavaScript and submit the full request again.']);
        }
        $items = array_map(fn ($item) => [
            'lto_record_id' => null,
            'account_number' => $item['account_number'] ?? null,
            'item_description' => $this->clean($item['item_description']),
            'amount' => number_format((float) $item['amount'], 2, '.', ''),
            'unit_snapshot' => isset($item['unit_snapshot']) ? collect($item['unit_snapshot'])->map(fn ($value) => $value === null ? null : $this->clean($value))->all() : null,
        ], $validated['items']);
        $rfp = DB::transaction(fn () => $this->saveRequest($validated, $items, $request), 3);

        UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.created',
            description: 'Imported PDF as Payment Request '.($rfp->request_series_code ?: $rfp->rfp_number)." ({$rfp->request_type}).",
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            beforeState: null,
            afterState: ['status' => $rfp->status, 'total_amount' => $rfp->total_amount],
            undoHandler: 'undo_rfp_created',
            undoPayload: ['rfp_id' => $rfp->id, 'vehicles' => []],
            actor: $request->user(),
            request: $request,
            paymentRequestId: $rfp->id,
        );

        return redirect(UnifiedShowUrl::forRfp($rfp, user: auth()->user()))->with('success', 'PDF details imported as a new RFP awaiting approval. The source reference is kept separately.');
    }

    public function approve(Request $request, PaymentRequest $rfp)
    {
        abort_unless($request->user()->status === 'active', 403);
        $this->ensureRfpVisible($rfp, $request->user());
        abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer requests are view-only for the destination area.');
        if (! $request->user()->isLTOSupervisor() && ! $request->user()->isLTOStaff() && ! $request->user()->isITAdmin()) {
            return back()->with('error', 'Only LTO Supervisors, Staff, or ITAdmin can approve Payment Requests.');
        }

        $conflict = app(RequestActivityLock::class)->checkRequest($rfp, $request->user());
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            return back()->with('error', "Another user ({$otherUser}) is currently {$otherAction} on this request. Please wait until they finish.");
        }

        $approved = DB::transaction(function () use ($request, $rfp) {
            $current = PaymentRequest::query()->lockForUpdate()->findOrFail($rfp->id);
            if ($current->status !== PaymentRequest::STATUS_FOR_APPROVAL) {
                return false;
            }
            $updates = [
                'status' => 'Approved',
                'approved_by' => $request->user()->id,
                'approved_date' => RfpSeries::date()->format('Y-m-d'),
            ];
            $decision = in_array($request->input('short_payment_decision'), ['allowed', 'none'], true)
                ? $request->input('short_payment_decision')
                : null;
            $beforeApprove = $current->only(['status', 'approved_by', 'approved_date', 'short_payment_decision', 'short_payment_decided_by', 'short_payment_decided_at']);
            if ($decision !== null) {
                $updates['short_payment_decision'] = $decision;
                $updates['short_payment_decided_by'] = $request->user()->id;
                $updates['short_payment_decided_at'] = now();
            }
            $current->update($updates);

            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.approved',
                description: 'Approved request '.($current->request_series_code ?: $current->rfp_number).'.',
                subject: $current,
                subjectLabel: $current->request_series_code ?: $current->rfp_number,
                beforeState: $beforeApprove,
                afterState: ['status' => 'Approved', 'short_payment_decision' => $current->short_payment_decision],
                undoHandler: 'undo_rfp_state',
                undoPayload: ['rfp_id' => $current->id, 'before' => $beforeApprove],
                actor: $request->user(),
                request: $request,
            );

            return true;
        });
        if (! $approved) {
            return back()->with('error', 'Only requests awaiting approval can be approved.');
        }

        return back()->with('success', "Payment Request {$rfp->rfp_number} approved.");
    }

    public function reject(Request $request, PaymentRequest $rfp)
    {
        abort_unless($request->user()->status === 'active', 403);
        $this->ensureRfpVisible($rfp, $request->user());
        abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer requests are view-only for the destination area.');
        if (! $request->user()->isLTOSupervisor() && ! $request->user()->isITAdmin()) {
            return back()->with('error', 'Only LTO Supervisors or ITAdmin can reject Payment Requests.');
        }

        $conflict = app(RequestActivityLock::class)->checkRequest($rfp, $request->user());
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            return back()->with('error', "Another user ({$otherUser}) is currently {$otherAction} on this request. Please wait until they finish.");
        }

        $rejected = DB::transaction(function () use ($request, $rfp) {
            $current = PaymentRequest::query()->lockForUpdate()->findOrFail($rfp->id);
            if ($current->status !== PaymentRequest::STATUS_FOR_APPROVAL) {
                return false;
            }

            $reason = trim((string) $request->input('reason', ''));
            $note = "Rejected by {$request->user()->name} on ".now('Asia/Manila')->format('M d, Y · g:i A');
            if ($reason !== '') {
                $note .= ": {$reason}";
            }

            $beforeReject = $current->only(['status', 'notes']);
            $current->update([
                'status' => 'Rejected',
                'notes' => trim(($current->notes ? $current->notes."\n" : '').$note),
            ]);

            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.rejected',
                description: 'Rejected request '.($current->request_series_code ?: $current->rfp_number).($reason !== '' ? ": {$reason}" : '.'),
                subject: $current,
                subjectLabel: $current->request_series_code ?: $current->rfp_number,
                beforeState: ['status' => $beforeReject['status']],
                afterState: ['status' => 'Rejected', 'reason' => $reason],
                undoHandler: 'undo_rfp_state',
                undoPayload: ['rfp_id' => $current->id, 'before' => $beforeReject],
                actor: $request->user(),
                request: $request,
            );

            return true;
        });

        if (! $rejected) {
            return back()->with('error', 'Only requests awaiting approval can be rejected.');
        }

        return back()->with('success', "Payment Request {$rfp->rfp_number} rejected.");
    }

    public function batchApprove(Request $request)
    {
        abort_unless($request->user()->status === 'active', 403);
        if (! $request->user()->isLTOSupervisor() && ! $request->user()->isLTOStaff() && ! $request->user()->isITAdmin()) {
            return back()->with('error', 'Only LTO Supervisors, Staff, or ITAdmin can approve Payment Requests.');
        }

        $validated = $request->validate([
            'rfp_ids' => 'required|array|min:1',
            'rfp_ids.*' => 'integer|exists:payment_requests,id',
            'short_payment_decision' => ['nullable', 'string', Rule::in(['allowed', 'none'])],
        ]);

        $decision = in_array($validated['short_payment_decision'] ?? null, ['allowed', 'none'], true)
            ? $validated['short_payment_decision']
            : null;

        $approvedCount = 0;
        $approvedSeries = [];

        DB::transaction(function () use ($validated, $request, $decision, &$approvedCount, &$approvedSeries) {
            $requests = PaymentRequest::query()
                ->whereIn('id', $validated['rfp_ids'])
                ->lockForUpdate()
                ->get();

            foreach ($requests as $rfp) {
                $this->ensureRfpVisible($rfp, $request->user());
                abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer requests are view-only for the destination area.');

                if ($rfp->status !== PaymentRequest::STATUS_FOR_APPROVAL) {
                    continue;
                }

                if (app(RequestActivityLock::class)->checkRequest($rfp, $request->user())) {
                    continue;
                }

                $updates = [
                    'status' => 'Approved',
                    'approved_by' => $request->user()->id,
                    'approved_date' => RfpSeries::date()->format('Y-m-d'),
                ];

                if ($decision !== null && $rfp->request_type === 'LTO Registration Fees') {
                    $updates['short_payment_decision'] = $decision;
                    $updates['short_payment_decided_by'] = $request->user()->id;
                    $updates['short_payment_decided_at'] = now();
                }

                $beforeRfp = $rfp->only(['status', 'approved_by', 'approved_date', 'short_payment_decision', 'short_payment_decided_by', 'short_payment_decided_at']);
                $rfp->update($updates);
                UserActivityLogger::record(
                    module: 'RFP',
                    action: 'rfp.approved',
                    description: 'Approved Payment Request '.($rfp->request_series_code ?: $rfp->rfp_number).' (batch approval).',
                    subject: $rfp,
                    subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
                    beforeState: ['status' => $beforeRfp['status']],
                    afterState: ['status' => 'Approved'],
                    undoHandler: 'undo_rfp_state',
                    undoPayload: ['rfp_id' => $rfp->id, 'before' => $beforeRfp],
                    actor: $request->user(),
                    request: $request,
                    paymentRequestId: $rfp->id,
                );
                $approvedCount++;
                $approvedSeries[] = $rfp->request_series_code ?: $rfp->rfp_number;
            }
        });

        if ($approvedCount === 0) {
            return back()->with('error', 'No eligible requests awaiting approval were approved.');
        }

        $list = implode(', ', array_slice($approvedSeries, 0, 3));
        if (count($approvedSeries) > 3) {
            $list .= ' and '.(count($approvedSeries) - 3).' more';
        }

        return back()->with('success', "{$approvedCount} payment request(s) successfully approved ({$list}).");
    }

    public function batchReject(Request $request)
    {
        abort_unless($request->user()->status === 'active', 403);
        if (! $request->user()->isLTOSupervisor() && ! $request->user()->isITAdmin()) {
            return back()->with('error', 'Only LTO Supervisors or ITAdmin can reject Payment Requests.');
        }

        $validated = $request->validate([
            'rfp_ids' => 'required|array|min:1',
            'rfp_ids.*' => 'integer|exists:payment_requests,id',
            'reason' => 'nullable|string|max:500',
        ]);

        $reason = trim((string) ($validated['reason'] ?? ''));
        $rejectedCount = 0;
        $rejectedSeries = [];

        DB::transaction(function () use ($validated, $request, $reason, &$rejectedCount, &$rejectedSeries) {
            $requests = PaymentRequest::query()
                ->whereIn('id', $validated['rfp_ids'])
                ->lockForUpdate()
                ->get();

            foreach ($requests as $rfp) {
                $this->ensureRfpVisible($rfp, $request->user());
                abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer requests are view-only for the destination area.');

                if ($rfp->status !== PaymentRequest::STATUS_FOR_APPROVAL) {
                    continue;
                }

                if (app(RequestActivityLock::class)->checkRequest($rfp, $request->user())) {
                    continue;
                }

                $note = "Rejected by {$request->user()->name} on ".now('Asia/Manila')->format('M d, Y · g:i A');
                if ($reason !== '') {
                    $note .= ": {$reason}";
                }

                $beforeRfp = $rfp->only(['status', 'notes']);
                $rfp->update([
                    'status' => 'Rejected',
                    'notes' => trim(($rfp->notes ? $rfp->notes."\n" : '').$note),
                ]);
                UserActivityLogger::record(
                    module: 'RFP',
                    action: 'rfp.rejected',
                    description: 'Rejected Payment Request '.($rfp->request_series_code ?: $rfp->rfp_number).' (batch rejection).',
                    subject: $rfp,
                    subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
                    beforeState: ['status' => $beforeRfp['status']],
                    afterState: ['status' => 'Rejected', 'reason' => $reason !== '' ? $reason : null],
                    undoHandler: 'undo_rfp_state',
                    undoPayload: ['rfp_id' => $rfp->id, 'before' => $beforeRfp],
                    actor: $request->user(),
                    request: $request,
                    paymentRequestId: $rfp->id,
                );

                $rejectedCount++;
                $rejectedSeries[] = $rfp->request_series_code ?: $rfp->rfp_number;
            }
        });

        if ($rejectedCount === 0) {
            return back()->with('error', 'No eligible requests awaiting approval were rejected.');
        }

        $list = implode(', ', array_slice($rejectedSeries, 0, 3));
        if (count($rejectedSeries) > 3) {
            $list .= ' and '.(count($rejectedSeries) - 3).' more';
        }

        return back()->with('success', "{$rejectedCount} payment request(s) rejected ({$list}).");
    }

    public function decideShortPayment(Request $request, PaymentRequest $rfp)
    {
        abort_unless($request->user()->status === 'active', 403);
        $this->ensureRfpVisible($rfp, $request->user());
        abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer requests are view-only for the destination area.');
        if (! $request->user()->isLTOSupervisor() && ! $request->user()->isITAdmin()) {
            return back()->with('error', 'Only LTO Supervisors or ITAdmin can confirm short payment decisions.');
        }

        $conflict = app(RequestActivityLock::class)->checkRequest($rfp, $request->user());
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            $msg = "Another user ({$otherUser}) is currently {$otherAction} on this request. Please wait until they finish.";
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['error' => $msg], 422);
            }
            return back()->with('error', $msg);
        }

        $validated = $request->validate([
            'decision' => ['required', 'string', Rule::in(['allowed', 'none'])],
            'notes' => 'nullable|string|max:500',
        ]);

        $decision = $validated['decision'];
        $decisionLabel = $decision === 'allowed' ? 'Short payment(s) to be made' : 'No more short payments to be made';

        $beforeDecision = $rfp->only(['short_payment_decision', 'short_payment_decided_by', 'short_payment_decided_at', 'short_payment_decision_notes', 'notes']);
        $rfp->update([
            'short_payment_decision' => $decision,
            'short_payment_decided_by' => $request->user()->id,
            'short_payment_decided_at' => now(),
            'short_payment_decision_notes' => $validated['notes'] ?? null,
            'notes' => trim(($rfp->notes ? $rfp->notes."\n" : '')."Short payment decision: {$decisionLabel} by {$request->user()->name} on ".now('Asia/Manila')->format('M d, Y · g:i A')),
        ]);
        UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.short_payment_decision',
            description: "Confirmed short payment decision ({$decisionLabel}) on ".($rfp->request_series_code ?: $rfp->rfp_number).'.',
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            beforeState: ['short_payment_decision' => $beforeDecision['short_payment_decision']],
            afterState: ['short_payment_decision' => $decision],
            undoHandler: 'undo_rfp_state',
            undoPayload: ['rfp_id' => $rfp->id, 'before' => $beforeDecision],
            actor: $request->user(),
            request: $request,
            paymentRequestId: $rfp->id,
        );

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Short payment decision confirmed: {$decisionLabel}.",
                'decision' => $decision,
            ]);
        }

        return back()->with('success', "Short payment decision confirmed: {$decisionLabel}.");
    }

    public function markPaid(Request $request, PaymentRequest $rfp)
    {
        abort_unless($request->user()->status === 'active', 403);
        $this->ensureRfpVisible($rfp, $request->user());
        abort_if($rfp->isDestinationReturnedTransferFor($request->user()), 403, 'Returned transfer requests are view-only for the destination area.');

        $conflict = app(RequestActivityLock::class)->checkRequest($rfp, $request->user());
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            $msg = "Another user ({$otherUser}) is currently {$otherAction} on this request. Please wait until they finish.";
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['error' => $msg], 422);
            }
            return back()->with('error', $msg);
        }

        $completionLabel = $rfp->request_type === self::TYPES[1] ? 'Accomplished' : 'Paid';

        if (in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Cancelled', 'Finished', 'Rejected'], true)) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['error' => "Request cannot be marked as {$completionLabel} when {$rfp->status}."], 422);
            }

            return back()->with('error', "Request cannot be marked as {$completionLabel} when {$rfp->status}.");
        }

        DB::transaction(function () use ($rfp, $request, $completionLabel) {
            $current = PaymentRequest::query()->lockForUpdate()->findOrFail($rfp->id);
            $this->ensureRfpVisible($current, $request->user());
            $beforePaidRfp = $current->only(['status', 'notes']);
            $beforePaidVehicles = [];
            $current->update([
                'status' => 'Paid',
                'notes' => trim(($current->notes ? $current->notes."\n" : '').'Marked as '.$completionLabel.' by '.$request->user()->name.' on '.now('Asia/Manila')->format('M d, Y · g:i A')),
            ]);

            if ($current->request_type === self::TYPES[1]) {
                $records = $this->workflow->shortPaymentRecords($current, $request->user())
                    ->with(['paymentRequestItems.registrationDocuments', 'paymentRequestItems.paymentRequest'])
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($records as $record) {
                    $beforePaidVehicles[$record->id] = $record->only(['status', 'short_payment_status', 'updated_by']);
                    $recordUpdates = [
                        'short_payment_status' => 'Paid',
                        'updated_by' => $request->user()->id,
                    ];
                    $regRfp = $record->confirmedRegistrationItem()?->paymentRequest;
                    if ($regRfp && in_array($regRfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                        $recordUpdates['status'] = $record->registrationRequirementsComplete()
                            ? 'Registered'
                            : ($regRfp->status === 'Closed' ? 'Closed' : 'Under Registration');
                    } elseif (in_array(strtoupper(trim((string) $record->status)), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)) {
                        $recordUpdates['status'] = 'Under Registration';
                    }
                    $record->update($recordUpdates);
                }
            } else {
                foreach ($current->items as $item) {
                    if ($item->record && strtoupper(trim((string) $item->record->status)) === 'FUNDS REQUESTED') {
                        $beforePaidVehicles[$item->record->id] = $item->record->only(['status', 'updated_by']);
                        $item->record->update([
                            'status' => 'Under Registration',
                            'updated_by' => $request->user()->id,
                        ]);
                    }
                }
            }

            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.paid',
                description: 'Marked request '.($current->request_series_code ?: $current->rfp_number)." as {$completionLabel}.",
                subject: $current,
                subjectLabel: $current->request_series_code ?: $current->rfp_number,
                beforeState: ['status' => $beforePaidRfp['status']],
                afterState: ['status' => 'Paid'],
                undoHandler: 'undo_rfp_state',
                undoPayload: ['rfp_id' => $current->id, 'before' => $beforePaidRfp, 'vehicles' => $beforePaidVehicles],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Payment Request {$rfp->rfp_number} marked as {$completionLabel}.",
                'status' => 'Paid',
                'display_status' => $rfp->fresh()->displayStatus(),
            ]);
        }

        return back()->with('success', "Payment Request {$rfp->rfp_number} marked as {$completionLabel}.");
    }

    private function validateComposerPayeeForFromArea(array $values): void
    {
        $fromArea = $values['from_region'] ?? '';
        foreach (array_keys(RfpRates::all()) as $area) {
            if (($values['from_department'] ?? null) === 'LTO '.$area.' Department') {
                $fromArea = $area;
                break;
            }
        }

        if (! in_array($values['check_pay_to'] ?? null, RfpRates::composerPayeesForArea($fromArea, $values['brand'] ?? null), true)) {
            throw ValidationException::withMessages([
                'check_pay_to' => 'Choose a payee available for the selected From area.',
            ]);
        }
    }

    private function validateHeader(Request $request, array $extra, bool $requireConvenienceFee = false): array
    {
        $areaInput = $request->input('from_region', '');
        $area = is_string($areaInput) ? RfpRates::canonicalArea($areaInput) : '';
        if (is_string($areaInput)) {
            $request->merge(['from_region' => $area]);
        }
        if ($request->has('check_pay_to') && is_string($request->input('check_pay_to'))) {
            $canonicalPayee = RfpRates::canonicalPayee($request->input('check_pay_to'), $area);
            if ($canonicalPayee) {
                $request->merge(['check_pay_to' => $canonicalPayee]);
            }
        }
        $isRehistroPayee = is_string($request->input('check_pay_to'))
            && RfpRates::isThirdPartyPayee($request->input('check_pay_to'), array_key_exists($area, RfpRates::all()) ? $area : '', is_string($request->input('brand')) ? $request->input('brand') : null);
        if ($isRehistroPayee && $request->input('request_type') === self::TYPES[0] && ! $requireConvenienceFee && $request->has('record_ids') && ! $request->has('convenience_fee')) {
            $firstUnit = $this->workflow->visibleRecords($request->user())->whereKey((array) $request->input('record_ids', []))->orderBy('id')->first();
            $schedule = $firstUnit ? \App\Services\ThirdPartyFeeSchedule::forVehicle($firstUnit, $request->input('check_pay_to')) : [];
            $defaultAreaConvenienceFee = number_format((float) ($schedule['convenience_fee'] ?? RfpRates::forArea($area)['convenience_fee'] ?? 60.00), 2, '.', '');
            $request->merge(['convenience_fee' => $defaultAreaConvenienceFee]);
        }
        $usesRequestConvenienceFee = $isRehistroPayee
            ? ($requireConvenienceFee || $request->has('convenience_fee'))
            : (isset($extra['registration_plate_request_composer']) && $request->input('request_type') === self::TYPES[0]
                && $request->boolean('registration_plate_request_composer') && $request->filled('convenience_fee'));
        if (! $isRehistroPayee) {
            $request->merge(['registration_fees' => []]);
        }
        if ($request->input('request_type') === self::TYPES[1] && is_array($request->input('short_payments'))) {
            $filteredShortPayments = array_values(array_filter(
                $request->input('short_payments'),
                function ($row): bool {
                    if (! is_array($row)) {
                        return true;
                    }

                    return trim((string) ($row['item_name'] ?? '')) !== ''
                        || trim((string) ($row['amount'] ?? '')) !== ''
                        || trim((string) ($row['plate_number'] ?? '')) !== ''
                        || trim((string) ($row['item_description'] ?? '')) !== '';
                }
            ));
            $request->merge(['short_payments' => $filteredShortPayments]);
        }
        $validated = $request->validate([
            'request_type' => ['required', 'string', Rule::in(self::TYPES)],
            'from_region' => ['required', 'string', Rule::in(array_keys(RfpRates::all()))],
            'from_department' => ['nullable', 'string', Rule::in(array_map(fn ($area) => 'LTO '.$area.' Department', array_keys(RfpRates::all())))],
            'brand' => 'required|string|max:80|regex:/^[\pL\pN][\pL\pN &.()\/-]*$/u',
            'requested_date' => 'nullable|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2099-12-31',
            'request_series_code' => 'nullable|string|max:120',
            'to_department' => 'nullable|string|max:120',
            'batch_no' => 'nullable|string|max:100',
            'payment_mode' => ['required', Rule::in(['Check', 'Petty Cash'])],
            'check_pay_to' => ['required', Rule::in(RfpRates::payees($area))],
            'convenience_fee' => $usesRequestConvenienceFee
                ? ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/'] : 'exclude',
            'service_fee' => 'exclude',
            'purpose' => 'nullable|string|max:2000',
            'liaison_officer' => 'nullable|string|max:255',
            'payment_channel' => 'nullable|string|max:255',
            'prepared_by' => 'nullable|string|max:255',
            'checked_by' => 'nullable|string|max:255',
            'requesting_approver' => 'nullable|string|max:255',
            'finance_approver' => 'nullable|string|max:255',
            'registration_fees' => 'nullable|array|max:1000',
            'registration_fees.*' => 'array:lto_fee,pnp_fee,misc_fee,pnp_sop,lto_sop,service_fee,convenience_fee',
            ...collect(['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'service_fee', 'convenience_fee'])->mapWithKeys(fn ($field) => ['registration_fees.*.'.$field => 'sometimes|required|numeric|decimal:0,2|min:0|max:99999999.99'])->all(),
            ...$extra,
        ]);
        if (($request->user()->isLTOStaff() || $request->user()->isLTOSupervisor() || ! $request->user()->hasAllAreaAccess())
            && ! $request->user()->canAccessArea($validated['from_region'])) {
            throw ValidationException::withMessages(['from_region' => 'The request area must match the valid area assigned to your account.']);
        }
        $expectedFromDepartment = 'LTO '.($request->user()->assignedArea() ?? $validated['from_region']).' Department';
        if (isset($validated['from_department']) && $validated['from_department'] !== $expectedFromDepartment) {
            throw ValidationException::withMessages(['from_department' => 'The From department must match your assigned area.']);
        }
        $validated['from_department'] = $expectedFromDepartment;
        $validated['registration_fees'] = array_map(
            fn ($fees) => array_intersect_key($fees, ['convenience_fee' => true]),
            $validated['registration_fees'] ?? []
        );
        $validated['brand'] = strtoupper(trim($validated['brand']));
        if (array_key_exists('convenience_fee', $validated)) {
            $validated['convenience_fee'] = number_format((float) $validated['convenience_fee'], 2, '.', '');
        }
        $validated['requested_date'] = $validated['requested_date'] ?? RfpSeries::date()->format('Y-m-d');
        if (isset($validated['request_series_code']) && trim($validated['request_series_code']) !== '') {
            $validated['request_series_code'] = RfpSeries::validateCode($validated['request_series_code'], $validated['brand'], $validated['from_region'], $validated['requested_date']);
        }
        if (isset($validated['short_payments'])) {
            $selectedIds = array_map('intval', $validated['record_ids']);
            $isPlateRequestComposer = $request->boolean('registration_plate_request_composer');
            $vehicleRequestSlots = [];
            foreach ($validated['short_payments'] as $key => &$shortPayment) {
                $recordId = (int) ($shortPayment['lto_record_id'] ?? (count($selectedIds) === 1 ? $selectedIds[0] : 0));
                if (! in_array($recordId, $selectedIds, true)) {
                    throw ValidationException::withMessages(["short_payments.{$key}.lto_record_id" => 'Choose one of the selected vehicles for this short payment.']);
                }
                if ($isPlateRequestComposer && $request->input('request_type') !== self::TYPES[0]) {
                    throw ValidationException::withMessages(['registration_plate_request_composer' => 'Plate request rows are only available for registration requests.']);
                }
                $requestSlot = match ($shortPayment['item_name'] ?? '') {
                    'Regular Plate Request', 'Special Plate Request' => 'plate',
                    'Balance Plate' => 'balance_plate',
                    'Penalty' => 'penalty',
                    default => null,
                };
                if ($requestSlot !== null) {
                    if (! empty($vehicleRequestSlots[$recordId][$requestSlot])) {
                        $slotError = match ($requestSlot) {
                            'plate' => 'Each vehicle can only have either a Plate Ending or Special Plate request (not both).',
                            'balance_plate' => 'Balance Plate can only be added once per vehicle.',
                            'penalty' => 'Penalty can only be added once per vehicle.',
                        };
                        throw ValidationException::withMessages(["short_payments.{$key}.item_name" => $slotError]);
                    }
                    $vehicleRequestSlots[$recordId][$requestSlot] = true;
                }
                $shortPayment['lto_record_id'] = $recordId;
                $plate = trim((string) ($shortPayment['plate_number'] ?? ''));
                if ($plate !== '' && $shortPayment['item_name'] === 'Regular Plate Request' && ! preg_match('/^[0-9]$/', $plate)) {
                    throw ValidationException::withMessages(["short_payments.{$key}.plate_number" => 'Enter one plate-ending digit from 0 to 9 for a regular plate request.']);
                }
                if ($shortPayment['item_name'] === 'Plate Ending' && ($plate === '' || mb_strlen($plate) > 30 || ! preg_match('/^[\pL\pN][\pL\pN -]*$/u', $plate))) {
                    throw ValidationException::withMessages(["short_payments.{$key}.plate_number" => 'Enter a valid plate number.']);
                }
                if ($isPlateRequestComposer && in_array($shortPayment['item_name'], ['Regular Plate Request', 'Special Plate Request'], true)) {
                    $shortPayment['item_description'] = $shortPayment['item_name'];
                }
                $shortPayment['item_description'] = $this->clean($shortPayment['item_description'] ?? '') ?: $shortPayment['item_name'];
                $shortPayment['amount'] = number_format((float) $shortPayment['amount'], 2, '.', '');
                $shortPayment['plate_number'] = in_array($shortPayment['item_name'], ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'], true)
                    ? trim((string) ($shortPayment['plate_number'] ?? '')) : null;
            }
            unset($shortPayment);
        }

        return $validated;
    }

    private function shortPaymentRules(Request $request, bool $requireRows): array
    {
        $isShortPayment = $request->input('request_type') === self::TYPES[1];
        $isPlateRequestComposer = $request->boolean('registration_plate_request_composer');

        return [
            'short_payments' => (($isShortPayment && $requireRows) ? 'required' : 'sometimes').'|array|min:'.($isShortPayment ? '1' : '0').'|max:1000',
            'short_payments.*' => 'required|array:lto_record_id,item_name,item_description,amount,plate_number,plate_ending_rule,percentage',
            // The percentage type remains accepted for older request forms.
            'short_payments.*.item_name' => ['required', 'string', Rule::in($isShortPayment
                ? ['MVUC Fees', 'Penalty Fees', 'Fees & Penalties', 'Plate Ending', 'Additional Registration Percentage', 'Regular Plate Request', 'Special Plate Request', 'Balance Plate', 'Penalty']
                : ($isPlateRequestComposer
                    ? ['Regular Plate Request', 'Special Plate Request', 'Balance Plate', 'Penalty']
                    : ['Fees & Penalties', 'Plate Ending', 'Regular Plate Request', 'Special Plate Request', 'Balance Plate', 'Penalty']))],
            'short_payments.*.item_description' => 'nullable|string|max:255',
            'short_payments.*.amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'short_payments.*.lto_record_id' => 'nullable|integer|min:1',
            'short_payments.*.plate_number' => $isPlateRequestComposer
                ? ['nullable', 'string', 'max:255']
                : ['nullable', 'required_if:short_payments.*.item_name,Plate Ending', 'string', 'max:255'],
            'short_payments.*.plate_ending_rule' => 'nullable|string|max:100',
            'short_payments.*.percentage' => 'nullable|numeric|min:0|max:1000',
        ];
    }

    private function saveRequest(array $data, array $items, Request $request, ?array $rate = null): PaymentRequest
    {
        $rate ??= RfpRates::forArea($data['from_region']);
        $rate['from_department'] = $data['from_department'] ?? $rate['from_department'] ?? 'LTO '.$data['from_region'].' Department';
        $rate['to_department'] = $data['to_department'] ?? 'Finance Department';
        $rate['branch'] = $data['branch'] ?? collect($items)->pluck('unit_snapshot.branch')->filter()->unique()->implode(', ');
        if (collect($items)->contains(fn ($item) => (float) $item['amount'] <= 0 || (float) $item['amount'] > 99999999.99)) {
            throw ValidationException::withMessages(['items' => 'Each account amount must be between PHP 0.01 and PHP 99,999,999.99.']);
        }
        $isPerVehicleConvenience = ($rate['convenience_fee_mode'] ?? null) === 'vehicle';
        $convenienceFee = $isPerVehicleConvenience ? 0 : (int) round((float) ($data['convenience_fee'] ?? 0) * 100);
        $cents = array_sum(array_map(fn ($item) => (int) round((float) $item['amount'] * 100), $items)) + $convenienceFee;
        if (! $isPerVehicleConvenience && array_key_exists('convenience_fee', $data)) {
            $rate['convenience_fee_mode'] = 'request';
        }
        if ($cents <= 0 || $cents > 999999999999) {
            throw ValidationException::withMessages(['items' => 'The total amount must be positive and within PHP 9,999,999,999.99.']);
        }
        $requestedSeries = $data['request_series_code'] ?? null;
        $isCustomSeries = trim((string) $requestedSeries) !== '';
        $attributes = [];
        foreach (['request_type', 'from_region', 'brand', 'requested_date', 'batch_no', 'payment_mode', 'check_pay_to',
            'purpose', 'liaison_officer', 'payment_channel', 'prepared_by', 'checked_by', 'requesting_approver', 'finance_approver', 'source_reference'] as $field) {
            $attributes[$field] = isset($data[$field]) ? $this->clean($data[$field]) : null;
        }
        if (! empty($data['source_rfp_id'])) {
            $attributes['source_rfp_id'] = (int) $data['source_rfp_id'];
        }
        if ($data['request_type'] === self::TYPES[0] && in_array($data['short_payment_decision'] ?? null, ['allowed', 'none'], true)) {
            $attributes['short_payment_decision'] = $data['short_payment_decision'];
            $attributes['short_payment_decided_by'] = $request->user()->id;
            $attributes['short_payment_decided_at'] = now();
        }
        $attributes['purpose'] = $attributes['purpose'] ?: (count($items).' vehicle(s) '.$data['brand'].' - '.($data['request_type'] === self::TYPES[1] ? 'Short payment' : 'LTO registration, PNP and miscellaneous fees'));
        $attributes['liaison_officer'] ??= $rate['liaison'];
        $attributes['payment_channel'] ??= $rate['payment_channel'];
        $attributes['prepared_by'] ??= $request->user()->name;
        $initialStatus = PaymentRequest::STATUS_FOR_APPROVAL;

        $rfp = null;
        for ($attempt = 1; $attempt <= RfpSeries::TRANSACTION_ATTEMPTS; $attempt++) {
            $series = RfpSeries::reserveCode($requestedSeries, $data['brand'], $data['from_region'], $data['requested_date']);
            $rfpNumber = RfpSeries::number($data['requested_date']);
            try {
                $rfp = DB::transaction(function () use ($attributes, $rfpNumber, $series, $cents, $convenienceFee, $rate, $initialStatus, $request, $items) {
                    $created = PaymentRequest::create([...$attributes,
                        'rfp_number' => $rfpNumber,
                        'request_series_code' => $series,
                        'total_amount' => number_format($cents / 100, 2, '.', ''),
                        'amount_in_words' => RfpRates::amountInWords(number_format($cents / 100, 2, '.', '')),
                        'convenience_fee' => number_format($convenienceFee / 100, 2, '.', ''),
                        'rate_snapshot' => $rate,
                        'status' => $initialStatus,
                        'requested_by' => $request->user()->id,
                    ]);
                    $created->items()->createMany($items);

                    return $created;
                });
                break;
            } catch (QueryException $exception) {
                if (! RfpSeries::isDuplicateKeyException($exception)) {
                    throw $exception;
                }
                if ($isCustomSeries && RfpSeries::exists($series)) {
                    throw ValidationException::withMessages([
                        'request_series_code' => 'This request series code is already in use. Choose another series number.',
                    ]);
                }
                if ($attempt === RfpSeries::TRANSACTION_ATTEMPTS) {
                    throw ValidationException::withMessages([
                        'request_series_code' => 'Unable to reserve a unique request series code due to concurrent requests. Please try again.',
                    ]);
                }
            }
        }

        return $rfp;
    }

    private function importOptions(): array
    {
        $areaRates = RfpRates::all();
        $user = auth()->user();
        $accessible = ($user && $user->usesAreaCheckboxes()) ? $user->accessibleAreas() : array_keys($areaRates);
        $regions = array_values(array_intersect(array_keys($areaRates), $accessible));
        $assignedArea = ($user && ($user->isLTOStaff() || $user->isLTOSupervisor())) ? ($user->assignedArea() ?? ($regions[0] ?? null)) : ($regions[0] ?? null);
        $payeesByArea = collect($regions)
            ->mapWithKeys(fn (string $area) => [$area => RfpRates::payees($area)])
            ->all();
        $thirdPartyPayeesByArea = collect($regions)
            ->mapWithKeys(fn (string $area) => [$area => RfpRates::thirdPartyPayees($area)])
            ->all();

        return [
            'areaRates' => $areaRates,
            'regions' => $regions,
            'brands' => LtoReferenceOption::optionsFor('brand'),
            'processors' => RfpRates::payees($assignedArea ?: 'NCR'),
            'payeesByArea' => $payeesByArea,
            'thirdPartyPayeesByArea' => $thirdPartyPayeesByArea,
        ];
    }

    private function eligibleRecords(string $type)
    {
        return $this->workflow->eligibleRecords($type, auth()->user());
    }

    private function areaAliases(string $area): array
    {
        return $this->workflow->areaAliases($area);
    }

    private function vehicleSnapshot(LtoRecord $record): array
    {
        $values = $record->only([...self::UNIT_FIELDS, ...self::YANA_SNAPSHOT_FIELDS]);
        $values['release_date'] = $record->release_date?->format('Y-m-d');

        return collect($values)->map(fn ($value) => $value === null ? null : $this->clean((string) $value))->all();
    }

    private function clean(string $value): string
    {
        return trim(preg_replace('/[ \t]+/', ' ', preg_replace('/\bLTMS\b/i', '', $value)));
    }

    private function sanitizeOldInput(Request $request): void
    {
        $old = $request->session()->getOldInput();
        foreach ($old as $key => $value) {
            if (! in_array($key, ['record_ids', 'items', 'short_payments'], true) && ! is_scalar($value) && $value !== null) {
                unset($old[$key]);
            }
        }
        if (isset($old['record_ids'])) {
            $old['record_ids'] = array_values(array_filter(is_array($old['record_ids']) ? $old['record_ids'] : [], 'is_scalar'));
        }
        if (isset($old['items'])) {
            $old['items'] = array_values(array_map(function ($item) {
                if (! is_array($item)) {
                    return [];
                }
                foreach ($item as $key => $value) {
                    if ($key === 'unit_snapshot' && is_array($value)) {
                        $item[$key] = array_filter($value, fn ($entry) => is_scalar($entry) || $entry === null);
                    } elseif (! is_scalar($value) && $value !== null) {
                        unset($item[$key]);
                    }
                }

                return $item;
            }, is_array($old['items']) ? $old['items'] : [[]]));
        }
        if (isset($old['short_payments']) && is_array($old['short_payments'])) {
            $old['short_payments'] = array_values(array_map(function ($item) {
                if (! is_array($item)) {
                    return [];
                }
                foreach ($item as $key => $value) {
                    if (! is_scalar($value) && $value !== null) {
                        unset($item[$key]);
                    }
                }

                return $item;
            }, $old['short_payments']));
        }
        $request->session()->put('_old_input', $old);
    }

    private function ensureRfpVisible(PaymentRequest $rfp, $user, bool $allowReturnedTransferOriginView = false): void
    {
        $visible = $this->workflow->visibleRequests($user)->whereKey($rfp->id)->exists();
        if (! $visible && $allowReturnedTransferOriginView && $user instanceof User) {
            $visible = $this->workflow->canViewReturnedTransferRfp($rfp, $user);
        }
        abort_unless($visible, 403, 'Unauthorized access to this payment request.');
    }
}
