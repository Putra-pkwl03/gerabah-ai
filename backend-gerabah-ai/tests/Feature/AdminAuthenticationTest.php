<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_admin_can_log_in_with_the_configured_password(): void
    {
        $password = 'a-secure-test-password';
        $previousPassword = getenv('ADMIN_PASSWORD');
        $previousEnvPassword = $_ENV['ADMIN_PASSWORD'] ?? null;
        $previousServerPassword = $_SERVER['ADMIN_PASSWORD'] ?? null;

        putenv("ADMIN_PASSWORD={$password}");
        $_ENV['ADMIN_PASSWORD'] = $password;
        $_SERVER['ADMIN_PASSWORD'] = $password;

        try {
            $this->seed(DatabaseSeeder::class);
        } finally {
            if ($previousPassword === false) {
                putenv('ADMIN_PASSWORD');
            } else {
                putenv("ADMIN_PASSWORD={$previousPassword}");
            }

            if ($previousEnvPassword === null) {
                unset($_ENV['ADMIN_PASSWORD']);
            } else {
                $_ENV['ADMIN_PASSWORD'] = $previousEnvPassword;
            }

            if ($previousServerPassword === null) {
                unset($_SERVER['ADMIN_PASSWORD']);
            } else {
                $_SERVER['ADMIN_PASSWORD'] = $previousServerPassword;
            }
        }

        $this->postJson('/api/admin/login', [
            'email' => env('ADMIN_EMAIL', 'pakdarno@gerabah.local'),
            'password' => $password,
        ])->assertOk()
            ->assertJsonStructure(['token', 'user' => ['name', 'email']]);
    }
}
