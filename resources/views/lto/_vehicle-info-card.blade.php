@unless($record->wasImportedClosed())
<div class="table-card" style="padding: 24px;@if($isDealerOrCncViewer ?? false) margin-bottom: 20px;@endif">
    <div class="vehicle-form-layout vehicle-form-single-col" style="margin-bottom: 0;">
        <div class="vehicle-details-container">
            <h3 class="vehicle-section-title" style="margin-bottom: 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
                <span>Vehicle Information</span>
                @if(auth()->user()->can('view-area-transfers'))
                    @include('transfers._pending-badge', ['target' => $record])
                    @include('transfers._transferred-badge', ['target' => $record])
                @endif
            </h3>
            <dl class="vehicle-details-grid">
                <div class="vehicle-detail-card">
                    <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">BRAND</dt>
                    <dd style="margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow-wrap: anywhere;">{{ filled($record->brand) ? $record->brand : '-' }}<x-vehicle-field-edit-history field="brand" :history-details="$fieldEditHistories['brand'] ?? []" /></dd>
                </div>
                @foreach(\App\Support\VehicleFields::definitions() as $field => $definition)
                    @php
                        $value = $record->{$field};
                        if ($value instanceof \DateTimeInterface) {
                            $value = $value->format('Y-m-d');
                        } elseif ($field === 'cs_no' && filled($value)) {
                            $value = mb_strtoupper((string) $value, 'UTF-8');
                        }
                    @endphp
                    <div class="vehicle-detail-card">
                        <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">{{ $definition['label'] }}</dt>
                        <dd data-registration-field="{{ $field }}" style="margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow-wrap: anywhere; @if(in_array($field, ['cs_no', 'engine_no', 'chassis_no'], true)) font-family: monospace; @endif">{{ filled($value) ? $value : '-' }}<x-accepted-document-mismatch :field="$field" :accepted-fields="$acceptedMismatchFields ?? []" :mismatch-details="$acceptedMismatchDetails[$field] ?? []" :ignore-url="(auth()->user()?->can('edit-vehicle-records') && !$record->isDestinationReturnedTransferViewer(auth()->user())) ? route('lto.accepted-mismatch.ignore', $record) : null" /><x-vehicle-field-edit-history :field="$field" :history-details="$fieldEditHistories[$field] ?? []" /></dd>
                    </div>
                    @if(!$isCncVehicleViewer && (!auth()->user()->isLtoUser() || ($record->hasReturnedTransfer() && !($hasRequestSection ?? false))) && $field === 'plate_assignment' && $record->shouldShowPhysicalPlate($vehicleDisplayStatus ?? null))
                        <div class="vehicle-detail-card">
                            <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">Physical Plate</dt>
                            <dd style="margin: 0; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 14px; font-weight: 600; color: #0f172a;">
                                @include('components.physical-plate-confirmation', ['plateRecord' => $record, 'allowPlateUpdate' => !$record->isReadOnlyReturnedTransferFor(auth()->user())])
                                <x-vehicle-field-edit-history field="has_physical_plate" :history-details="$fieldEditHistories['has_physical_plate'] ?? []" />
                            </dd>
                        </div>
                        <div class="vehicle-detail-card">
                            <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">Original CR Copy</dt>
                            <dd style="margin: 0; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 14px; font-weight: 600; color: #0f172a;">
                                @include('components.original-cr-confirmation', ['crRecord' => $record, 'allowCrUpdate' => !$record->isReadOnlyReturnedTransferFor(auth()->user())])
                                <x-vehicle-field-edit-history field="has_original_cr" :history-details="$fieldEditHistories['has_original_cr'] ?? []" />
                            </dd>
                        </div>
                    @endif
                @endforeach
                @foreach($vehiclePlateRequests as $plateRequest)
                    @php
                        $requestedPlate = trim((string) ($plateRequest['plate_number'] ?? ''));
                    @endphp
                    <div class="vehicle-detail-card">
                        <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">{{ $plateRequest['item_name'] }}</dt>
                        <dd style="margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow-wrap: anywhere;">
                            {{ $requestedPlate ?: '-' }}
                            @if(($plateRequest['item_name'] ?? '') === 'Regular Plate Request' && $requestedPlate !== '')
                                <div style="font-size:11px;color:#64748b;font-weight:500;">Plate Ending Number is: {{ substr(preg_replace('/\s+/', '', $requestedPlate), -1) }}</div>
                            @endif
                            @if($canViewRequestFees)
                                <div style="font-size:11px;color:#64748b;font-weight:500;">Amount: ₱{{ number_format((float) ($plateRequest['amount'] ?? 0), 2) }}</div>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </div>
</div>
@endunless
