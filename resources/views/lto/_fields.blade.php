@php
    $requiredFields = ['branch', 'region', 'model', 'cs_no', 'customer', 'yana_status'];
    $normalizedBrand = \App\Support\VehicleBrands::normalize(old('brand', $record->brand ?? auth()->user()->brand));
    $selectedBrand = $brands->contains($normalizedBrand) ? $normalizedBrand : '';
    $selectedModel = trim((string) old('model', $record->model ?? ''));
    $selectedColor = trim((string) old('color', $record->color ?? ''));
    $selectedRegion = \App\Support\VehicleFields::normalizeRegion(old('region', $record->region ?? auth()->user()->region)) ?? '';
    $modelsByBrand = \App\Support\VehicleBrands::modelsByBrand($brands, $selectedBrand, $selectedModel, $selectedColor);
    foreach ($modelsByBrand as $brand => $modelItems) {
        $modelsByBrand[$brand] = array_values(array_filter($modelItems, fn ($item) => $item['name'] !== $brand.' Standard Model'));
    }
    $availableModels = $selectedBrand !== '' ? ($modelsByBrand[$selectedBrand] ?? []) : [];
    $manualModel = $selectedBrand !== '' && $availableModels === [];
    $selectedModelEntry = collect($availableModels)->first(fn ($item) => strcasecmp($item['name'], $selectedModel) === 0);
    $availableColors = $selectedModelEntry['colors'] ?? [];
    $manualColor = $selectedBrand !== '' && $availableColors === [] && ($manualModel || $selectedModel !== '');
    $locationRegions = $locationRegions ?? \App\Support\VehicleFields::areaBranches();
    if (auth()->user()->usesAreaCheckboxes()) {
        $accessibleAreas = auth()->user()->accessibleAreas();
        $locationRegions = array_values(array_unique(array_filter([...$accessibleAreas, isset($record) ? $record->region : null])));
        if ($selectedRegion === '' || ! in_array($selectedRegion, $locationRegions, true)) {
            $selectedRegion = $accessibleAreas[0] ?? '';
        }
    }
    $branchCatalog = array_values(array_filter($branchCatalog ?? \App\Support\VehicleBranches::entries(), fn ($entry) => in_array($entry['region'], $locationRegions, true)));
@endphp

@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/vehicle-form.css') }}?v={{ filemtime(public_path('css/vehicle-form.css')) }}">
    @endpush
    @push('scripts')
        <script src="{{ asset('js/vehicle-brand-picker.js') }}?v={{ filemtime(public_path('js/vehicle-brand-picker.js')) }}" defer></script>
    @endpush
@endonce

<div class="vehicle-form-layout" data-brand-picker data-brand-models="{{ json_encode($modelsByBrand) }}" data-branch-catalog="{{ json_encode($branchCatalog) }}">
    @if($showPhysicalPlateEditor ?? false)
        <div style="min-width: 0;">
    @endif
    <div class="vehicle-brand-container">
        <h3 class="vehicle-section-title">Brand &amp; Model</h3>

        <div class="vehicle-brand-field">
            <label for="vehicle_brand" class="vehicle-brand-label">BRAND <span aria-hidden="true">*</span></label>
            <select id="vehicle_brand" name="brand" class="form-control" data-brand-select required
                @if($errors->has('brand')) aria-invalid="true" aria-describedby="vehicle_brand_error" @endif>
                <option value="" @selected($selectedBrand === '')>Select a brand</option>
                @foreach($brands as $brand)
                    <option value="{{ $brand }}" @selected($selectedBrand === $brand)>{{ $brand === 'ICAR' ? 'iCAR' : $brand }}</option>
                @endforeach
            </select>
            @error('brand')
                <p id="vehicle_brand_error" class="vehicle-field-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="vehicle-model-field">
            <label for="{{ $manualModel ? 'vehicle_model_manual' : 'vehicle_model' }}" class="vehicle-brand-label" data-model-label>MODEL <span aria-hidden="true">*</span></label>
            <select id="vehicle_model" name="model" class="form-control" data-model-select @if($manualModel) hidden disabled @else required @endif
                @if($errors->has('model')) aria-invalid="true" aria-describedby="vehicle_model_error" @endif>
                <option value="" @selected(!$selectedModelEntry)>
                    {{ $selectedBrand !== '' ? 'Select a model' : 'Select a brand first' }}
                </option>
                @foreach($availableModels as $modelItem)
                    <option value="{{ $modelItem['name'] }}"
                        @selected(strcasecmp($selectedModel, $modelItem['name']) === 0)>{{ $modelItem['name'] }}</option>
                @endforeach
            </select>
            <input type="text" id="vehicle_model_manual" name="model" class="form-control" data-model-manual
                value="{{ $selectedModel }}" maxlength="255" placeholder="Enter model"
                @if($manualModel) required @else hidden disabled @endif
                @if($errors->has('model')) aria-invalid="true" aria-describedby="vehicle_model_error" @endif>
            @error('model')
                <p id="vehicle_model_error" class="vehicle-field-error">{{ $message }}</p>
            @enderror
        </div>

        <div class="vehicle-color-field">
            <label for="{{ $manualColor ? 'vehicle_color_manual' : 'vehicle_color' }}" class="vehicle-brand-label" data-color-label>COLOR</label>
            <select id="vehicle_color" name="color" class="form-control" data-color-select
                @if($manualColor) hidden disabled @endif
                @if($errors->has('color')) aria-invalid="true" aria-describedby="vehicle_color_error" @endif>
                <option value="" @selected($selectedColor === '')>
                    {{ $selectedModelEntry ? 'Select a color' : 'Select a model first' }}
                </option>
                @foreach($availableColors as $colorItem)
                    <option value="{{ $colorItem['name'] }}"
                        @selected(strcasecmp($selectedColor, $colorItem['name']) === 0)>{{ $colorItem['name'] }}</option>
                @endforeach
            </select>
            <input type="text" id="vehicle_color_manual" name="color" class="form-control" data-color-manual
                value="{{ $selectedColor }}" maxlength="255" placeholder="Enter color"
                @unless($manualColor) hidden disabled @endunless
                @if($errors->has('color')) aria-invalid="true" aria-describedby="vehicle_color_error" @endif>
            @error('color')
                <p id="vehicle_color_error" class="vehicle-field-error">{{ $message }}</p>
            @enderror
        </div>

    </div>

    @if($showPhysicalPlateEditor ?? false)
            @yield('physicalPlateEditor')
        </div>
    @endif

    <div class="vehicle-details-container">
        <h3 class="vehicle-section-title">Vehicle Information</h3>
        <div class="vehicle-fields-grid">
            @foreach(\App\Support\VehicleFields::definitions() as $field => $definition)
                @continue(in_array($field, ['model', 'color'], true))
                @php
                    if (isset($record)) {
                        $value = $record->{$field};
                    } elseif ($field === 'branch') {
                        $userBranch = \App\Support\VehicleFields::normalizeBranch(auth()->user()->branch ?? '');
                        $value = collect($branchCatalog)->first(fn ($entry) => strcasecmp($entry['branch'], (string) $userBranch) === 0)['branch'] ?? null;
                    } elseif ($field === 'region') {
                        $value = $selectedRegion !== ''
                            ? $selectedRegion
                            : (\App\Support\VehicleFields::normalizeRegion(auth()->user()->assignedArea() ?? (auth()->user()->accessibleAreas()[0] ?? '')) ?? '');
                    } else {
                        $value = null;
                    }
                    if ($field === 'yana_status' && !isset($record)) {
                        $value = 'For Request';
                    }
                    if ($value instanceof \DateTimeInterface) {
                        $value = $value->format('Y-m-d');
                    }
                    $required = in_array($field, $requiredFields, true);
                    $currentValue = old($field, $value);
                    if ($field === 'region' && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor()) && auth()->user()->assignedArea() !== null) {
                        $currentValue = auth()->user()->assignedArea();
                    }
                @endphp
                <div @class(['vehicle-field-span-2' => in_array($field, ['customer', 'address'], true)])>
                    <label for="vehicle_{{ $field }}" style="font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;">
                        {{ $definition['label'] }} @if($required)<span style="color: #dc2626;" aria-hidden="true">*</span>@endif
                        <x-vehicle-field-edit-history :field="$field" :history-details="$fieldEditHistories[$field] ?? []" />
                    </label>
                    @if($field === 'yana_status' && !isset($record))
                        <input type="text" id="vehicle_yana_status" name="yana_status" class="form-control vehicle-fixed-status"
                            value="For Request" readonly>
                    @elseif($field === 'yana_status' && isset($record) && $record->wasImportedClosed())
                        <input type="text" id="vehicle_yana_status" name="yana_status" class="form-control vehicle-fixed-status" value="Registered" readonly>
                    @elseif($field === 'branch')
                        @php
                            $knownBranch = collect($branchCatalog)->first(fn ($entry) => strcasecmp($entry['branch'], (string) $currentValue) === 0);
                            $legacyBranch = isset($record) && is_string($currentValue) && $currentValue !== '' && $currentValue === $record->branch
                                && $selectedBrand === \App\Support\VehicleBrands::normalize($record->brand)
                                && $selectedRegion === \App\Support\VehicleFields::normalizeRegion($record->region)
                                && (! $knownBranch || $knownBranch['brand'] !== $selectedBrand || $knownBranch['region'] !== $selectedRegion);
                        @endphp
                        <select id="vehicle_branch" name="branch" class="form-control" data-branch-select required
                            @if($errors->has('branch')) aria-describedby="vehicle_branch_error" @endif
                            @if($errors->has('branch')) aria-invalid="true" @endif>
                            <option value="" @selected(! $knownBranch && ! $legacyBranch)>Select a branch</option>
                            @foreach($branchCatalog as $entry)
                                @continue($legacyBranch && strcasecmp($entry['branch'], (string) $currentValue) === 0)
                                <option value="{{ $entry['branch'] }}" @selected($knownBranch && $knownBranch['branch'] === $entry['branch'])>{{ $entry['label'] ?? $entry['branch'] }}</option>
                            @endforeach
                            @if($legacyBranch)
                                <option value="{{ $currentValue }}" data-legacy-branch data-legacy-brand="{{ $selectedBrand }}" data-legacy-region="{{ old('region', $record->region) }}" selected>{{ $currentValue }} (legacy)</option>
                            @endif
                        </select>
                    @elseif($definition['type'] === 'select')
                        <select
                            id="vehicle_{{ $field }}"
                            name="{{ $field }}"
                            class="form-control"
                            @if($field === 'region') data-region-select @endif
                            @if($required) required @endif
                            @if($errors->has($field)) aria-invalid="true" aria-describedby="vehicle_{{ $field }}_error" @endif
                        >
                            <option value="" @selected(!in_array($currentValue, $field === 'region' ? $locationRegions : $definition['options'], true)) @if($field !== 'region') disabled @endif>
                                {{ $field === 'region' ? 'Select area' : 'Select status' }}
                            </option>
                            @foreach($field === 'region' ? $locationRegions : $definition['options'] as $option)
                                <option value="{{ $option }}" @selected($currentValue === $option)>{{ $option }}</option>
                            @endforeach
                        </select>
                    @elseif($definition['type'] === 'textarea')
                        <textarea id="vehicle_{{ $field }}" name="{{ $field }}" class="form-control" rows="3" maxlength="1000"
                            @if($errors->has($field)) aria-invalid="true" aria-describedby="vehicle_{{ $field }}_error" @endif>{{ $currentValue }}</textarea>
                    @else
                        <input
                            type="{{ $definition['type'] === 'integer' ? 'number' : $definition['type'] }}"
                            id="vehicle_{{ $field }}"
                            name="{{ $field }}"
                            class="form-control"
                            value="{{ $field === 'cs_no' && filled($currentValue) ? mb_strtoupper((string) $currentValue, 'UTF-8') : $currentValue }}"
                            @if($required) required @endif
                            @if($definition['type'] === 'text') maxlength="255" @endif
                            @if($field === 'outstanding_balance') min="0" step="0.01" max="9999999999999.99" @endif
                            @if($field === 'cs_no') pattern="[A-Za-z0-9]+" style="text-transform: uppercase;" oninput="this.value = this.value.toUpperCase()" title="Enter CS No. using letters and numbers only in ALL CAPS." aria-describedby="vehicle_cs_no_help{{ $errors->has($field) ? ' vehicle_cs_no_error' : '' }}" @endif
                            @if($field === 'customer') pattern="[^a-z]*" title="Enter the customer name in ALL CAPS." aria-describedby="vehicle_customer_help{{ $errors->has($field) ? ' vehicle_customer_error' : '' }}" @endif
                            @if($field === 'plate_assignment') placeholder="--" @endif
                            @if($errors->has($field)) aria-invalid="true" @if(!in_array($field, ['customer', 'cs_no'], true)) aria-describedby="vehicle_{{ $field }}_error" @endif @endif
                        >
                    @endif
                    @if($field === 'cs_no')
                        <p id="vehicle_cs_no_help" class="vehicle-field-help">ALL CAPS alphanumeric only</p>
                    @endif
                    @if($field === 'customer')
                        <p id="vehicle_customer_help" class="vehicle-field-help">ALL CAPS, as shown on OR/CR</p>
                    @endif
                    @error($field)
                        <p id="vehicle_{{ $field }}_error" style="margin: 5px 0 0; font-size: 12px; color: #dc2626;">{{ $message }}</p>
                    @enderror
                </div>
            @endforeach
        </div>
    </div>
</div>
