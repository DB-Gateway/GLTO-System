<section>
    <header>
        <h2 class="profile-section-heading">{{ __('Delete Account') }}</h2>
        <p class="profile-section-description">{{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Before deleting your account, please download any data or information that you wish to retain.') }}</p>
    </header>

    <button type="button" id="profile-delete-account" class="profile-account-button profile-danger-button">{{ __('Delete Account') }}</button>

    <dialog id="confirm-user-deletion" class="profile-delete-dialog" aria-labelledby="profile-deletion-title" aria-describedby="profile-deletion-description" data-show="{{ $errors->userDeletion->isNotEmpty() ? 'true' : 'false' }}">
        <form method="post" action="{{ route('profile.destroy') }}">
            @csrf
            @method('delete')

            <h2 id="profile-deletion-title" class="profile-section-heading">{{ __('Are you sure you want to delete your account?') }}</h2>
            <p id="profile-deletion-description" class="profile-section-description">{{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.') }}</p>

            <div class="profile-delete-password">
                <label for="delete_account_password" class="profile-visually-hidden">{{ __('Password') }}</label>
                <input id="delete_account_password" name="password" type="password" class="profile-input profile-account-input" placeholder="{{ __('Password') }}" autocomplete="current-password" autofocus>
                @foreach ($errors->userDeletion->get('password') as $message)
                    <p class="profile-error">{{ $message }}</p>
                @endforeach
            </div>

            <div class="profile-account-actions profile-delete-actions">
                <button type="button" class="profile-account-button profile-cancel-button" data-close-dialog>{{ __('Cancel') }}</button>
                <button type="submit" class="profile-account-button profile-danger-button">{{ __('Delete Account') }}</button>
            </div>
        </form>
    </dialog>
</section>
