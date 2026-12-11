<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthLoginTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => 'customer@example.com',
            'password' => Hash::make('password123'),
        ]);
    }

    public function test_login_returns_token_and_user(): void
    {
        $user = $this->createUser();

        $response = $this->postJson('/api/login', [
            'email' => 'customer@example.com',
            'password' => 'password123',
        ]);

        $response->assertOk();

        $response->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'token',
                'user' => ['id', 'email'],
            ],
        ]);

        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.user.id', $user->id);
        $response->assertJsonPath('data.user.email', 'customer@example.com');

        $this->assertNotEmpty($response->json('data.token'));

        // La password non deve mai essere restituita
        $response->assertJsonMissingPath('data.user.password');
    }

    public function test_login_with_invalid_credentials_returns_401(): void
    {
        $this->createUser();

        $response = $this->postJson('/api/login', [
            'email' => 'customer@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(401);
        $response->assertJsonPath('success', false);
        $response->assertJsonMissingPath('data.token');
    }
}
