<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\EmergencyUploadBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_profile_photo_can_be_uploaded_and_replaced(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'profile_photo' => UploadedFile::fake()->image('avatar.jpg'),
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');

        $previousPhotoPath = $user->fresh()->profile_photo_path;
        $this->assertStringStartsWith('profile-photos/', $previousPhotoPath);
        $public = Storage::disk('public');
        $public->assertExists($previousPhotoPath);
        $previousPhoto = $public->get($previousPhotoPath);

        $this->patch('/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'profile_photo' => UploadedFile::fake()->image('replacement.png'),
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');

        $newPhotoPath = $user->fresh()->profile_photo_path;
        $this->assertNotSame($previousPhotoPath, $newPhotoPath);
        $public->assertExists($newPhotoPath);
        $public->assertMissing($previousPhotoPath);

        $backupDisk = Storage::disk('recovery_backups');
        $copies = [];
        foreach (app(EmergencyUploadBackup::class)->pending($backupDisk) as $directory => $metadata) {
            $this->assertSame('public', $metadata['disk']);
            $copies[$metadata['path']] = $backupDisk->get($directory.'/file');
        }
        $this->assertCount(2, $copies);
        $this->assertSame($previousPhoto, $copies[$previousPhotoPath]);
        $this->assertSame($public->get($newPhotoPath), $copies[$newPhotoPath]);
    }

    public function test_invalid_or_oversized_profile_photos_preserve_the_previous_photo(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $previousPhotoPath = UploadedFile::fake()->image('existing.jpg')->store('profile-photos', 'public');
        $user->forceFill(['profile_photo_path' => $previousPhotoPath])->save();

        foreach ([
            UploadedFile::fake()->create('unsafe.svg', 1, 'image/svg+xml'),
            UploadedFile::fake()->image('oversized.jpg')->size(5121),
        ] as $photo) {
            $this->actingAs($user)->from('/profile')->patch('/profile', [
                'name' => $user->name,
                'email' => $user->email,
                'profile_photo' => $photo,
            ])->assertSessionHasErrors('profile_photo')->assertRedirect('/profile');

            $this->assertSame($previousPhotoPath, $user->fresh()->profile_photo_path);
            Storage::disk('public')->assertExists($previousPhotoPath);
            $this->assertCount(1, Storage::disk('public')->allFiles('profile-photos'));
        }
        $this->assertSame([], Storage::disk('recovery_backups')->allFiles('temporary-uploads'));
    }

    public function test_profile_update_cannot_overwrite_permissions_or_photo_path(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active']);
        $previousPhotoPath = UploadedFile::fake()->image('existing.jpg')->store('profile-photos', 'public');
        $user->forceFill(['profile_photo_path' => $previousPhotoPath])->save();

        $this->actingAs($user)->patch('/profile', [
            'name' => 'Updated Name',
            'email' => $user->email,
            'profile_photo_path' => 'other-user/photo.jpg',
            'role' => User::ROLE_IT_ADMIN,
            'status' => 'inactive',
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');

        $user->refresh();
        $this->assertSame('Updated Name', $user->name);
        $this->assertSame(User::ROLE_LTO_STAFF, $user->role);
        $this->assertSame('active', $user->status);
        $this->assertSame($previousPhotoPath, $user->profile_photo_path);
        Storage::disk('public')->assertExists($previousPhotoPath);
    }

    public function test_failed_profile_save_keeps_the_previous_photo_and_removes_the_new_upload(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $previousPhotoPath = UploadedFile::fake()->image('existing.jpg')->store('profile-photos', 'public');
        $user->forceFill(['profile_photo_path' => $previousPhotoPath])->save();
        $dispatcher = User::getEventDispatcher();
        User::setEventDispatcher(clone $dispatcher);

        try {
            User::saving(function (User $candidate) use ($user): void {
                if ($candidate->is($user)) {
                    throw new RuntimeException('Profile save failed.');
                }
            });

            $this->actingAs($user)->patch('/profile', [
                'name' => $user->name,
                'email' => $user->email,
                'profile_photo' => UploadedFile::fake()->image('replacement.png'),
            ])->assertServerError();
        } finally {
            User::setEventDispatcher($dispatcher);
        }

        $this->assertSame($previousPhotoPath, $user->fresh()->profile_photo_path);
        Storage::disk('public')->assertExists($previousPhotoPath);
        $this->assertCount(1, Storage::disk('public')->allFiles('profile-photos'));
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($user->fresh());
    }

    public function test_deleting_an_account_removes_its_profile_photo(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $photoPath = UploadedFile::fake()->image('existing.jpg')->store('profile-photos', 'public');
        $user->forceFill(['profile_photo_path' => $photoPath])->save();

        $this->actingAs($user)->delete('/profile', [
            'password' => 'password',
        ])->assertSessionHasNoErrors()->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($user->fresh());
        Storage::disk('public')->assertMissing($photoPath);
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', 'password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }
}
