<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Database\Seeders\DealerGmAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RequestFeeVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_has_autofill_buttons_for_seeded_dealer_gm_accounts(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee("fillLogin('DealerGM.honda')", false)
            ->assertSee('HONDA Dealer GM')
            ->assertSee("fillLogin('DealerGM.hyundai')", false)
            ->assertSee('HYUNDAI Dealer GM')
            ->assertDontSee('DealerGM.omoda-jaecoo', false);
    }

    public function test_dealers_lto_admins_and_dealer_gms_do_not_see_request_fees_for_imported_or_normal_registrations(): void
    {
        foreach ([
            ['role' => User::ROLE_DEALERS, 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR'],
            ['role' => User::ROLE_LTO_ADMIN, 'brand' => null, 'branch' => null, 'region' => null],
            ['role' => User::ROLE_DEALER_GM, 'brand' => 'HONDA', 'branch' => null, 'region' => null],
        ] as $userAttributes) {
            $user = User::factory()->create(['status' => 'active', ...$userAttributes]);

            foreach ([false, true] as $importedAsRegistered) {
                $record = LtoRecord::create([
                    'brand' => 'HONDA',
                    'branch' => 'HONDA MAKATI',
                    'region' => 'NCR',
                    'model' => 'CITY',
                    'customer' => 'Fee visibility customer',
                    'cs_no' => 'FEE-HIDDEN-'.(int) $importedAsRegistered.'-'.$user->id,
                    'status' => $importedAsRegistered ? 'Closed' : 'Funds Requested',
                    'yana_status' => $importedAsRegistered ? 'Closed' : 'For Request',
                    'imported_closed_at' => $importedAsRegistered ? now() : null,
                    'lto_fee' => 5000,
                    'pnp_fee' => 200,
                    'misc_fee' => 150,
                ]);
                $rfp = PaymentRequest::create([
                    'rfp_number' => 'RFP-HIDDEN-'.$user->id.'-'.(int) $importedAsRegistered,
                    'request_type' => 'LTO Registration Fees',
                    'from_region' => 'NCR',
                    'brand' => 'HONDA',
                    'request_series_code' => 'HON NCR 11 001 26',
                    'check_pay_to' => 'LTO NCR',
                    'total_amount' => 5350,
                    'status' => 'Processing',
                    'requested_by' => $user->id,
                ]);
                $rfp->items()->create([
                    'lto_record_id' => $record->id,
                    'item_description' => 'Registration fees',
                    'amount' => 5350,
                    'unit_snapshot' => [
                        'brand' => 'HONDA',
                        'branch' => 'HONDA MAKATI',
                        'model' => 'CITY',
                        'cs_no' => $record->cs_no,
                        'customer' => $record->customer,
                        'lto_fee' => 5000,
                        'pnp_fee' => 200,
                        'misc_fee' => 150,
                        'additional_fees' => [
                            ['item_name' => 'Regular Plate Request', 'amount' => 350, 'plate_number' => '0'],
                        ],
                    ],
                ]);

                $this->actingAs($user);

                $this->get(route('rfp.show', [$rfp, 'record_id' => $record->id]))
                    ->assertOk()
                    ->assertDontSee('₱5,350.00')
                    ->assertDontSee('₱5,000.00')
                    ->assertDontSee('₱350.00')
                    ->assertDontSee('View printable RFP')
                    ->assertDontSee('View RFP Registration')
                    ->assertDontSee('View RFP Short Payment')
                    ->assertDontSee('data-rfp-fee-summary', false)
                    ->assertDontSee('data-rfp-included-vehicles', false)
                    ->assertDontSee('rfp-vehicle-details');

                $this->get(route('lto.show', $record))
                    ->assertOk()
                    ->assertDontSee('₱5,350.00')
                    ->assertDontSee('₱5,000.00')
                    ->assertDontSee('Amount: ₱350.00')
                    ->assertDontSee('data-rfp-fee-summary', false);

                $this->get(route('rfp.export', $rfp))->assertForbidden();
                $this->get(route('rfp.print', $rfp))->assertForbidden();
            }
        }
    }

    public function test_dealer_gm_accounts_are_seeded_per_brand_with_brand_scoped_read_only_access(): void
    {
        $this->seed(DealerGmAccountsSeeder::class);
        $gm = User::where('username', 'DealerGM.hyundai')->sole();

        $this->assertSame(User::ROLE_DEALER_GM, $gm->role);
        $this->assertSame('HYUNDAI', $gm->brand);
        $this->assertFalse($gm->must_change_password);
        $this->assertContains(User::ROLE_DEALER_GM, User::getRoles());
        $this->assertTrue($gm->isDealerGM());
        $this->assertFalse($gm->canViewRfpFees());
        $this->assertFalse($gm->canProcessLTO());
        $this->assertFalse($gm->canManageStaff());

        $ownRecord = $this->record('HYUNDAI', 'HYUNDAI MAKATI', 'HYUNDAI-GM-OWN');
        $foreignRecord = $this->record('HONDA', 'HONDA MAKATI', 'HYUNDAI-GM-FOREIGN');
        $this->actingAs($gm)->get(route('lto.show', $ownRecord))->assertOk();
        $this->get(route('lto.show', $foreignRecord))->assertNotFound();
        $ownRequest = $this->requestFor($ownRecord);
        $foreignRequest = $this->requestFor($foreignRecord);
        $this->get(route('rfp.show', $ownRequest))->assertOk();
        $this->get(route('rfp.show', $foreignRequest))->assertForbidden();
        $this->get(route('lto.export'))->assertForbidden();
        $this->get(route('fees.lookup', ['brand' => 'HYUNDAI', 'model' => 'CITY', 'region' => 'NCR']))->assertForbidden();

        $this->patch(route('lto.update', $ownRecord), ['model' => 'FORGED'])->assertForbidden();

        $newPasswordHash = Hash::make('dealer-gm-new-password');
        $gm->update(['password' => $newPasswordHash, 'must_change_password' => false]);
        $this->seed(DealerGmAccountsSeeder::class);
        $this->assertSame($newPasswordHash, $gm->fresh()->password);
        $this->assertFalse($gm->fresh()->must_change_password);
    }

    public function test_it_admin_can_create_a_brand_scoped_dealer_gm_account(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Hyundai Dealer GM',
            'username' => 'DealerGM.hyundai.test',
            'email' => 'dealergm.hyundai.test@example.test',
            'role' => User::ROLE_DEALER_GM,
            'brand' => 'HYUNDAI',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'password' => 'temporary-password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $gm = User::where('username', 'DealerGM.hyundai.test')->sole();
        $this->assertSame('HYUNDAI', $gm->brand);
        $this->assertNull($gm->region);
        $this->assertNull($gm->branch);
        $this->assertTrue($gm->must_change_password);
    }

    private function record(string $brand, string $branch, string $csNo): LtoRecord
    {
        return LtoRecord::create([
            'brand' => $brand,
            'branch' => $branch,
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'Dealer GM visibility customer',
            'cs_no' => $csNo,
            'status' => 'Released',
        ]);
    }

    private function requestFor(LtoRecord $record): PaymentRequest
    {
        $request = PaymentRequest::create([
            'rfp_number' => 'RFP-'.str_replace('-', '', $record->cs_no),
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR',
            'brand' => $record->brand,
            'total_amount' => 5350,
            'status' => 'Processing',
        ]);
        $request->items()->create(['lto_record_id' => $record->id, 'amount' => 5350]);

        return $request;
    }
}
