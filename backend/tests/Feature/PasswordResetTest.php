<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCode;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    /** Asks for a code for $email and returns the one emailed (null when nothing was sent). */
    private function requestCode(string $email): ?string
    {
        Mail::fake();
        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk()->assertJsonPath('minutes', 15);
        $sent = Mail::sent(PasswordResetCode::class)->first();

        return $sent?->code;
    }

    private function reset(string $email, string $code, string $password = 'A-brand-new-pass-1')
    {
        return $this->postJson('/api/auth/reset-password', ['email' => $email, 'code' => $code, 'password' => $password, 'password_confirmation' => $password]);
    }

    public function test_a_person_resets_their_password_with_the_emailed_code_and_every_old_sign_in_ends(): void
    {
        $user = User::factory()->create(['email' => 'forgetful@example.com', 'password' => 'Old-password-1']);
        $oldToken = $user->createToken('Chrome on Windows')->plainTextToken;

        $code = $this->requestCode('forgetful@example.com');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        Mail::assertSent(PasswordResetCode::class, fn ($mail) => $mail->hasTo('forgetful@example.com'));

        $response = $this->reset('forgetful@example.com', $code)->assertOk();
        $this->assertTrue(Hash::check('A-brand-new-pass-1', $user->fresh()->password));
        $this->assertNotEmpty($response->json('token'));
        // The old sign-ins stop working; the code can't be used twice.
        $this->assertSame(1, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/me')->assertUnauthorized();
        $this->reset('forgetful@example.com', $code)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertTrue(ActivityLog::where('action', 'account.password_reset_by_email')->where('actor_id', $user->id)->exists());
    }

    public function test_the_answer_is_the_same_for_an_email_nobody_uses(): void
    {
        $known = User::factory()->create(['email' => 'known@example.com']);
        Mail::fake();
        $forKnown = $this->postJson('/api/auth/forgot-password', ['email' => $known->email])->assertOk()->json();
        $forUnknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();

        $this->assertSame($forKnown, $forUnknown);
        Mail::assertSentCount(1);
    }

    public function test_a_code_stops_working_after_five_wrong_tries(): void
    {
        User::factory()->create(['email' => 'guessed@example.com']);
        $code = $this->requestCode('guessed@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach ([4, 3, 2, 1] as $left) {
            $this->reset('guessed@example.com', $wrong)->assertUnprocessable()->assertJsonPath('errors.code.0', $left === 1 ? 'That code isn’t right. You have 1 try left.' : "That code isn’t right. You have {$left} tries left.");
        }
        $this->reset('guessed@example.com', $wrong)->assertJsonPath('errors.code.0', 'Too many wrong codes. Ask for a new code.');
        // Even the right code no longer works.
        $this->reset('guessed@example.com', $code)->assertJsonPath('errors.code.0', 'This code has expired or isn’t right. Ask for a new code.');
    }

    public function test_a_code_expires_after_fifteen_minutes(): void
    {
        User::factory()->create(['email' => 'slow@example.com']);
        $code = $this->requestCode('slow@example.com');

        $this->travel(16)->minutes();
        $this->reset('slow@example.com', $code)->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_asking_again_within_a_minute_keeps_the_first_code(): void
    {
        User::factory()->create(['email' => 'impatient@example.com']);
        $first = $this->requestCode('impatient@example.com');
        Mail::fake();
        $this->postJson('/api/auth/forgot-password', ['email' => 'impatient@example.com'])->assertOk();
        Mail::assertNothingSent();

        $this->travel(2)->minutes();
        $second = $this->requestCode('impatient@example.com');
        $this->reset('impatient@example.com', $first)->assertUnprocessable();
        $this->reset('impatient@example.com', $second)->assertOk();
    }

    public function test_staff_cannot_reset_to_a_leaked_password(): void
    {
        $this->pwnedResponse = strtoupper(substr(sha1('Password123!'), 5)).':42';
        User::factory()->create(['email' => 'staffer@example.com', 'role' => 'admin']);
        $code = $this->requestCode('staffer@example.com');

        $this->reset('staffer@example.com', $code, 'Password123!')->assertUnprocessable()->assertJsonValidationErrors('password');
        // The code still works for a better password.
        $this->reset('staffer@example.com', $code, 'Quiet-river-stone-58')->assertOk();
    }

    public function test_a_failed_email_says_so_and_leaves_no_code_behind(): void
    {
        User::factory()->create(['email' => 'offline@example.com']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));

        $this->postJson('/api/auth/forgot-password', ['email' => 'offline@example.com'])->assertStatus(503);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'offline@example.com']);
    }
}
