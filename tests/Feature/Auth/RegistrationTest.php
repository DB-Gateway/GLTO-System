<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_screen_is_unavailable(): void
    {
        $this->get('/register')->assertNotFound();
        $this->assertGuest();
        $this->assertDatabaseEmpty('users');
    }

    public function test_public_registration_cannot_create_an_lto_staff_account(): void
    {
        $this->post('/register', [
            'name' => 'Test User',
            'username' => 'test.user',
            'email' => 'test@example.com',
            'role' => 'LTO Staff',
            'status' => 'active',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseEmpty('users');
    }
}
