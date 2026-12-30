<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailMail;
use App\Models\Order;
use App\Models\User;
use App\Services\EmailVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function makeUser(bool $verified = false, string $email = 'customer@example.com'): User
    {
        $user = User::create([
            'name' => 'Customer',
            'email' => $email,
            'password' => Hash::make('password123'),
        ]);

        if ($verified) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    /** Parametri del link (la parte dopo il "#") */
    private function linkParams(User $user): array
    {
        $url = app(EmailVerification::class)->link($user);
        parse_str((string) parse_url($url, PHP_URL_FRAGMENT), $params);

        return $params;
    }

    public function test_registration_sends_a_confirmation_email(): void
    {
        $this->postJson('/api/register', [
            'name' => 'New Customer',
            'email' => 'new@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonPath('data.user.email_verified_at', null);

        Mail::assertSent(VerifyEmailMail::class, function (VerifyEmailMail $mail) {
            return $mail->user->email === 'new@example.com'
                && str_contains($mail->url, '/verify-email#id=');
        });
    }

    public function test_the_link_confirms_the_email(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/email/verify', $this->linkParams($user))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_a_tampered_link_is_refused(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser(false, 'other@example.com');

        $params = $this->linkParams($user);
        $params['id'] = $other->id;

        $this->postJson('/api/email/verify', $params)->assertStatus(422);

        $params = $this->linkParams($user);
        $params['hash'] = sha1('other@example.com');

        $this->postJson('/api/email/verify', $params)->assertStatus(422);

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($other->fresh()->email_verified_at);
    }

    public function test_an_expired_link_is_refused(): void
    {
        $user = $this->makeUser();
        $params = $this->linkParams($user);

        $this->travel(25)->hours();

        $this->postJson('/api/email/verify', $params)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertStringContainsString('expired', $this->postJson('/api/email/verify', $params)->json('message'));
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_the_confirmation_email_can_be_sent_again(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/email/verification-notification')->assertUnauthorized();

        Sanctum::actingAs($user);

        $this->postJson('/api/email/verification-notification')
            ->assertOk()
            ->assertJsonPath('data.already_verified', false);

        Mail::assertSent(VerifyEmailMail::class, 1);
    }

    public function test_a_confirmed_email_gets_no_new_email(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        $this->postJson('/api/email/verification-notification')
            ->assertOk()
            ->assertJsonPath('data.already_verified', true);

        Mail::assertNothingSent();
    }

    public function test_customers_with_an_unconfirmed_email_cannot_pay(): void
    {
        $user = $this->makeUser();

        $order = Order::forceCreate([
            'user_id' => $user->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/stripe/checkout/{$order->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'email_not_verified');

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }
}