<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class AreaTransferExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_regional_staff_and_supervisors_export_only_the_transfers_visible_in_each_tab(): void
    {
        $requester = $this->user();
        $incoming = $this->transfer($requester, 'CEBU', 'NCR');
        $outgoing = $this->transfer($requester, 'NCR', 'CEBU');
        $accepted = $this->transfer($requester, 'CEBU', 'NCR', AreaTransferRequest::STATUS_ACCEPTED);
        $rejected = $this->transfer($requester, 'DAVAO', 'NCR', AreaTransferRequest::STATUS_REJECTED);
        $unrelated = $this->transfer($requester, 'CEBU', 'DAVAO', AreaTransferRequest::STATUS_ACCEPTED);

        foreach ([User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR] as $role) {
            $this->actingAs($this->user($role));
            $this->assertExportIds([$incoming->id], ['tab' => 'incoming']);
            $this->assertExportIds($role === User::ROLE_LTO_STAFF
                ? [$outgoing->id, $rejected->id]
                : [$outgoing->id, $accepted->id, $rejected->id], ['tab' => 'history']);
        }

        $this->actingAs($this->user(User::ROLE_IT_ADMIN));
        $this->assertExportIds([$incoming->id, $outgoing->id], ['tab' => 'incoming']);
        $this->assertExportIds([$incoming->id, $outgoing->id, $accepted->id, $rejected->id, $unrelated->id], ['tab' => 'history']);

        $this->actingAs($this->user(User::ROLE_LTO_STAFF, null));
        $this->assertExportIds([], ['tab' => 'incoming']);
        $this->assertExportIds([], ['tab' => 'history']);
    }

    public function test_exports_include_all_matching_history_pages_and_honor_status_and_search(): void
    {
        $user = $this->user();
        $acceptedIds = [];
        for ($index = 0; $index < 27; $index++) {
            $acceptedIds[] = $this->transfer($user, 'NCR', 'CEBU', AreaTransferRequest::STATUS_ACCEPTED)->id;
        }
        $rejected = $this->transfer($user, 'NCR', 'DAVAO', AreaTransferRequest::STATUS_REJECTED, [
            'responded_by' => $user->id,
        ]);
        $awaiting = $this->transfer($user, 'NCR', 'CEBU');
        $incoming = $this->transfer($user, 'CEBU', 'NCR', attributes: ['transfer_notes' => 'Priority documents']);

        $this->actingAs($user)->get(route('transfers.index', ['tab' => 'history']))->assertOk()
            ->assertSee('id="transfersExportLink"', false)
            ->assertSee('href="'.route('transfers.export', ['tab' => 'history']).'"', false)
            ->assertViewHas('historyTransfers', fn ($transfers) => $transfers->count() === 25);
        $this->assertExportIds($acceptedIds, ['tab' => 'history', 'status' => 'transferred', 'page' => 2]);
        $this->assertExportIds([$rejected->id], ['tab' => 'history', 'status' => 'rejected', 'search' => $user->name]);
        $this->assertExportIds([$awaiting->id], ['tab' => 'history', 'status' => 'awaiting-approval']);
        $this->assertExportIds([$acceptedIds[0]], ['tab' => 'history', 'search' => '  CS-00001  ']);
        $this->assertExportIds([$incoming->id], ['tab' => 'incoming', 'search' => 'PRIORITY DOCUMENTS', 'status' => 'rejected']);
        $this->assertExportIds([], ['tab' => 'history', 'search' => 'no-such-customer']);
    }

    public function test_area_aliases_are_respected_by_the_export(): void
    {
        $user = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $incoming = $this->transfer($user, 'NCR', 'CEB');
        $outgoing = $this->transfer($user, 'CEB', 'NCR');
        $this->actingAs($user);
        $this->assertExportIds([$incoming->id], ['tab' => 'incoming']);
        $this->assertExportIds([$outgoing->id], ['tab' => 'history']);
    }

    public function test_workbook_contains_transfer_details_and_preserves_text_without_formulas(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->travelTo(Carbon::create(2026, 10, 28, 19, 4, 5, 'UTC'));
        $user = $this->user();
        $user->update(['name' => 'Alyssa Export User']);
        $transfer = $this->transfer($user, 'NCR', 'CEBU', AreaTransferRequest::STATUS_ACCEPTED, [
            'request_series_code' => 'Hon CEB 10 009 26',
            'responded_by' => $user->id,
            'responded_at' => now(),
            'transfer_notes' => '=1+1',
            'response_notes' => 'Approved with complete documents.',
        ]);
        $transfer->vehicle->update(['cs_no' => '00001234', 'customer' => '=HYPERLINK("https://example.com")']);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-LEGACY-TRANSFER', 'brand' => 'HONDA', 'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR', 'request_series_code' => 'Hon NCR 10 003 26',
        ]);
        $legacy = AreaTransferRequest::create([
            'payment_request_id' => $rfp->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_REJECTED, 'requested_by' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('transfers.export', ['tab' => 'history']));
        $response->assertOk()->assertDownload('GLS_Transfer_History_2026-10-29_03-04-05_Alyssa_Export_User.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $book = $this->workbook($response->streamedContent());
        try {
            $sheet = $book->getActiveSheet();
            $this->assertSame('Transfer History', $sheet->getTitle());
            $this->assertSame('Transfer ID', $sheet->getCell('A1')->getValue());
            $rows = collect(array_slice($sheet->toArray(), 1))->keyBy(fn ($row) => $row[0]);
            $row = $rows->get($transfer->id);
            $this->assertSame('00001234', $row[2]);
            $this->assertSame('=HYPERLINK("https://example.com")', $row[5]);
            $this->assertSame('Hon CEB 10 009 26', $row[8]);
            $this->assertSame('Transferred', $row[11]);
            $this->assertSame('2026-10-29 03:04:05', $row[12]);
            $this->assertSame('Alyssa Export User', $row[13]);
            $this->assertSame('2026-10-29 03:04:05', $row[14]);
            $this->assertSame('=1+1', $row[16]);
            $this->assertSame('Approved with complete documents.', $row[17]);
            $this->assertSame('RFP', $rows->get($legacy->id)[1]);
            $this->assertSame('RFP-LEGACY-TRANSFER', $rows->get($legacy->id)[6]);
            $this->assertSame('Hon NCR 10 003 26', $rows->get($legacy->id)[7]);
            for ($rowNumber = 2; $rowNumber <= 3; $rowNumber++) {
                if ((int) $sheet->getCell('A'.$rowNumber)->getValue() === $transfer->id) {
                    $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('Q'.$rowNumber)->getDataType());
                    $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('F'.$rowNumber)->getDataType());
                }
            }
            $this->assertSame('A1:R3', $sheet->getAutoFilter()->getRange());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_export_requires_an_active_transfer_viewer_and_valid_filters(): void
    {
        $this->get(route('transfers.export'))->assertRedirect(route('login'));
        foreach ([User::ROLE_DEALERS, User::ROLE_LTO_ADMIN, User::ROLE_GM] as $role) {
            $this->actingAs($this->user($role))->get(route('transfers.export'))->assertForbidden();
        }
        $inactive = $this->user();
        $inactive->update(['status' => 'inactive']);
        $this->actingAs($inactive)->get(route('transfers.export'))->assertForbidden();
        $this->actingAs($this->user())->getJson(route('transfers.export', [
            'tab' => 'invalid', 'status' => 'Accepted', 'search' => str_repeat('a', 256),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['tab', 'status', 'search']);
    }

    private function user(string $role = User::ROLE_LTO_SUPERVISOR, ?string $region = 'NCR'): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'status' => 'active']);
    }

    private function transfer(User $requester, string $from, string $to, string $status = AreaTransferRequest::STATUS_AWAITING_APPROVAL, array $attributes = []): AreaTransferRequest
    {
        $vehicle = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Transfer Customer',
            'cs_no' => 'CS-'.str_pad((string) (AreaTransferRequest::count() + 1), 5, '0', STR_PAD_LEFT),
            'branch' => $from, 'region' => $from, 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);

        return AreaTransferRequest::create(array_merge([
            'lto_record_id' => $vehicle->id, 'from_area' => $from, 'to_area' => $to,
            'status' => $status, 'requested_by' => $requester->id,
        ], $attributes));
    }

    private function assertExportIds(array $ids, array $filters): void
    {
        $response = $this->get(route('transfers.export', $filters))->assertOk();
        $book = $this->workbook($response->streamedContent());
        try {
            $rows = array_slice($book->getActiveSheet()->toArray(), 1);
            $this->assertEqualsCanonicalizing(array_map('strval', $ids), array_column($rows, 0));
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function workbook(string $contents): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'transfer-export-');
        try {
            file_put_contents($path, $contents);

            return IOFactory::load($path);
        } finally {
            unlink($path);
        }
    }
}
