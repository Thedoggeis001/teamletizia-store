<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const GENERIC = 'If an account exists for this email, we have sent a link to reset your password.';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function makeUser(bool $verified = false): User
    {
        $user = User::create([
            'name' => 'Customer',
            'email' => 'customer@example.com',
            'password' => Hash::make('old-password'),
        ]);

        if ($verified) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    public function test_forgot_password_sends_a_link_by_email(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', self::GENERIC);

        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use ($user) {
            return $mail->user->is($user)
                && str_contains($mail->url, '/reset-password#token=')
                && ! str_contains($mail->url, '?');
        });
    }

    public function test_an_unknown_email_gets_the_same_answer_and_no_email(): void
    {
        $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('message', self::GENERIC);

        Mail::assertNothingSent();
    }

    public function test_the_password_can_be_reset_and_all_sessions_are_closed(): void
    {
        $user = $this->makeUser();
        $user->createToken('phone');
        $user->createToken('laptop');

        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertOk()->assertJsonPath('success', true);

        $user->refresh();

        $this->assertTrue(Hash::check('new-password-123', $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotNull($user->email_verified_at);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'new-password-123'])->assertOk();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'old-password'])->assertStatus(401);
    }

    public function test_a_reset_link_works_only_once(): void
    {
        $user = $this->makeUser();
        $token = Password::createToken($user);

        $payload = [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ];

        $this->postJson('/api/reset-password', $payload)->assertOk();

        $payload['password'] = $payload['password_confirmation'] = 'another-password-456';

        $this->postJson('/api/reset-password', $payload)->assertStatus(422);

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
    }

    public function test_a_wrong_or_expired_token_is_refused(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/reset-password', [
            'token' => 'not-a-real-token',
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422);

        $token = Password::createToken($user);
        $this->travel(61)->minutes();

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_reset_validation(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'different-password',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }
}