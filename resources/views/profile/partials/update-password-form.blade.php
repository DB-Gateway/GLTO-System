<section>
    <header>
        <h2 class="profile-section-heading">{{ __('Update Password') }}</h2>
        <p class="profile-section-description">{{ __('Ensure your account is using a long, random password to stay secure.') }}</p>
    </header>

    <form method="post" action="{{ route('password.update') }}" class="profile-account-form" data-snap-on-submit="#profile-password-card">
        @csrf
        @method('put')

        <div>
            <label for="update_password_current_password" class="profile-account-label">{{ __('Current Password') }}</label>
            <input id="update_password_current_password" name="current_password" type="password" class="profile-input profile-account-input" autocomplete="current-password">
            @foreach ($errors->updatePassword->get('current_password') as $message)
                <p class="profile-error">{{ $message }}</p>
            @endforeach
        </div>

        <div>
            <label for="update_password_password" class="profile-account-label">{{ __('New Password') }}</label>
            <input id="update_password_password" name="password" type="password" class="profile-input profile-account-input" autocomplete="new-password">
            @foreach ($errors->updatePassword->get('password') as $message)
                <p class="profile-error">{{ $message }}</p>
            @endforeach
        </div>

        <div>
            <label for="update_password_password_confirmation" class="profile-account-label">{{ __('Confirm Password') }}</label>
            <input id="update_password_password_confirmation" name="password_confirmation" type="password" class="profile-input profile-account-input" autocomplete="new-password">
            @foreach ($errors->updatePassword->get('password_confirmation') as $message)
                <p class="profile-error">{{ $message }}</p>
            @endforeach
        </div>

        <div class="profile-account-actions">
            <button type="submit" class="profile-account-button">{{ __('Save') }}</button>
            @if (session('status') === 'password-updated')
                <p class="profile-section-description" role="status">{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>
</section>
