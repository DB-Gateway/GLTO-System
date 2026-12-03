@php
    $regionLocked = auth()->user()->hasRegionalNotificationScope();
    $assignedRegion = $regionLocked ? auth()->user()->assignedArea() : null;
@endphp
<details class="notification-bell" id="notificationBell" data-loading-exempt
    data-feed-url="{{ route('notifications.index') }}" data-read-all-url="{{ route('notifications.read-all') }}" data-user-id="{{ auth()->id() }}">
    <summary aria-label="Notifications" aria-controls="notificationPanel">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>
        <span class="notification-badge" data-notification-count hidden></span>
    </summary>
    <section class="notification-panel" id="notificationPanel" aria-label="Notifications">
        <div class="notification-head">
            <h2>Notifications</h2>
            <button type="button" data-notification-read-all disabled>Mark all read</button>
        </div>
        <div class="notification-filter">
            <label for="notificationRegion">Area / Region</label>
            <select id="notificationRegion" data-notification-region @disabled($regionLocked)>
                @if ($regionLocked)
                    <option value="{{ $assignedRegion }}">{{ $assignedRegion ?? 'No assigned region' }}</option>
                @else
                    <option value="">All areas</option>
                @endif
            </select>
        </div>
        <p class="notification-feedback" data-notification-feedback role="status"></p>
        <div data-notification-list><p class="notification-empty">Loading notifications…</p></div>
        <button type="button" class="notification-more" data-notification-more hidden>Load older notifications</button>
        <div class="notification-device">
            <label for="desktopNotifications">Desktop notifications</label>
            <input type="checkbox" id="desktopNotifications" data-push-toggle role="switch" disabled>
            <p data-push-status role="status"></p>
            <button type="button" data-push-test hidden>Send a test notification</button>
        </div>
    </section>
</details>
