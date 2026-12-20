<?php

namespace Tests\Feature;

use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpPdf;
use App\Support\ExportFilename;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportFilenameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC']);
        $this->travelTo(Carbon::create(2026, 10, 28, 19, 4, 5, 'UTC'));
    }

    public function test_report_names_include_manila_time_and_a_safe_transliteration_of_the_users_name(): void
    {
        $user = new User(['name' => '  José Núñez / JR: "Finance" <HQ> | ? * \\ ']);

        $this->assertSame('GLS_LTO_Table_Export_2026-10-29_03-04-05_Jose_Nunez_JR_Finance_HQ.xlsx',
            ExportFilename::make('LTO_Table_Export', $user));
    }

    public function test_usernames_and_user_ids_are_safe_fallbacks_and_long_names_are_bounded(): void
    {
        $user = new User(['name' => ' /?* ', 'username' => 'jr.staff']);
        $user->id = 42;
        $this->assertSame('GLS_Vehicles_2026-10-29_03-04-05_jr_staff.xlsx', ExportFilename::make('Vehicles', $user));
        $user->username = ' /?* ';
        $this->assertSame('GLS_Vehicles_2026-10-29_03-04-05_User_42.xlsx', ExportFilename::make('Vehicles', $user));
        $user->name = str_repeat('Long Name ', 50);
        $filename = ExportFilename::make('Vehicles', $user);
        $this->assertLessThan(150, strlen($filename));
        $this->assertDoesNotMatchRegularExpression('/[<>:"\/\\\\|?*\x00-\x1F]/', $filename);
    }

    public function test_each_generated_excel_report_uses_the_authenticated_exporter_and_server_time(): void
    {
        $exporter = User::factory()->create([
            'name' => 'Alyssa Export User', 'role' => User::ROLE_IT_ADMIN, 'status' => 'active',
        ]);
        $this->actingAs($exporter);

        $this->postJson(route('lto.export.table'), [
            'rows' => [['STATUS UPLOADED', 'CURRENT STATUS'], ['For Request', 'RFP Registration']],
            'name' => 'Spoofed User',
        ])->assertOk()->assertDownload('GLS_LTO_Table_Export_2026-10-29_03-04-05_Alyssa_Export_User.xlsx');
        $this->get(route('lto.export'))->assertOk()
            ->assertDownload('GLS_YANA_Released_Report_2026-10-29_03-04-05_Alyssa_Export_User.xlsx');
        foreach (['queue', 'timeline'] as $scope) {
            $this->get(route('rfp.export.list', ['scope' => $scope, 'timeline_status' => 'all']))->assertOk()
                ->assertDownload('GLS_RFPs_2026-10-29_03-04-05_Alyssa_Export_User.xlsx');
        }

        $this->get(route('lto.index'))->assertOk()
            ->assertSee('href="'.route('lto.export').'"', false)
            ->assertSee('title="Export vehicle information for importing"', false);
    }

    public function test_rfp_pdf_export_keeps_its_request_number_and_uses_the_exporters_name(): void
    {
        $exporter = User::factory()->create([
            'name' => 'Alyssa Export User', 'role' => User::ROLE_IT_ADMIN, 'status' => 'active',
        ]);
        $owner = User::factory()->create(['name' => 'Original Requester']);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-0001', 'request_series_code' => 'Hon NCR 10 001 26',
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'status' => 'Processing', 'total_amount' => 800, 'requested_by' => $owner->id,
        ]);
        $this->mock(RfpPdf::class)->shouldReceive('render')->once()->andReturn('%PDF-test');

        $this->actingAs($exporter)->get(route('rfp.export', $rfp))->assertOk()
            ->assertDownload('GLS_RFP-2026-10-0001_2026-10-29_03-04-05_Alyssa_Export_User.pdf')
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
