<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\VehicleRegistrationWorkflow;
use App\Support\ExportFilename;
use App\Support\VehicleBranches;
use Database\Seeders\RegionalDealerAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DealerAreaAccessTest extends TestCase
{
    use RefreshDatabase;

    private const AREA_SAMPLE_BRANCHES = [
        'NCR' => ['brand' => 'HONDA', 'branch' => 'Honda Makati', 'other_local' => 'Honda Alabang'],
        'SOUTH LUZON' => ['brand' => 'GEELY', 'branch' => 'GEELY Lipa', 'other_local' => 'GEELY Cainta'],
        'NORTH LUZON' => ['brand' => 'GEELY', 'branch' => 'GEELY Pampanga', 'other_local' => 'GEELY Tarlac'],
        'PALAWAN' => ['brand' => 'SUZUKI', 'branch' => 'Suzuki Palawan', 'other_local' => 'Honda Makati'],
        'NEGROS' => ['brand' => 'HONDA', 'branch' => 'Honda Bacolod', 'other_local' => 'Vinfast Bacolod'],
        'ISABELA' => ['brand' => 'HONDA', 'branch' => 'Honda Cauayan', 'other_local' => 'Honda Makati'],
        'CAGAYAN DE ORO' => ['brand' => 'HONDA', 'branch' => 'Honda Cagayan', 'other_local' => 'Kia CDO'],
        'DAVAO' => ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Matina Davao', 'other_local' => 'Mitsubishi Buhangin Davao'],
        'CEBU' => ['brand' => 'HONDA', 'branch' => 'Honda Cebu City', 'other_local' => 'Honda Talisay'],
        'CAMARINES SUR' => ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Legazpi', 'other_local' => 'Mitsubishi CamSur'],
    ];

    public function test_dealer_seeder_provisions_exact_95_specific_dealers_and_removes_regional_accounts(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $originalAdmin = $admin->fresh()->getAttributes();
        $regionalPalawan = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active',
            'username' => 'dealer-admin.palawan', 'email' => 'dealer.palawan@glps.gateway.com',
            'branch' => 'Dealers PALAWAN', 'region' => 'PALAWAN',
        ]);

        $this->seed(RegionalDealerAccountsSeeder::class);

        $dealer = User::where('username', 'dealer-admin.hondamakati')->sole();
        $this->assertTrue(Hash::check('password', $dealer->password));
        $dealer->update(['password' => 'changed-password']);
        $originalHash = $dealer->password;

        $this->seed(RegionalDealerAccountsSeeder::class);

        $dealers = User::where('role', User::ROLE_DEALERS)->get();
        $this->assertCount(95, $dealers);
        $this->assertDatabaseMissing('users', ['id' => $regionalPalawan->id]);
        $this->assertEqualsCanonicalizing(array_keys(self::areas()), $dealers->pluck('region')->unique()->all());
        $this->assertTrue($dealers->every(fn ($user) => $user->status === 'active' && filled($user->branch) && filled($user->brand)));
        $this->assertSame($originalHash, $dealer->fresh()->password);
        $this->assertSame($originalAdmin, $admin->fresh()->getAttributes());
    }

    #[DataProvider('areas')]
    public function test_each_dealer_sees_only_their_assigned_branch_and_area(string $area): void
    {
        $sample = self::AREA_SAMPLE_BRANCHES[$area];
        $dealer = $this->dealer(['region' => $area, 'brand' => $sample['brand'], 'branch' => $sample['branch']]);
        $otherArea = $area === 'NCR' ? 'CEBU' : 'NCR';
        $local = $this->record($area, ['brand' => $sample['brand'], 'branch' => $sample['branch']]);
        $otherSameArea = $this->record($area, ['brand' => $sample['brand'], 'branch' => $sample['other_local']]);
        $foreign = $this->record($otherArea, ['brand' => $sample['brand'], 'branch' => $sample['branch']]);
        $localRfp = $this->rfp($area, $local, ['brand' => $sample['brand']]);
        $otherSameAreaRfp = $this->rfp($area, $otherSameArea, ['brand' => $sample['brand']]);
        $foreignRfp = $this->rfp($otherArea, $foreign, ['brand' => $sample['brand'], 'transfer_status' => 'Pending', 'transfer_to_area' => $area]);
        $workflow = app(LtoRequestWorkflow::class);

        $this->assertSame([$local->id], $workflow->visibleRecords($dealer)->pluck('id')->all());
        $this->assertSame([$localRfp->id], $workflow->visibleRequests($dealer)->pluck('id')->all());

        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('totalUnits', 1)
            ->assertViewHas('recentRfps', fn ($rows) => $rows->pluck('id')->all() === [$localRfp->id]);
        foreach (['lto.index', 'rfp.index', 'rfp.queue'] as $route) {
            $this->followingRedirects()->get(route($route, ['scope' => 'requests']))->assertOk()
                ->assertViewHas('rfps', fn ($rows) => $rows->pluck('id')->all() === [$localRfp->id]);
            $this->followingRedirects()->get(route($route, ['scope' => 'requests', 'area' => $otherArea, 'search' => $foreignRfp->rfp_number]))
                ->assertOk()->assertViewHas('rfps', fn ($rows) => $rows->isEmpty());
        }
        $this->get(route('rfp.timeline', ['timeline_area' => $otherArea, 'timeline_status' => 'all']))
            ->assertOk()->assertViewHas('timelineRequests', fn ($rows) => $rows->pluck('id')->all() === [$localRfp->id]);
        $this->followingRedirects()->get(route('rfp.show', $localRfp))->assertOk();
        foreach ([$otherSameAreaRfp, $foreignRfp] as $blockedRfp) {
            foreach (['rfp.show', 'rfp.print', 'rfp.export'] as $route) {
                $this->followingRedirects()->get(route($route, $blockedRfp))->assertForbidden();
            }
        }
        $this->get(route('lto.show', $local))->assertOk();
        $this->get(route('lto.show', $otherSameArea))->assertNotFound();
        $this->get(route('lto.show', $foreign))->assertNotFound();
    }

    public static function areas(): array
    {
        return array_combine(
            $areas = ['NCR', 'SOUTH LUZON', 'NORTH LUZON', 'PALAWAN', 'NEGROS', 'ISABELA', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMARINES SUR'],
            array_map(fn ($area) => [$area], $areas),
        );
    }

    #[DataProvider('invalidAreas')]
    public function test_missing_or_invalid_dealer_area_never_grants_global_access(?string $area): void
    {
        $dealer = $this->dealer(['region' => $area]);
        $record = $this->record('NCR');
        $rfp = $this->rfp('NCR', $record);
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()->assertViewHas('totalUnits', 0);
        $this->followingRedirects()->get(route('rfp.queue'))->assertOk()->assertViewHas('rfps', fn ($rows) => $rows->isEmpty());
        $this->get(route('rfp.timeline', ['timeline_status' => 'all']))->assertOk()
            ->assertViewHas('timelineRequests', fn ($rows) => $rows->isEmpty());
        $this->get(route('rfp.show', $rfp))->assertForbidden();
        $this->get(route('lto.show', $record))->assertNotFound();
    }

    public static function invalidAreas(): array
    {
        return ['missing' => [null], 'empty' => [''], 'spaces' => ['   '], 'unsupported' => ['OTHER AREA']];
    }

    public function test_area_aliases_are_visible_and_request_and_vehicle_exports_stay_in_branch_and_area(): void
    {
        $dealer = $this->dealer(['region' => 'CAGAYAN DE ORO', 'brand' => 'HONDA', 'branch' => 'Honda Cagayan']);
        $local = $this->record(' cdo ', ['branch' => 'HONDA CAGAYAN DE ORO']);
        $otherLocal = $this->record(' cdo ', ['brand' => 'KIA', 'branch' => 'Kia CDO']);
        $foreign = $this->record('CEBU', ['branch' => 'Honda Cebu City']);
        $localRfp = $this->rfp(' cdo ', $local);
        $foreignRfp = $this->rfp('CEBU', $foreign);
        $this->actingAs($dealer);
        $vehicleRows = $this->spreadsheetRows($this->get(route('lto.export'))->assertOk()->streamedContent());
        $this->assertStringContainsString($local->cs_no, json_encode($vehicleRows));
        $this->assertStringNotContainsString($otherLocal->cs_no, json_encode($vehicleRows));
        $this->assertStringNotContainsString($foreign->cs_no, json_encode($vehicleRows));
        $tableRows = $this->spreadsheetRows($this->post(route('lto.export.table'), [
            'rows' => [['CS number'], [$local->cs_no]],
        ])->assertOk()->assertDownload(ExportFilename::make('LTO_Table_Export', $dealer))->streamedContent());
        $this->assertSame($local->cs_no, $tableRows[1][0]);
        foreach (['queue', 'timeline'] as $scope) {
            $rows = $this->spreadsheetRows($this->get(route('rfp.export.list', ['scope' => $scope, 'timeline_status' => 'all']))->assertOk()->streamedContent());
            $this->assertStringContainsString($localRfp->rfp_number, json_encode($rows));
            $this->assertStringNotContainsString($foreignRfp->rfp_number, json_encode($rows));
        }
    }

    public function test_foreign_linked_requests_do_not_leak_through_details_timelines_or_exports(): void
    {
        $dealer = $this->dealer();
        $localRecord = $this->record('NCR');
        $localRfp = $this->rfp('NCR', $localRecord);
        $foreignParent = $this->rfp('CEBU', $localRecord);
        $foreignChild = $this->rfp('CEBU', null, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'source_rfp_id' => $localRfp->id,
            'source_reference' => $localRfp->request_series_code,
        ]);
        $localChild = $this->rfp('NCR', $localRecord, [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'source_rfp_id' => $foreignParent->id,
        ]);
        $this->actingAs($dealer);
        foreach ([route('rfp.show', $localRfp), route('rfp.show', $localChild), route('lto.show', $localRecord), route('rfp.timeline', ['timeline_status' => 'all'])] as $url) {
            $this->followingRedirects()->get($url)->assertOk()
                ->assertDontSee($foreignParent->rfp_number)->assertDontSee($foreignParent->request_series_code)
                ->assertDontSee($foreignChild->rfp_number)->assertDontSee($foreignChild->request_series_code);
        }
        foreach (['queue', 'timeline'] as $scope) {
            $rows = $this->spreadsheetRows($this->get(route('rfp.export.list', ['scope' => $scope, 'timeline_status' => 'all']))->assertOk()->streamedContent());
            $this->assertStringNotContainsString($foreignChild->rfp_number, json_encode($rows));
        }
    }

    public function test_dealer_cannot_preview_or_download_foreign_request_attachments_even_if_they_created_the_request(): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('receipt.pdf', '%PDF-1.4 test receipt');
        $dealer = $this->dealer();
        $this->actingAs($dealer);
        foreach (['NCR', 'CEBU'] as $area) {
            $record = $this->record($area, ['branch' => $area === 'NCR' ? 'Honda Makati' : 'Honda Cebu City']);
            $rfp = $this->rfp($area, $record, ['requested_by' => $dealer->id]);
            $item = $rfp->items()->sole();
            foreach (['official_receipt', 'certificate_of_registration'] as $type) {
                $document = $item->registrationDocuments()->create([
                    'document_type' => $type, 'disk' => 'registration_documents', 'path' => 'receipt.pdf',
                    'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 22, 'uploaded_by' => $dealer->id,
                ]);
                foreach (['rfp.registration.download', 'rfp.registration.preview'] as $route) {
                    $response = $this->followingRedirects()->get(route($route, [$rfp, $item, $document]))->assertStatus($area === 'NCR' ? 200 : 403);
                    if ($area === 'NCR') {
                        $this->assertSame('%PDF-1.4 test receipt', $response->streamedContent());
                    }
                }
                if ($area === 'NCR') {
                    $this->followingRedirects()->get(route('rfp.show', $rfp))->assertOk()
                        ->assertSee(route('rfp.registration.download', [$rfp, $item, $document]), false)
                        ->assertSee(route('rfp.registration.preview', [$rfp, $item, $document]), false)
                        ->assertDontSee('Upload documents for vehicle')->assertDontSee('Verify OR and CR');
                }
            }
        }
    }

    public function test_dealers_cannot_create_accept_or_reject_area_transfers(): void
    {
        $dealer = $this->dealer();
        $record = $this->record('NCR');
        $rfp = $this->rfp('NCR', $record);
        $incoming = AreaTransferRequest::create([
            'lto_record_id' => $record->id, 'payment_request_id' => $rfp->id,
            'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $dealer->id,
        ]);
        $this->actingAs($dealer);
        foreach ([
            route('transfers.store'), route('transfers.check-series'),
            route('transfers.accept', $incoming), route('transfers.reject', $incoming),
        ] as $url) {
            $this->post($url, [
                'lto_record_id' => $record->id, 'payment_request_id' => $rfp->id,
                'to_area' => 'CEBU', 'response_notes' => 'Dealer attempt',
            ])->assertForbidden();
        }
        $this->assertDatabaseCount('area_transfer_requests', 1);
        $this->assertSame(AreaTransferRequest::STATUS_AWAITING_APPROVAL, $incoming->fresh()->status);
        $this->assertSame('NCR', $record->fresh()->region);
        $this->assertSame('NCR', $rfp->fresh()->from_region);
    }

    #[DataProvider('registrationActions')]
    public function test_dealer_cannot_modify_registration_documents_through_the_workflow(string $action): void
    {
        $dealer = $this->dealer();
        $record = $this->record('NCR');
        $rfp = $this->rfp('NCR', $record);
        $item = $rfp->items()->sole();
        $workflow = app(VehicleRegistrationWorkflow::class);

        $this->expectException(HttpException::class);
        try {
            match ($action) {
                'upload' => $workflow->store($rfp, $item, [], $dealer),
                'verify' => $workflow->verify($rfp, $item, $dealer),
                'close' => $workflow->close($rfp, $dealer),
                'finish' => $workflow->finish($rfp, $dealer),
            };
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertSame('Processing', $rfp->fresh()->status);
            $this->assertNull($item->fresh()->registration_verified_at);
            throw $exception;
        }
    }

    public static function registrationActions(): array
    {
        return array_map(fn ($action) => [$action], ['upload', 'verify', 'close', 'finish']);
    }

    public function test_user_management_requires_recognized_dealer_branch_matching_its_designated_area(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $payload = [
            'name' => 'Honda Makati', 'username' => 'new.dealer', 'email' => 'new.dealer@example.test',
            'role' => User::ROLE_DEALERS, 'region' => 'NCR', 'branch' => 'Honda Makati', 'password' => 'password',
        ];
        $this->actingAs($admin)->post(route('users.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $dealer = User::where('username', 'new.dealer')->sole();
        $this->assertSame('HONDA', $dealer->brand);
        $this->put(route('users.update', $dealer), $payload)->assertRedirect()->assertSessionHasNoErrors();

        foreach ([null, 'OTHER AREA', 'CEBU'] as $badArea) {
            $this->post(route('users.store'), array_replace($payload, [
                'username' => 'bad.area.dealer', 'email' => 'bad.area@example.test', 'region' => $badArea,
            ]))->assertSessionHasErrors('region');
        }
        $this->post(route('users.store'), array_replace($payload, [
            'username' => 'no.branch.dealer', 'email' => 'no.branch@example.test', 'branch' => 'Dealers PALAWAN', 'region' => 'PALAWAN',
        ]))->assertSessionHasErrors('branch');
    }

    private function dealer(array $overrides = []): User
    {
        return User::factory()->create(array_replace([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'brand' => 'HONDA', 'branch' => 'Honda Makati',
        ], $overrides));
    }

    private function record(string $area, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'region' => $area, 'branch' => 'Honda Makati', 'model' => 'CITY',
            'customer' => 'Area Customer', 'cs_no' => 'CS-'.Str::uuid(), 'status' => 'Encoded', 'yana_status' => 'For Request',
        ], $overrides));
    }

    private function rfp(string $area, ?LtoRecord $record = null, array $overrides = []): PaymentRequest
    {
        $rfp = PaymentRequest::create(array_replace([
            'rfp_number' => 'RFP-'.Str::uuid(), 'request_series_code' => 'SERIES-'.Str::uuid(),
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => $area,
            'status' => 'Processing', 'total_amount' => 800,
        ], $overrides));
        $rfp->items()->create(['lto_record_id' => $record?->id, 'item_description' => 'Registration fees', 'amount' => 800]);

        return $rfp;
    }

    private function spreadsheetRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'dealer-area-');
        try {
            file_put_contents($path, $content);
            $book = IOFactory::load($path);
            try {
                return $book->getActiveSheet()->toArray();
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }
}
