<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\AdminRecordMaintenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDeletionAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_it_admin_can_delete_vehicle_and_must_confirm_password(): void
    {
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'TEST CUSTOMER', 'cs_no' => 'DELETE-TEST', 'status' => 'Encoded',
        ]);
        foreach ([User::ROLE_LTO_SUPERVISOR, User::ROLE_LTO_STAFF, User::ROLE_LTO_ADMIN, User::ROLE_DEALERS] as $role) {
            $user = User::factory()->create(['role' => $role, 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
            $this->actingAs($user)->delete(route('lto.destroy', $record), ['password' => 'password'])->assertForbidden();
        }
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $this->actingAs($admin)->delete(route('lto.destroy', $record))->assertSessionHasErrors('password');
        $this->delete(route('lto.destroy', $record), ['password' => 'incorrect'])->assertSessionHasErrors('password');
        $this->assertModelExists($record);
        $this->delete(route('lto.destroy', $record), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertModelMissing($record);
    }

    public function test_request_and_user_deletion_require_admin_password(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'DELETE-RFP', 'request_series_code' => 'DELETE-SERIES',
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Approved', 'total_amount' => 1,
        ]);
        $token = app(AdminRecordMaintenance::class)->stateToken($rfp);
        $this->actingAs($admin)->delete(route('rfp.destroy', $rfp), ['state_token' => $token])->assertSessionHasErrors('password');
        $this->delete(route('rfp.destroy', $rfp), ['state_token' => $token, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertModelExists($rfp);
        $this->delete(route('rfp.destroy', $rfp), ['state_token' => $token, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertModelMissing($rfp);
        $this->delete(route('users.destroy', $user), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertModelExists($user);
        $this->delete(route('users.destroy', $user), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertModelMissing($user);
    }

    public function test_non_admin_cannot_delete_own_account(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF]);
        $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertForbidden();
        $this->assertModelExists($user);
        $this->get(route('profile.edit'))->assertDontSee('Delete Account');
    }
}
