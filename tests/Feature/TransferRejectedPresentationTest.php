<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TransferRejectedPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_rejection_reason_is_the_only_place_to_choose_fix_or_cancel_and_old_attachments_are_read_only(): void
    {
        [$transfer, $source] = $this->rejected();
        $document = $transfer->documents()->sole();
        Storage::disk('local')->assertExists($document->path);
        $image = UploadedFile::fake()->image('signed-endorsement.png', 120, 80);
        $imagePath = $image->store('transfer-documents/'.$transfer->id, 'local');
        $imageDocument = $transfer->documents()->create([
            'disk' => 'local', 'path' => $imagePath, 'original_name' => 'signed-endorsement.png',
            'mime_type' => 'image/png', 'size' => $image->getSize(),
        ]);
        $response = $this->actingAs($source)->get(route('transfers.show', $transfer))->assertOk();
        $xpath = $this->xpath($response->getContent());

        $reason = $xpath->query('//*[@id="transfer-reason"]');
        $this->assertCount(1, $reason);
        $this->assertStringContainsString('Please attach the corrected endorsement.', $reason->item(0)->textContent);
        $this->assertCount(0, $xpath->query('//*[@id="transfer-reason"]/ancestor::details'));
        $this->assertCount(0, $xpath->query('//*[@id="transfer-reason"]/p[contains(@class,"transfer-reason-text")]/ancestor-or-self::*[@hidden or @aria-hidden="true"]'));

        $attachments = $xpath->query('//*[@id="transfer-attachments"]');
        $this->assertCount(1, $attachments);
        $this->assertNotSame($reason->item(0), $attachments->item(0));
        $this->assertCount(1, $xpath->query('//*[@id="transfer-reason"]/preceding::*[@id="transferDetailsTitle"]'));
        $this->assertSame('transfer-attachments', $xpath->query('following-sibling::section[1]', $reason->item(0))->item(0)->getAttribute('id'));
        $this->assertCount(1, $xpath->query('//aside//a[@href="#transfer-attachments" and normalize-space(.)="Attachments (2)"]'));
        $this->assertCount(0, $xpath->query('//aside//a[@data-preview-url or contains(normalize-space(.),"View transfer")]'));
        $this->assertStringNotContainsString('endorsement.pdf', $xpath->evaluate('string(//aside)'));
        $this->assertStringContainsString($transfer->fresh()->responded_at->timezone('Asia/Manila')->format('M d, Y · g:i A'), $xpath->evaluate('string(//*[@id="transfer-reason"]//*[@class="transfer-reason-meta"])'));
        $this->assertCount(0, $xpath->query('//*[@id="transfer-attachments"]/ancestor::details'));
        $cards = $xpath->query('//*[@id="transfer-attachments"]//article[contains(@class,"transfer-document-card")]');
        $this->assertCount(2, $cards);
        $this->assertStringContainsString('endorsement.pdf', $cards->item(0)->textContent);
        $preview = $xpath->query('.//a[@data-preview-url]', $cards->item(0));
        $this->assertCount(1, $preview);
        $this->assertSame('endorsement.pdf', trim($preview->item(0)->textContent));
        $this->assertCount(1, $xpath->query('.//a', $cards->item(0)));
        $this->assertSame(route('transfers.documents.preview', [$transfer, $document]), $preview->item(0)->getAttribute('data-preview-url'));
        $this->assertSame(route('transfers.documents.download', [$transfer, $document]), $preview->item(0)->getAttribute('data-download-url'));
        $this->assertSame('true', $preview->item(0)->getAttribute('data-preview-supported'));
        $this->assertCount(1, $xpath->query('.//svg[@data-attachment-type="pdf"]', $cards->item(0)));
        $this->assertCount(0, $xpath->query('.//img', $cards->item(0)));
        $imageLink = $xpath->query('.//a[@data-filename="signed-endorsement.png"]', $cards->item(1));
        $this->assertCount(1, $imageLink);
        $this->assertCount(1, $xpath->query('.//svg[@data-attachment-type="image"]', $imageLink->item(0)));
        $thumbnail = $xpath->query('.//img[@loading="lazy"]', $imageLink->item(0));
        $this->assertCount(1, $thumbnail);
        $this->assertSame(route('transfers.documents.preview', [$transfer, $imageDocument]), $thumbnail->item(0)->getAttribute('src'));
        $this->get($thumbnail->item(0)->getAttribute('src'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertCount(1, $xpath->query('//*[@data-document-viewer="transfer" and @role="dialog"]'));

        $this->assertCount(1, $xpath->query('//*[@id="transfer-reason"]//*[@data-transfer-resolution-open and @aria-controls="transfer-resolution-modal"]'));
        $cancelForm = $xpath->query('//*[@id="transfer-reason"]//*[@data-transfer-resolution]//form[@action="'.route('transfers.cancel', $transfer).'"]');
        $this->assertCount(1, $cancelForm);
        $this->assertCount(1, $xpath->query('.//input[@name="return_to" and @value="transfer"]', $cancelForm->item(0)));
        $modal = $xpath->query('//*[@id="transfer-reason"]//dialog[@data-transfer-resolution-modal]');
        $this->assertCount(1, $modal);
        $editForm = $xpath->query('.//form[@action="'.route('transfers.resubmit', $transfer).'"]', $modal->item(0));
        $this->assertCount(1, $editForm);
        $this->assertSame('multipart/form-data', $editForm->item(0)->getAttribute('enctype'));
        $remarks = $xpath->query('.//textarea[@name="transfer_notes" and @required]', $editForm->item(0));
        $this->assertCount(1, $remarks);
        $this->assertSame('', trim($remarks->item(0)->textContent));
        $this->assertCount(1, $xpath->query('.//input[@type="file" and @name="documents[]" and @multiple and not(@required)]', $editForm->item(0)));
        $this->assertCount(0, $xpath->query('//*[@id="transfer-attachments"]//form | //input[@name="remove_documents[]"] | //form[@action="'.route('transfers.documents.update', $transfer).'"]'));
        $this->assertCount(0, $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," rfp-actions ")]//*[@data-transfer-resolution-open or contains(@href,"#transfer-attachments")]'));
        $response->assertDontSee('Save attachments');
    }

    public function test_only_eligible_source_users_can_choose_resolution_from_the_rejection_section(): void
    {
        [$transfer, $source, $destination] = $this->rejected();
        $eligible = [$source, $this->user('NCR', User::ROLE_LTO_SUPERVISOR)];
        $readOnly = [$this->user('NCR'), $destination, $this->user('CEBU')];

        foreach ([...$eligible, ...$readOnly] as $viewer) {
            $canEdit = in_array($viewer->id, array_map(fn (User $user) => $user->id, $eligible), true);
            $this->actingAs($viewer);
            $show = $this->get(route('transfers.show', $transfer))->assertOk()->assertViewHas('canResubmit', $canEdit);
            $xpath = $this->xpath($show->getContent());
            $this->assertCount($canEdit ? 1 : 0, $xpath->query('//*[@id="transfer-reason"]//*[@data-transfer-resolution-open]'));
            $this->assertCount($canEdit ? 1 : 0, $xpath->query('//*[@id="transfer-reason"]//form[@action="'.route('transfers.cancel', $transfer).'"]'));
            $this->assertCount($canEdit ? 1 : 0, $xpath->query('//dialog[@data-transfer-resolution-modal]'));
            $this->assertCount(0, $xpath->query('//input[@name="remove_documents[]"]'));
            $this->assertCount(1, $xpath->query('//*[@id="transfer-attachments"]//a[@data-preview-url]'));

            $table = $this->get(route('transfers.index', ['status' => 'rejected']))->assertOk();
            $this->assertCount($canEdit ? 1 : 0, $this->xpath($table->getContent())
                ->query('//a[@href="'.route('transfers.show', $transfer).'#transfer-reason" and contains(@class,"transfer-retry-action") and normalize-space(.)="Resolve transfer"]'));
        }
    }

    public function test_processed_vehicle_and_legacy_rfp_rejections_offer_cancellation_without_an_ineligible_retry(): void
    {
        foreach ([false, true] as $legacyRfpTransfer) {
            [$transfer, $source] = $this->rejected();
            $rfp = PaymentRequest::create([
                'rfp_number' => 'RFP-RESOLUTION-'.(PaymentRequest::count() + 1), 'request_type' => 'LTO Registration Fees',
                'from_region' => 'NCR', 'brand' => 'HONDA', 'status' => 'Processing', 'requested_by' => $source->id, 'total_amount' => 800,
            ]);
            $rfp->items()->create(['lto_record_id' => $transfer->lto_record_id, 'item_description' => 'Registration', 'amount' => 800]);
            if ($legacyRfpTransfer) {
                $transfer->update(['payment_request_id' => $rfp->id, 'lto_record_id' => null]);
                $rfp->update(['transfer_status' => 'Rejected', 'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU']);
            }

            $html = $this->actingAs($source)->get(route('transfers.show', $transfer))->assertOk()
                ->assertViewHas('canResubmit', false)->assertViewHas('canCancelRejected', true)->getContent();
            $xpath = $this->xpath($html);
            $this->assertCount(0, $xpath->query('//*[@data-transfer-resolution-open] | //dialog[@data-transfer-resolution-modal]'));
            $this->assertCount(1, $xpath->query('//*[@id="transfer-reason"]//form[@action="'.route('transfers.cancel', $transfer).'"]'));
        }
    }

    public function test_a_failed_correction_reopens_its_dialog_and_retains_the_new_remarks(): void
    {
        [$transfer, $source] = $this->rejected();
        $this->actingAs($source)->from(route('transfers.show', $transfer))->post(route('transfers.resubmit', $transfer), [
            'transfer_resolution_id' => $transfer->id, 'to_area' => $transfer->to_area,
            'transfer_notes' => 'Signed endorsement is now attached.',
            'documents' => [UploadedFile::fake()->create('unsafe.php', 1, 'application/x-httpd-php')],
        ])->assertSessionHasErrors('documents.0');

        $xpath = $this->xpath($this->get(route('transfers.show', $transfer))->assertOk()->getContent());
        $this->assertCount(1, $xpath->query('//dialog[@data-transfer-resolution-modal and @data-reopen]'));
        $this->assertSame('Signed endorsement is now attached.', trim($xpath->evaluate('string(//dialog//textarea[@name="transfer_notes"])')));
    }

    public function test_table_keeps_rejection_reason_and_attachments_collapsed_until_the_dropdown_opens(): void
    {
        [$transfer, $source, $destination] = $this->rejected();
        foreach ([$source, $destination] as $viewer) {
            $html = $this->actingAs($viewer)->get(route('transfers.index', ['status' => 'rejected']))->assertOk()->getContent();
            $xpath = $this->xpath($html);
            $context = $xpath->query('//*[@id="transfer-context-row-'.$transfer->id.'"]');
            $this->assertCount(1, $context);
            $this->assertTrue($context->item(0)->hasAttribute('hidden'));
            $toggle = $xpath->query('//button[@data-transfer-timeline-toggle="'.$transfer->id.'"]');
            $this->assertCount(1, $toggle);
            $this->assertSame('false', $toggle->item(0)->getAttribute('aria-expanded'));
            $this->assertContains('transfer-context-row-'.$transfer->id, explode(' ', $toggle->item(0)->getAttribute('aria-controls')));
            $this->assertStringContainsString('Please attach the corrected endorsement.', $context->item(0)->textContent);
            $this->assertStringContainsString('Please register this vehicle in Cebu.', $context->item(0)->textContent);
            $this->assertCount(1, $xpath->query('.//a[@data-preview-url]', $context->item(0)));
            $this->assertCount(0, $xpath->query('.//section/ancestor::details | .//article/ancestor::details', $context->item(0)));
            $this->assertCount(1, $xpath->query('//*[@data-document-viewer="transfer"]'));
            $this->assertCount(0, $xpath->query('//*[@data-document-viewer="transfer"]/ancestor::tr'));
        }
    }

    public function test_destination_supervisor_review_form_preserves_the_show_page_for_acceptance_and_rejection(): void
    {
        foreach (['accept', 'reject'] as $decision) {
            [$transfer, $source, $destination] = $this->pending();
            foreach ([$source, $this->user('CEBU')] as $readOnly) {
                $html = $this->actingAs($readOnly)->get(route('transfers.show', $transfer))->assertOk()->getContent();
                $this->assertCount(0, $this->xpath($html)->query('//form[@action="'.route('transfers.accept', $transfer).'"]'));
            }

            $html = $this->actingAs($destination)->get(route('transfers.show', $transfer))->assertOk()->getContent();
            $xpath = $this->xpath($html);
            $form = $xpath->query('//section[contains(@class,"transfer-review-card")]//form');
            $this->assertCount(1, $form);
            $this->assertSame(route('transfers.accept', $transfer), $form->item(0)->getAttribute('action'));
            $return = $xpath->query('.//input[@type="hidden" and @name="return_to"]', $form->item(0));
            $this->assertCount(1, $return);
            $this->assertSame('transfer', $return->item(0)->getAttribute('value'));
            $reject = $xpath->query('.//button[@formaction="'.route('transfers.reject', $transfer).'"]', $form->item(0));
            $this->assertCount(1, $reject);
            $this->assertTrue($reject->item(0)->hasAttribute('formnovalidate'));
            $this->assertCount(1, $xpath->query('.//select[@name="assigned_to" and @required]', $form->item(0)));
            $this->assertCount(0, $xpath->query('.//input[@name="request_series_code"]', $form->item(0)));
            $this->assertCount(1, $xpath->query('.//textarea[@name="response_notes" and @rows>=6]', $form->item(0)));
            $action = $decision === 'accept' ? $form->item(0)->getAttribute('action') : $reject->item(0)->getAttribute('formaction');
            $payload = ['return_to' => $return->item(0)->getAttribute('value'), 'response_notes' => 'Documents reviewed.'];
            if ($decision === 'accept') {
                $payload['assigned_to'] = $destination->id;
            }
            $this->post($action, $payload)
                ->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect(route('transfers.show', $transfer));
            $this->assertSame($decision === 'accept' ? 'Accepted' : 'Rejected', $transfer->fresh()->status);
        }
    }

    private function pending(): array
    {
        $source = $this->user('NCR');
        $destination = $this->user('CEBU', User::ROLE_LTO_SUPERVISOR);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'REJECTED-PRESENTATION-'.(LtoRecord::count() + 1),
            'customer' => 'Transfer Customer', 'region' => 'NCR', 'branch' => 'NCR',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $source->id,
        ]);
        $this->actingAs($source)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'CEBU',
            'transfer_notes' => 'Please register this vehicle in Cebu.',
            'documents' => [UploadedFile::fake()->create('endorsement.pdf', 10, 'application/pdf')],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return [$record->transferRequests()->sole(), $source, $destination];
    }

    private function rejected(): array
    {
        [$transfer, $source, $destination] = $this->pending();
        $this->actingAs($destination)->post(route('transfers.reject', $transfer), [
            'response_notes' => 'Please attach the corrected endorsement.',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return [$transfer->fresh(), $source, $destination];
    }

    private function user(string $region, string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'status' => 'active']);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
