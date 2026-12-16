<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCode;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Master-pass-123';

    private function login(string $email)
    {
        return $this->postJson('/api/auth/login', ['identifier' => $email, 'password' => self::PASSWORD])->assertOk();
    }

    /** A Master Admin whose authenticator app is already set up. */
    private function masterWithApp(string $email = 'master@example.com'): User
    {
        $master = User::factory()->create(['email' => $email, 'password' => self::PASSWORD, 'role' => 'admin']);
        $master->forceFill(['two_factor_secret' => Totp::secret(), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => [\Illuminate\Support\Facades\Hash::make('abcd-efgh')]])->save();

        return $master;
    }

    public function test_the_codes_match_the_published_test_values(): void
    {
        // RFC 6238 appendix B, SHA-1 key "12345678901234567890" (last 6 digits).
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('287082', Totp::code($secret, Totp::currentStep(59)));
        $this->assertSame('081804', Totp::code($secret, Totp::currentStep(1111111109)));
        $this->assertSame('279037', Totp::code($secret, Totp::currentStep(2000000000)));
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
    }

    public function test_a_master_admin_sets_up_the_app_on_first_sign_in_and_gets_backup_codes(): void
    {
        $master = User::factory()->create(['email' => 'new.master@example.com', 'password' => self::PASSWORD, 'role' => 'admin']);

        $first = $this->login('new.master@example.com')->assertJsonPath('two_factor', 'setup')->assertJsonMissingPath('token')->json();
        $this->assertStringStartsWith('otpauth://totp/', $first['setup']['uri']);
        // Signing in again before finishing shows the same key.
        $this->assertSame($first['setup']['secret'], $this->login('new.master@example.com')->json('setup.secret'));

        $this->postJson('/api/auth/two-factor', ['challenge' => $first['challenge'], 'code' => '000000' === Totp::code($first['setup']['secret'], Totp::currentStep()) ? '111111' : '000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $done = $this->postJson('/api/auth/two-factor', ['challenge' => $first['challenge'], 'code' => Totp::code($first['setup']['secret'], Totp::currentStep())])->assertOk();

        $this->assertNotEmpty($done->json('token'));
        $this->assertCount(8, $done->json('recovery_codes'));
        $this->assertTrue($master->fresh()->hasTwoFactor());
        $this->assertTrue(ActivityLog::where('action', 'account.two_factor_enabled')->exists());
        // The key is never sent again once it is on.
        $this->login('new.master@example.com')->assertJsonPath('two_factor', 'verify')->assertJsonMissingPath('setup');
    }

    public function test_signing_in_needs_the_current_code_and_a_code_works_only_once(): void
    {
        $master = $this->masterWithApp();
        $challenge = $this->login('master@example.com')->assertJsonPath('two_factor', 'verify')->json('challenge');
        $code = Totp::code($master->two_factor_secret, Totp::currentStep());

        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => $code])->assertOk()->assertJsonPath('data.role', 'admin');
        // Someone who saw the code can't reuse it.
        $again = $this->login('master@example.com')->json('challenge');
        $this->postJson('/api/auth/two-factor', ['challenge' => $again, 'code' => $code])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_five_wrong_codes_end_the_attempt_and_an_old_challenge_expires(): void
    {
        $master = $this->masterWithApp();
        $challenge = $this->login('master@example.com')->json('challenge');
        $right = Totp::code($master->two_factor_secret, Totp::currentStep());
        $wrong = $right === '000000' ? '111111' : '000000';
        foreach (range(1, 5) as $try) $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => $wrong])->assertJsonValidationErrors('code');

        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'code' => $right])->assertJsonPath('errors.challenge.0', 'Too many wrong codes. Please sign in again.');

        $late = $this->login('master@example.com')->json('challenge');
        $this->travel(11)->minutes();
        $this->postJson('/api/auth/two-factor', ['challenge' => $late, 'code' => Totp::code($master->two_factor_secret, Totp::currentStep())])
            ->assertJsonPath('errors.challenge.0', 'Signing in took too long. Please sign in again.');
        $this->postJson('/api/auth/two-factor', ['challenge' => 'made-up', 'code' => '123456'])->assertJsonValidationErrors('challenge');
    }

    public function test_a_backup_code_signs_in_once(): void
    {
        $this->masterWithApp();
        $challenge = $this->login('master@example.com')->json('challenge');
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'recovery_code' => 'ABCD-EFGH'])->assertOk()->assertJsonPath('backup_codes_left', 0);

        $challenge = $this->login('master@example.com')->json('challenge');
        $this->postJson('/api/auth/two-factor', ['challenge' => $challenge, 'recovery_code' => 'abcd-efgh'])->assertJsonValidationErrors('recovery_code');
        $this->assertTrue(ActivityLog::where('action', 'account.backup_code_used')->exists());
    }

    public function test_other_roles_sign_in_with_just_their_password(): void
    {
        User::factory()->create(['email' => 'organiser@example.com', 'password' => self::PASSWORD, 'role' => 'event_admin']);
        $this->login('organiser@example.com')->assertJsonMissingPath('two_factor')->assertJsonPath('data.role', 'event_admin');
    }

    public function test_resetting_a_forgotten_password_still_asks_for_the_app_code(): void
    {
        $this->masterWithApp('forgetful.master@example.com');
        Mail::fake();
        $this->postJson('/api/auth/forgot-password', ['email' => 'forgetful.master@example.com'])->assertOk();
        $code = Mail::sent(PasswordResetCode::class)->first()->code;

        $this->postJson('/api/auth/reset-password', ['email' => 'forgetful.master@example.com', 'code' => $code, 'password' => 'Fresh-master-pass-9', 'password_confirmation' => 'Fresh-master-pass-9'])
            ->assertOk()->assertJsonPath('two_factor', 'verify')->assertJsonMissingPath('token');
    }

    public function test_a_master_admin_resets_a_colleagues_app_after_a_lost_phone(): void
    {
        $colleague = $this->masterWithApp('lost.phone@example.com');
        $colleague->createToken('Old phone');
        $me = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($me);

        $this->getJson('/api/admin/admin-accounts')->assertOk()->assertJsonFragment(['email' => 'lost.phone@example.com', 'two_factor' => 'on']);
        $this->putJson("/api/admin/admin-accounts/{$colleague->id}", ['reset_two_factor' => true])->assertOk()->assertJsonPath('data.two_factor', 'required');
        $this->assertFalse($colleague->fresh()->hasTwoFactor());
        $this->assertSame(0, $colleague->tokens()->count());
        $this->putJson("/api/admin/admin-accounts/{$me->id}", ['reset_two_factor' => true])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $this->login('lost.phone@example.com')->assertJsonPath('two_factor', 'setup');
    }
}
