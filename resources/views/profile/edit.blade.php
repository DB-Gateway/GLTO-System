<x-app-layout>
    <x-slot name="title">My Profile</x-slot>
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/profile.css') }}?v={{ filemtime(public_path('css/profile.css')) }}">
    @endpush

    <section class="profile-page">
        @if (session('status') === 'profile-updated')
        <div class="profile-success" role="status">
            Your profile has been updated successfully.
        </div>
        @endif

        <section class="profile-card" id="profile-info-card">
            <h3 class="profile-card-title">Profile Information</h3>

            <form method="POST" action="{{ route('profile.update') }}" enctype="multipart/form-data" data-snap-on-submit="#profile-info-card">
                @csrf
                @method('PATCH')

                <div class="profile-photo-row">
                    <div class="profile-photo-preview">
                        @if ($user->profilePhotoUrl())
                        <span id="profilePhotoInitial" style="display: none;">
                            {{ strtoupper(substr($user->name, 0, 1)) }}
                        </span>
                        <img id="profilePhotoPreview" src="{{ $user->profilePhotoUrl() }}" alt="{{ $user->name }}"
                            onerror="this.style.display='none'; document.getElementById('profilePhotoInitial').style.display='inline';">
                        @else
                        <span id="profilePhotoInitial">
                            {{ strtoupper(substr($user->name, 0, 1)) }}
                        </span>
                        <img id="profilePhotoPreview" src="" alt="" style="display: none;">
                        @endif
                    </div>

                    <div style="width: min(420px, 100%);">
                        <label for="profile_photo" class="profile-label">Profile Photo</label>
                        <input id="profile_photo" name="profile_photo" type="file" class="profile-file-input"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                        <p class="profile-photo-note">
                            JPG, PNG, or WEBP only. Maximum file size: 5 MB.
                        </p>

                        @error('profile_photo')
                        <p class="profile-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="profile-grid">
                    <div>
                        <label for="name" class="profile-label">Full Name *</label>
                        <input id="name" name="name" type="text" class="profile-input"
                            value="{{ old('name', $user->name) }}" required autofocus autocomplete="name">
                        @error('name')
                        <p class="profile-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="email" class="profile-label">Company Email *</label>
                        <input id="email" name="email" type="email" class="profile-input"
                            value="{{ old('email', $user->email) }}" required autocomplete="username">
                        @error('email')
                        <p class="profile-error">{{ $message }}</p>
                        @enderror

                        @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                            <p class="profile-photo-note">
                                Your email address is unverified.
                                <button type="submit" form="send-verification" class="profile-text-button">Click here to re-send the verification email.</button>
                            </p>

                            @if (session('status') === 'verification-link-sent')
                                <p class="profile-photo-note" role="status">A new verification link has been sent to your email address.</p>
                            @endif
                        @endif
                    </div>

                    <div>
                        <label class="profile-label">System Role</label>
                        <div class="profile-readonly">
                            {{ $user->role }}
                        </div>
                    </div>

                    <div>
                        <label class="profile-label">{{ $user->isCNC() ? 'Assigned Region' : 'Branch' }}</label>
                        <div class="profile-readonly">
                            @if($user->isCNC())
                                {{ match ($user->cncGroup()) {
                                    \App\Models\User::CNC_LUZON => 'Luzon',
                                    \App\Models\User::CNC_VISMIN => 'VisMin',
                                    default => 'Unassigned',
                                } }}
                            @else
                                {{ $user->branch ?: 'Not Set' }}
                            @endif
                        </div>
                    </div>
                </div>

                <div class="profile-actions">
                    <button type="submit" class="profile-save-button">
                        Save Profile Changes
                    </button>
                </div>
            </form>

            <form id="send-verification" method="POST" action="{{ route('verification.send') }}">
                @csrf
            </form>
        </section>

        <section class="profile-card" id="profile-password-card">
            <h3 class="profile-card-title">Change Password</h3>
            <p class="profile-card-description">
                Use a strong password that is not shared with another account.
            </p>

            @include('profile.partials.update-password-form')
        </section>

        @can('manage-user-accounts')
        <section class="profile-card">
            <h3 class="profile-card-title">Delete Account</h3>
            <p class="profile-card-description">
                This action permanently removes your account and cannot be undone.
            </p>

            @include('profile.partials.delete-user-form')
        </section>
        @endcan
    </section>

    @push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const input = document.getElementById('profile_photo');
            const preview = document.getElementById('profilePhotoPreview');
            const initial = document.getElementById('profilePhotoInitial');
            const originalPhoto = preview ? preview.getAttribute('src') : '';
            let previewUrl = null;

            if (input && preview) {
                input.addEventListener('change', function () {
                    const file = this.files && this.files[0];

                    if (previewUrl) {
                        URL.revokeObjectURL(previewUrl);
                    }

                    previewUrl = file ? URL.createObjectURL(file) : null;
                    preview.src = previewUrl || originalPhoto;
                    preview.style.display = preview.src && (previewUrl || originalPhoto) ? 'block' : 'none';

                    if (initial) {
                        initial.style.display = previewUrl || originalPhoto ? 'none' : 'inline';
                    }
                });

                window.addEventListener('pagehide', function () {
                    if (previewUrl) {
                        URL.revokeObjectURL(previewUrl);
                    }
                });
            }

            const dialog = document.getElementById('confirm-user-deletion');
            const deleteButton = document.getElementById('profile-delete-account');

            if (dialog && deleteButton) {
                deleteButton.addEventListener('click', function () {
                    dialog.showModal();
                });

                dialog.querySelector('[data-close-dialog]').addEventListener('click', function () {
                    dialog.close();
                });

                if (dialog.dataset.show === 'true') {
                    dialog.showModal();
                }
            }
        });
    </script>
    @endpush
</x-app-layout>
