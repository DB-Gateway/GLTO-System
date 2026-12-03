<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferStatusNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_incoming_badges_are_informational_and_review_links_open_transfer_details(): void
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $record = $this->vehicle($source);
        $transfer = $this->transfer($record, $source, AreaTransferRequest::STATUS_AWAITING_APPROVAL);
        $url = route('transfers.show', $transfer);

        foreach ([User::ROLE_LTO_SUPERVISOR] as $role) {
            $this->actingAs($this->user($role, 'SOUTH LUZON'));
            $table = $this->get(route('lto.index'))->assertOk();
            $this->assertStaticStatusBadge($table->getContent(), 'For Transfer');
            $this->assertStatusLink($table->getContent(), 'Review Transfer', $url);
            $this->assertStaticStatusBadge($this->get(route('lto.show', $record))->assertOk()->getContent(), 'For Transfer');
            $this->assertStaticStatusBadge($this->get(route('transfers.index'))->assertOk()->getContent(), 'For Transfer');
            $dashboard = $this->get(route('dashboard'))->assertOk();
            $this->assertStaticStatusBadge($dashboard->getContent(), 'For Transfer');
            $dashboard->assertSee('data-row-href="'.$url.'"', false);
        }
    }

    public function test_rejected_dashboard_card_opens_history_while_status_badges_are_informational(): void
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $record = $this->vehicle($source);
        $transfer = $this->transfer($record, $source, AreaTransferRequest::STATUS_REJECTED);
        $incomingSource = $this->user(User::ROLE_LTO_STAFF, 'CEBU');
        $incoming = $this->transfer($this->vehicle($incomingSource), $incomingSource, AreaTransferRequest::STATUS_REJECTED);
        $incoming->update(['to_area' => 'NCR']);
        $this->transfer($this->vehicle($incomingSource), $incomingSource, AreaTransferRequest::STATUS_REJECTED);
        $this->transfer($this->vehicle($source), $source, AreaTransferRequest::STATUS_ACCEPTED);
        $url = route('transfers.show', $transfer).'#transfer-reason';

        $this->actingAs($source);
        $dashboard = $this->get(route('dashboard'))->assertOk()->assertViewHas('rejectedTransferCount', 2);
        $xpath = $this->xpath($dashboard->getContent());
        $card = $xpath->query('//section[contains(@class,"dashboard-processing-overview")]//a[.//div[contains(@class,"stat-label") and normalize-space(.)="Transfer Rejected"]]');
        $this->assertCount(1, $card);
        $this->assertSame(route('transfers.index', ['status' => 'rejected']), $card->item(0)->getAttribute('href'));
        $this->assertSame('2', trim($xpath->evaluate('string(.//div[contains(@class,"stat-value")])', $card->item(0))));
        $this->get($card->item(0)->getAttribute('href'))->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->total() === 2);
        $this->assertStaticStatusBadge($dashboard->getContent(), 'Transfer Rejected');
        $dashboard->assertSee('data-row-href="'.$url.'"', false);
        $this->assertStaticStatusBadge($this->get(route('lto.index'))->assertOk()->getContent(), 'Transfer Rejected');
        $this->assertStaticStatusBadge($this->get(route('transfers.index', ['status' => 'rejected']))->assertOk()->getContent(), 'Transfer Rejected');
    }

    public function test_dealers_have_no_transfer_links_or_rejected_card(): void
    {
        $source = $this->user(User::ROLE_LTO_STAFF, 'NCR');
        $record = $this->vehicle($source);
        $transfer = $this->transfer($record, $source, AreaTransferRequest::STATUS_REJECTED);
        $dealer = $this->user(User::ROLE_DEALERS, 'NCR');
        $dealer->update(['branch' => 'HONDA MAKATI']);
        $response = $this->actingAs($dealer)->get(route('dashboard'))->assertOk()->assertViewHas('rejectedTransferCount', 0);
        $this->assertCount(0, $this->xpath($response->getContent())->query('//section[contains(@class,"dashboard-processing-overview")]//a[.//div[contains(@class,"stat-label") and normalize-space(.)="Transfer Rejected"]]'));
        $response->assertDontSee('href="'.route('transfers.show', $transfer), false);
    }

    private function assertStatusLink(string $html, string $text, string $url): void
    {
        $links = $this->xpath($html)->query('//a[normalize-space(.)="'.$text.'" and @href="'.$url.'"]');
        $this->assertGreaterThan(0, $links->length, 'Missing '.$text.' link to '.$url);
    }

    private function assertStaticStatusBadge(string $html, string $text): void
    {
        $xpath = $this->xpath($html);
        $this->assertGreaterThan(0, $xpath->query('//span[@data-static-status-badge and normalize-space(.)="'.$text.'"]')->length);
        $this->assertCount(0, $xpath->query('//*[contains(concat(" ",normalize-space(@class)," ")," badge ") and normalize-space(.)="'.$text.'"]/ancestor-or-self::a'));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }

    private function user(string $role, string $region): User
    {
        return User::factory()->create(['role' => $role, 'region' => $region, 'status' => 'active']);
    }

    private function vehicle(User $source): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => $source->region, 'branch' => 'HONDA MAKATI',
            'customer' => 'TRANSFER CUSTOMER', 'cs_no' => 'TRANSFER-NAV-'.(LtoRecord::count() + 1),
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $source->id,
        ]);
    }

    private function transfer(LtoRecord $record, User $source, string $status): AreaTransferRequest
    {
        $transfer = $record->transferRequests()->create([
            'requested_by' => $source->id, 'from_area' => $source->region, 'to_area' => 'SL', 'status' => $status,
            'response_notes' => $status === AreaTransferRequest::STATUS_REJECTED ? 'Please attach the signed document.' : null,
        ]);
        $record->update(['transfer_status' => $status, 'transfer_from_area' => $source->region, 'transfer_to_area' => 'SL']);

        return $transfer;
    }
}
