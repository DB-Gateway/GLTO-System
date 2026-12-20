<?php

namespace Tests\Feature;

use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationUploadModalTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('uploaders')]
    public function test_registration_uploaders_receive_one_initially_closed_progress_modal_in_every_area(string $area, string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'region' => $area]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'UPLOAD-MODAL-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'brand' => 'MG', 'from_region' => $area, 'requested_by' => $user->id,
            'payment_mode' => 'Check', 'total_amount' => 1000, 'status' => 'Approved',
        ]);
        $rfp->items()->create([
            'unit_snapshot' => ['brand' => 'MG', 'region' => $area, 'cs_no' => 'MODAL-001', 'customer' => 'UPLOAD CUSTOMER'],
            'item_description' => 'Registration fees', 'amount' => 1000,
        ]);

        $response = $this->actingAs($user)->followingRedirects()->get(route('rfp.show', $rfp))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $modal = $xpath->query('//dialog[@id="rfp-upload-progress-modal"]');

        $this->assertCount(1, $modal);
        $this->assertFalse($modal->item(0)->hasAttribute('open'));
        $this->assertSame('rfp-upload-progress-title', $modal->item(0)->getAttribute('aria-labelledby'));
        $this->assertSame('rfp-upload-progress-message', $modal->item(0)->getAttribute('aria-describedby'));
        $this->assertSame('true', $modal->item(0)->getAttribute('aria-modal'));
        $this->assertCount(1, $xpath->query('.//*[@id="rfp-upload-progress-files"]', $modal->item(0)));
        $this->assertCount(0, $xpath->query('.//*[@data-upload-file-key]', $modal->item(0)));
        $this->assertCount(0, $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " gls-document-loading-track ")]', $modal->item(0)));
        $response->assertSee('js/registration-upload-progress.js', false);
        $this->assertCount(2, $xpath->query('.//button', $modal->item(0)), 'Modal should contain a minimize control and the header Stop Upload button');
        $this->assertCount(1, $xpath->query('.//button[@id="rfp-upload-minimize-btn" and @aria-expanded="true"]', $modal->item(0)));
        $this->assertCount(1, $xpath->query('.//button[@id="rfp-upload-cancel-btn"]', $modal->item(0)));
        $this->assertCount(0, $xpath->query('.//*[@id="rfp-upload-cancel-bottom-btn"]', $modal->item(0)));
        $this->assertCount(1, $xpath->query('//button[@data-vehicle-upload-submit]'));
        $this->assertCount(1, $xpath->query('//button[@id="rfp-banner-upload-all-btn"]'));
        $this->assertCount(1, $xpath->query('//button[@data-vehicle-upload-submit and @disabled]'));
        $this->assertCount(1, $xpath->query('//button[@id="rfp-banner-upload-all-btn" and @disabled]'));

        $validationModal = $xpath->query('//dialog[@id="rfp-registration-validation-modal"]');
        $this->assertCount(1, $validationModal);
        $this->assertCount(1, $xpath->query('.//*[@data-validation-checking and @hidden]', $validationModal->item(0)));
        $this->assertCount(1, $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-check ")]', $validationModal->item(0)));
        $this->assertCount(1, $xpath->query('.//*[@data-validation-check-status and @role="status"]', $validationModal->item(0)));
        $this->assertCount(1, $xpath->query('.//*[@data-validation-check-progress and @role="progressbar"]', $validationModal->item(0)));
        $this->assertCount(1, $xpath->query('//form[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-upload ")]//*[@data-registration-check-progress]'));
    }

    public static function uploaders(): iterable
    {
        foreach (['NCR', 'SOUTH LUZON', 'NORTH LUZON', 'PALAWAN', 'NEGROS', 'ISABELA', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMARINES SUR'] as $area) {
            foreach ([User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR] as $role) {
                yield $area.' '.$role => [$area, $role];
            }
        }
    }
}
