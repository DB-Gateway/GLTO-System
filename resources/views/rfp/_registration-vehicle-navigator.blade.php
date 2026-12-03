<div class="rfp-vehicle-navigator-card" aria-label="Registration group vehicles">
    <div class="rfp-vehicle-navigator-header">
        <div style="display:flex;align-items:center;gap:6px;">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color:#0284c7;" aria-hidden="true">
                <path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 2 12v4c0 .6.4 1 1 1h2"/>
                <circle cx="7" cy="17" r="2"/>
                <path d="M9 17h6"/>
                <circle cx="17" cy="17" r="2"/>
            </svg>
            <span style="font-size:12px; font-weight:800; color:#0f172a; text-transform:uppercase; letter-spacing:0.4px;">Vehicles in Group</span>
        </div>
        <span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:10.5px; font-weight:700; padding:2px 7px; border-radius:12px;">
            {{ $rfp->items->count() }} {{ \Illuminate\Support\Str::plural('unit', $rfp->items->count()) }}
        </span>
    </div>
    <p style="margin:4px 0 10px; font-size:11px; color:#64748b; line-height:1.4;">
        Click a CS number to scroll to its vehicle details:
    </p>
    <div class="rfp-vehicle-navigator-list" role="list">
        @foreach($rfp->items as $item)
            @php
                $navUnit = $item->record ?: (!empty($item->unit_snapshot) ? (object) $item->unit_snapshot : null);
                $navCsNo = $navUnit->cs_no ?? null;
                $navComplete = $item->registrationDocumentsComplete();
                $navVerified = $item->registrationDocumentsVerified();
                $navCorrection = $item->registration_correction_requested_at !== null;
            @endphp
            <a href="#vehicle-registration-{{ $item->id }}"
               class="rfp-vehicle-navigator-item"
               data-target-vehicle="vehicle-registration-{{ $item->id }}"
               role="listitem"
               title="Scroll to Vehicle {{ $loop->iteration }} (CS {{ $navCsNo ?: 'N/A' }})">
                <span class="rfp-nav-vehicle-index">#{{ $loop->iteration }}</span>
                <div class="rfp-nav-vehicle-cs">
                    <span class="rfp-nav-cs-label">CS</span>
                    <span class="rfp-nav-cs-number">{{ $navCsNo ?: 'Not provided' }}</span>
                </div>
                <span class="rfp-nav-status-indicator @if($navVerified || $navComplete) is-complete @elseif($navCorrection) is-correction @else is-pending @endif"
                      title="@if($navVerified || $navComplete) Documents complete @elseif($navCorrection) Correction requested @else Pending documents @endif">
                </span>
            </a>
        @endforeach
    </div>
</div>
