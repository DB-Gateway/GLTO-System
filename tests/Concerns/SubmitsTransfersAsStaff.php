<?php

namespace Tests\Concerns;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use Illuminate\Testing\TestResponse;

trait SubmitsTransfersAsStaff
{
    /** Prepare an owned Staff request while retaining the viewer used by the scenario. */
    protected function submitTransferAsStaff(User $viewer, LtoRecord|PaymentRequest $target, array $data): TestResponse
    {
        $target->refresh();
        $requester = $viewer->isLTOStaff() ? $viewer : User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'region' => RfpRates::canonicalArea((string) ($target instanceof LtoRecord ? $target->region : $target->from_region)),
        ]);
        if ($target instanceof LtoRecord) {
            $target->update(['created_by' => $requester->id]);
        } else {
            $target->update(['requested_by' => $requester->id]);
            $target->records()->get()->each(fn ($record) => $record->update(['created_by' => $requester->id]));
        }

        try {
            return $this->actingAs($requester)->post(route('transfers.store'), $data);
        } finally {
            $this->actingAs($viewer);
        }
    }
}
