<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NavigationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('mainTabs')]
    public function test_every_main_tab_keeps_shared_navigation_and_its_role_specific_functionality(
        string $role,
        string $routeName,
        string $view,
        string $content,
        string $actionRoute,
        string $actionElement,
    ): void {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);

        $response = $this->actingAs($user)->followingRedirects()->get(route($routeName));

        $response->assertOk()->assertViewIs($view)->assertSeeText($content);
        $document = $this->document($response->getContent());

        foreach (['dashboard', 'lto.index', 'profile.edit'] as $destination) {
            $this->assertSame(1, $document->query(
                '//aside//nav//a[@href="'.route($destination).'"]'
            )->length, "The {$destination} tab must be available from {$routeName}.");
        }

        $this->assertSame($role === User::ROLE_LTO_ADMIN ? 1 : 0, $document->query(
            '//aside//nav//a[@href="'.route('fees.index').'"]'
        )->length);

        $currentLinks = $document->query('//aside//nav//a[@aria-current="page"]');
        $this->assertSame(1, $currentLinks->length);
        $this->assertSame(route($routeName === 'rfp.queue' ? 'lto.index' : $routeName), $currentLinks->item(0)->getAttribute('href'));

        $this->assertSame(1, $document->query('//button[@id="mobileMenuButton"]')->length);
        $this->assertSame(1, $document->query('//aside//button[@id="sidebarCollapseButton"]')->length);
        $this->assertSame(1, $document->query('//form[@method="POST" and @action="'.route('logout').'"]')->length);

        $attribute = $actionElement === 'form' ? 'action' : 'href';
        $this->assertGreaterThan(0, $document->query(
            '//main//'.$actionElement.'[@'.$attribute.'="'.route($actionRoute).'"]'
        )->length, "The existing {$actionRoute} action must remain available on {$routeName}.");
    }

    public static function mainTabs(): array
    {
        return [
            'dashboard' => [User::ROLE_LTO_STAFF, 'dashboard', 'dashboard', 'Overview', 'lto.create', 'a'],
            'LTO records' => [User::ROLE_LTO_STAFF, 'lto.index', 'lto.index', 'Vehicles and Payment Requests', 'lto.import', 'form'],
            'payment requests' => [User::ROLE_LTO_STAFF, 'rfp.queue', 'lto.index', 'Vehicles and Payment Requests', 'lto.create', 'a'],
            'fee references' => [User::ROLE_LTO_ADMIN, 'fees.index', 'fees.index', 'Schedule of Fees', 'fees.index', 'form'],
            'user accounts' => [User::ROLE_IT_ADMIN, 'users.index', 'users.index', 'User Accounts', 'users.store', 'form'],
            'profile' => [User::ROLE_DEALERS, 'profile.edit', 'profile.edit', 'Profile', 'profile.update', 'form'],
            'data reset' => [User::ROLE_IT_ADMIN, 'admin.lto-data-reset.index', 'admin.lto-data-reset', 'Information kept', 'admin.lto-data-reset.destroy', 'form'],
        ];
    }

    #[DataProvider('navigationRoles')]
    public function test_navigation_preserves_role_and_active_account_permissions(
        string $role,
        string $status,
        ?string $accountLabel,
        bool $canReset,
        bool $canAccessFees,
    ): void {
        $user = User::factory()->create([
            'role' => $role, 'status' => $status,
            'region' => $role === User::ROLE_DEALERS ? 'NCR' : null,
        ]);

        if ($status !== 'active') {
            $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));
            $this->actingAs($user)->get(route('fees.index'))->assertRedirect(route('login'));

            return;
        }

        $response = $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $document = $this->document($response->getContent());

        foreach (['dashboard', 'lto.index', 'profile.edit'] as $destination) {
            $this->assertSame(1, $document->query('//aside//nav//a[@href="'.route($destination).'"]')->length);
        }

        $accountLinks = $document->query('//aside//nav//a[@href="'.route('users.index').'"]');
        $this->assertSame($accountLabel === null ? 0 : 1, $accountLinks->length);
        if ($accountLabel !== null) {
            $this->assertStringContainsString($accountLabel, $accountLinks->item(0)->textContent);
        }

        $this->assertSame($canReset ? 1 : 0, $document->query(
            '//aside//nav//a[@href="'.route('admin.lto-data-reset.index').'"]'
        )->length);

        $feeLinks = $document->query('//aside//nav//a[@href="'.route('fees.index').'"]');
        $this->assertSame($canAccessFees ? 1 : 0, $feeLinks->length);
        foreach (['GET', 'HEAD'] as $method) {
            $this->call($method, route('fees.index'))->assertStatus($canAccessFees ? 200 : 403);
        }
        if ($canAccessFees) {
            $this->assertStringContainsString('Schedule of Fees', $feeLinks->item(0)->textContent);
        }
    }

    public static function navigationRoles(): array
    {
        return [
            'active administrator' => [User::ROLE_IT_ADMIN, 'active', 'User Accounts', true, false],
            'inactive administrator' => [User::ROLE_IT_ADMIN, 'inactive', null, false, false],
            'LTO admin' => [User::ROLE_LTO_ADMIN, 'active', null, false, true],
            'inactive LTO admin' => [User::ROLE_LTO_ADMIN, 'inactive', null, false, false],
            'LTO supervisor' => [User::ROLE_LTO_SUPERVISOR, 'active', null, false, false],
            'inactive LTO supervisor' => [User::ROLE_LTO_SUPERVISOR, 'inactive', null, false, false],
            'LTO staff' => [User::ROLE_LTO_STAFF, 'active', null, false, false],
            'dealer' => [User::ROLE_DEALERS, 'active', null, false, false],
            'inactive dealer' => [User::ROLE_DEALERS, 'inactive', null, false, false],
            'GM' => [User::ROLE_GM, 'active', null, false, false],
            'unassigned role' => ['Viewer', 'active', null, false, false],
        ];
    }

    public function test_guests_are_redirected_to_login_from_fees(): void
    {
        $this->get(route('fees.index'))->assertRedirect(route('login'));
    }

    public function test_staff_can_still_look_up_fees_for_vehicle_and_payment_forms(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $this->actingAs($user)->getJson(route('fees.lookup', ['region' => 'NCR']))
            ->assertOk()->assertJson(['success' => true]);
    }

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
