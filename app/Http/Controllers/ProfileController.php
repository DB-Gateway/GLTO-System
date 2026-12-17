<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\EmergencyUploadBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, EmergencyUploadBackup $backup): RedirectResponse
    {
        $user = $request->user();
        $beforeProfile = $user->only(['name', 'email', 'email_verified_at']);
        $user->fill($request->safe()->only(['name', 'email']));

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $previousPhotoPath = $user->profile_photo_path;
        $newPhotoPath = null;

        if ($request->hasFile('profile_photo')) {
            $newPhotoPath = $request->file('profile_photo')->store('profile-photos', 'public');

            if ($newPhotoPath === false) {
                throw new RuntimeException('Unable to store the profile photo.');
            }

            $user->profile_photo_path = $newPhotoPath;
        }

        try {
            if ($newPhotoPath !== null) {
                $backup->capture($request->file('profile_photo'), 'profile-photos', 'public', $newPhotoPath);
            }
            if (! $user->saveOrFail()) {
                throw new RuntimeException('Unable to save the profile changes.');
            }
            \App\Services\UserActivityLogger::record(
                module: 'Profile',
                action: 'profile.updated',
                description: "Updated own profile ({$user->name}).",
                subject: $user,
                subjectLabel: $user->name,
                beforeState: ['name' => $beforeProfile['name'], 'email' => $beforeProfile['email']],
                afterState: ['name' => $user->name, 'email' => $user->email],
                undoHandler: 'undo_profile_updated',
                undoPayload: ['user_id' => $user->id, 'before' => ['name' => $beforeProfile['name'], 'email' => $beforeProfile['email'], 'email_verified_at' => $beforeProfile['email_verified_at']?->toDateTimeString()]],
                actor: $user,
                request: $request,
            );
        } catch (Throwable $exception) {
            if ($newPhotoPath !== null) {
                Storage::disk('public')->delete($newPhotoPath);
            }

            throw $exception;
        }

        if ($newPhotoPath !== null && $previousPhotoPath) {
            Storage::disk('public')->delete($previousPhotoPath);
        }

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Gate::authorize('manage-user-accounts');
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $photoPath = $user->profile_photo_path;

        Auth::logout();

        $user->delete();

        if ($photoPath) {
            Storage::disk('public')->delete($photoPath);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
