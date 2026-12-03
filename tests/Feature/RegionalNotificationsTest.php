<?php

namespace Tests\Feature;

use App\Jobs\SendBrowserPush;
use App\Models\AreaTransferRequest;
use App\Models\LtoNotification;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\ProcessingNotifications;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegionalNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_notifications_follow_approval_permissions_and_staff_ownership(): void
    {
        $ncr = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $cebu = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $owner = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $otherStaff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $admin = $this->user(User::ROLE_IT_ADMIN, 'NCR');
        $inactive = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR', ['status' => 'inactive']);
        $ncrRfp = $this->rfp('NCR', $owner);
        $this->rfp('CEB');

        $feed = $this->actingAs($ncr)->getJson(route('notifications.index'))->assertOk()
            ->assertJsonPath('regions', ['NCR'])->assertJsonPath('unread_count', 1)
            ->assertJsonPath('notifications.0.kind', 'new_request');
        $alert = $feed->json('notifications.0');
        $this->actingAs($cebu)->getJson(route('notifications.index'))->assertJsonPath('regions', ['CEBU']);
        $this->get($alert['url'])->assertNotFound();
        $this->patchJson($alert['read_url'])->assertNotFound();
        $this->actingAs($inactive)->getJson(route('notifications.index'))->assertUnauthorized();
        $this->assertDatabaseMissing('lto_notifications', ['user_id' => $inactive->id]);
        $this->actingAs($otherStaff)->getJson(route('notifications.index'))->assertJsonPath('unread_count', 0);
        $this->actingAs($admin)->getJson(route('notifications.index', ['region' => 'CEBU']))
            ->assertJsonPath('unread_count', 2)->assertJsonPath('regions', ['CEBU', 'NCR'])
            ->assertJsonPath('region_locked', false)
            ->assertJsonPath('notifications.0.region', 'CEBU');
        $this->patchJson(route('notifications.read-all', ['region' => 'CEBU']))->assertOk();
        $this->getJson(route('notifications.index'))->assertJsonPath('unread_count', 1);
        $this->getJson(route('notifications.index'), ['X-GLPS-Account' => (string) $ncr->id])->assertConflict();

        $this->actingAs($ncr)->get($alert['url'])->assertRedirect(route('rfp.show', $ncrRfp));
        $this->getJson(route('notifications.index'))->assertJsonPath('notifications.0.read', true);
        $this->post(route('rfp.approve', $ncrRfp))->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($owner)->getJson(route('notifications.index'))
            ->assertJsonPath('notifications.0.kind', 'rfp_approved')->assertJsonPath('unread_count', 1);
        $this->actingAs($otherStaff)->getJson(route('notifications.index'))->assertJsonPath('unread_count', 0);

        $ncr->update(['region' => 'CEBU']);
        $this->actingAs($ncr)->get($alert['url'])->assertNotFound();
        $this->getJson(route('notifications.index'))->assertJsonCount(0, 'notifications');
    }

    public function test_regional_accounts_are_locked_even_for_transfers_visible_in_both_areas(): void
    {
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEB');
        $staff = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $admin = $this->user(User::ROLE_IT_ADMIN, 'NCR');
        $origin = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $vehicle = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'STRICT-REGION', 'customer' => 'Customer', 'status' => 'Encoded',
        ]);
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_REJECTED, 'requested_by' => $origin->id,
        ]);
        $notifications = app(ProcessingNotifications::class);
        $notifications->send($transfer, 'transfer_alert', 'Origin update', 'NCR transfer update.', 'NCR', fn () => true);
        $this->assertDatabaseMissing('lto_notifications', ['user_id' => $supervisor->id, 'region' => 'NCR']);
        $this->assertDatabaseMissing('lto_notifications', ['user_id' => $staff->id, 'region' => 'NCR']);
        $this->assertDatabaseHas('lto_notifications', ['user_id' => $admin->id, 'region' => 'NCR']);

        $this->actingAs($supervisor)->getJson(route('notifications.index'))
            ->assertJsonPath('region_locked', true)->assertJsonPath('regions', ['CEBU'])->assertJsonCount(0, 'notifications');
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('data-notification-region disabled', false)->assertSee('<option value="CEBU">CEBU</option>', false);

        $notifications->send($transfer, 'transfer_alert', 'Destination update', 'Cebu transfer update.', 'CEBU', fn () => true);
        foreach ([$supervisor, $staff] as $user) {
            // A saved cross-region row must remain inaccessible even when the transfer itself is visible.
            $allowed = LtoNotification::where('user_id', $user->id)->sole();
            $outside = $allowed->replicate();
            $outside->forceFill(['id' => Str::uuid()->toString(), 'region' => 'NCR'])->save();

            $this->actingAs($user)->getJson(route('notifications.index'))
                ->assertJsonPath('region_locked', true)->assertJsonPath('regions', ['CEBU'])
                ->assertJsonPath('unread_count', 1)->assertJsonPath('notifications.0.id', $allowed->id);
            $this->getJson(route('notifications.index', ['region' => 'NCR']))->assertJsonCount(0, 'notifications');
            $this->getJson(route('notifications.preview', $outside))->assertNotFound();
            $this->get(route('notifications.open', $outside))->assertNotFound();
            $this->patchJson(route('notifications.read', $outside))->assertNotFound();
            $this->patchJson(route('notifications.read-all'))->assertOk();
            $this->assertNotNull($allowed->fresh()->read_at);
            $this->assertNull($outside->fresh()->read_at);
        }
    }

    public function test_transfer_alerts_go_to_the_destination_decider_then_the_assignee_and_origin_owner(): void
    {
        $origin = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $destination = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $assignee = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $colleague = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $vehicle = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'cs_no' => 'TRANSFER-NOTICE', 'customer' => 'Customer', 'status' => 'Encoded', 'created_by' => $origin->id,
        ]);

        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $origin->id,
        ]);
        $this->actingAs($destination)->getJson(route('notifications.index'))
            ->assertJsonPath('notifications.0.kind', 'transfer_review')->assertJsonPath('notifications.0.region', 'CEBU');
        $this->actingAs($assignee)->getJson(route('notifications.index'))->assertJsonCount(0, 'notifications');

        $this->actingAs($destination);
        DB::transaction(function () use ($vehicle, $transfer, $assignee) {
            $transfer->update(['status' => AreaTransferRequest::STATUS_ACCEPTED, 'assigned_to' => $assignee->id]);
            $vehicle->update(['region' => 'CEBU']);
        });
        $this->actingAs($origin)->getJson(route('notifications.index'))
            ->assertJsonPath('notifications.0.kind', 'transfer_accepted')->assertJsonPath('notifications.0.region', 'NCR');
        $alert = $this->actingAs($assignee)->getJson(route('notifications.index'))
            ->assertJsonPath('notifications.0.kind', 'transfer_assigned')->assertJsonPath('notifications.0.region', 'CEBU');
        $url = $alert->json('notifications.0.url');
        $this->actingAs($colleague)->get($url)->assertNotFound();
        $this->actingAs($destination);
        $transfer->update(['assigned_to' => $colleague->id]);
        $this->actingAs($assignee)->get($url)->assertNotFound();
        $this->actingAs($colleague)->getJson(route('notifications.index'))->assertJsonPath('notifications.0.kind', 'transfer_assigned');
    }

    public function test_reminders_are_deduplicated_and_retire_when_work_advances(): void
    {
        $this->travelTo(now('Asia/Manila')->setDate(2026, 11, 18)->setTime(10, 0));
        $ncr = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $cebu = $this->user(User::ROLE_LTO_SUPERVISOR, 'CEBU');
        $request = $this->rfp('NCR');
        PaymentRequest::whereKey($request->id)->update(['created_at' => now()->subDays(5)]);

        $this->artisan('notifications:remind')->assertSuccessful();
        Cache::forget('glps:notification-reminders');
        $this->artisan('notifications:remind')->assertSuccessful();
        $this->assertSame(1, LtoNotification::where('kind', 'ageing')->where('user_id', $ncr->id)->count());
        $this->assertDatabaseMissing('lto_notifications', ['kind' => 'ageing', 'user_id' => $cebu->id]);
        $this->actingAs($ncr)->post(route('rfp.approve', $request))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull(LtoNotification::where('kind', 'ageing')->firstOrFail()->read_at);

        try {
            DB::transaction(function () {
                $this->rfp('NCR');
                throw new \RuntimeException('Roll back the request');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Roll back the request', $exception->getMessage());
        }
        $this->assertSame(1, LtoNotification::where('kind', 'new_request')->count());
    }

    public function test_signed_transmittals_notify_only_the_matching_dealer_and_brand_viewers(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $dealer = $this->user(User::ROLE_DEALERS, 'NCR', ['branch' => 'HONDA MAKATI']);
        $otherDealer = $this->user(User::ROLE_DEALERS, 'NCR', ['branch' => 'HONDA ALABANG']);
        $central = $this->user(User::ROLE_CENTRAL_ADMIN, 'NCR', ['brand' => 'HONDA']);
        $otherBrand = $this->user(User::ROLE_CENTRAL_ADMIN, 'NCR', ['brand' => 'KIA']);
        $cnc = $this->user(User::ROLE_CNC, User::CNC_LUZON);

        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'Customer', 'cs_no' => 'DEALER-NOTICE', 'status' => 'Registered',
            'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_physical_plate' => true, 'transmittal_type' => 'Cash', 'created_by' => $staff->id,
        ]);
        $disk = 'notification_test_documents';
        config(['registration-documents.disk' => $disk]);
        Storage::fake($disk)->put('proof.pdf', '%PDF-1.4 registration proof');
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $disk, 'path' => 'proof.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 28,
            ]);
        }
        $this->actingAs($staff)->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id], 'transmittal_type' => 'cash',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $transmittal = $record->fresh()->customerTransmittal;
        $this->post(route('customer-transmittals.upload', $transmittal), [
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned scan"),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($dealer)->getJson(route('notifications.index'))
            ->assertJsonPath('notifications.0.kind', 'dealer_receipt_ready')->assertJsonPath('notifications.0.region', 'NCR');
        $this->actingAs($central)->getJson(route('notifications.index'))
            ->assertJsonPath('notifications.0.kind', 'transmitted')->assertJsonPath('notifications.0.region', 'NCR');
        foreach ([$otherDealer, $otherBrand, $cnc] as $viewer) {
            $this->actingAs($viewer)->getJson(route('notifications.index'))->assertJsonCount(0, 'notifications');
        }
    }

    public function test_browser_push_rechecks_the_recipient_and_current_scope(): void
    {
        config(['webpush.public_key' => 'public', 'webpush.private_key' => 'private', 'webpush.subject' => 'mailto:test@example.com']);
        Queue::fake();
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR, 'NCR');
        $this->travel(-1)->minutes();
        $device = WebPushSubscription::create([
            'user_id' => $supervisor->id, 'endpoint_hash' => hash('sha256', 'endpoint'),
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/example', 'public_key' => 'public',
            'auth_token' => 'auth', 'device_token_hash' => hash('sha256', 'device'),
        ]);
        $this->travelBack();
        $rfp = $this->rfp('NCR');
        $alert = LtoNotification::where('payment_request_id', $rfp->id)->sole();
        Queue::assertPushed(SendBrowserPush::class, fn (SendBrowserPush $job) => $job->subscriptionId === $device->id
            && $job->userId === $supervisor->id && $job->notificationId === $alert->id);

        $this->actingAs($supervisor)->getJson(route('notifications.preview', $alert))
            ->assertOk()->assertJsonPath('title', 'Payment request awaiting approval');
        $supervisor->update(['region' => 'CEBU']);
        $this->getJson(route('notifications.preview', $alert))->assertNotFound();
        $push = $this->mock(WebPushService::class);
        $push->shouldNotReceive('send');
        (new SendBrowserPush($device->id, $supervisor->id, $alert->id))->handle($push, app(ProcessingNotifications::class));
    }

    public function test_browser_push_subscription_is_bound_to_the_current_account_and_removed_on_logout(): void
    {
        config(['webpush.public_key' => 'public', 'webpush.private_key' => 'private', 'webpush.subject' => 'mailto:test@example.com']);
        $user = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $other = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $payload = [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/notification-test',
            'keys' => [
                'p256dh' => rtrim(base64_encode("\x04".str_repeat('A', 64)), '='),
                'auth' => rtrim(base64_encode(str_repeat('B', 16)), '='),
            ],
        ];
        $this->actingAs($user)->postJson(route('notifications.push.store'), $payload, [
            'X-GLPS-Account' => (string) $other->id,
        ])->assertConflict();
        $this->postJson(route('notifications.push.store'), $payload)->assertOk()
            ->assertJsonPath('enabled', true)->assertCookie(WebPushSubscription::COOKIE);
        $this->assertDatabaseHas('web_push_subscriptions', ['user_id' => $user->id, 'endpoint' => $payload['endpoint']]);

        $device = $this->actingAs($other)->postJson(route('notifications.push.store'), $payload)->assertOk()
            ->getCookie(WebPushSubscription::COOKIE)->getValue();
        $this->assertDatabaseMissing('web_push_subscriptions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('web_push_subscriptions', ['user_id' => $other->id, 'endpoint' => $payload['endpoint']]);
        $this->withCookie(WebPushSubscription::COOKIE, $device)->post(route('logout'))->assertRedirect();
        $this->assertDatabaseEmpty('web_push_subscriptions');
    }

    private function user(string $role, string $region, array $overrides = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'region' => $region], $overrides));
    }

    private function rfp(string $region, ?User $owner = null): PaymentRequest
    {
        return PaymentRequest::create([
            'rfp_number' => 'RFP-'.strtoupper(uniqid()), 'brand' => 'HONDA',
            'from_region' => $region, 'request_type' => 'LTO Registration Fees',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL, 'requested_by' => $owner?->id,
        ]);
    }
}
