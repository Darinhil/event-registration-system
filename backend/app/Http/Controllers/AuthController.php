<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Mail\PasswordResetCode;
use App\Models\User;
use App\Support\Identity;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'identifier' => ['required', 'string', 'max:150'], 'password' => ['required', 'string', 'min:8']]);
        $identifier = trim($data['identifier']);
        $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false;

        if ($isEmail) {
            $request->validate(['identifier' => ['email', 'unique:users,email']]);
            $account = ['email' => $identifier, 'phone' => null];
        } else {
            // One account per phone number however it is written: "012 345 678" and "+855 12345678" are the same number.
            $request->validate(['identifier' => ['regex:/^[+]?[0-9][0-9\s().-]{7,24}$/', function (string $attribute, mixed $value, \Closure $fail): void {
                if (User::where('phone_normalized', Identity::phone($value))->exists()) $fail('An account with this phone number already exists. Sign in instead.');
            }]]);
            $account = ['email' => null, 'phone' => $identifier];
        }

        $user = User::create([...$account, 'name' => $data['name'], 'password' => $data['password'], 'role' => 'attendee']);
        return response()->json(['data' => new UserResource($user), 'token' => $this->issueToken($user)], 201);
    }

    public function login(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:150'], 'password' => ['required']]);
        $identifier = trim($data['identifier']);
        // A phone number signs in however it is written. Older data can hold two accounts for one number,
        // so the password decides which one is meant.
        $phone = Identity::phone($identifier);
        $user = User::where('email', $identifier)->orWhere('phone', $identifier)
            ->when($phone, fn ($query) => $query->orWhere('phone_normalized', $phone))
            ->orderBy('id')->get()
            ->first(fn (User $candidate) => Hash::check($data['password'], $candidate->password));
        abort_unless($user, 422, 'Invalid credentials.');
        if ($user->requiresTwoFactor() || $user->hasTwoFactor()) return $this->twoFactorChallenge($user);
        return response()->json(['data' => new UserResource($user), 'token' => $this->issueToken($user)]);
    }

    /** How long the code step may take after the password, and how many wrong codes it allows. */
    private const TWO_FACTOR_MINUTES = 10;
    private const TWO_FACTOR_ATTEMPTS = 5;
    private const RECOVERY_CODE_COUNT = 8;

    /**
     * The password was right, but no sign-in yet: the app asks for the authenticator code. Someone who
     * must use two-step sign-in and hasn't set it up gets the key to add to their app first.
     */
    private function twoFactorChallenge(User $user): \Illuminate\Http\JsonResponse
    {
        $challenge = Crypt::encryptString(json_encode(['user' => $user->id, 'expires' => now()->addMinutes(self::TWO_FACTOR_MINUTES)->timestamp, 'nonce' => Str::random(16)]));
        if ($user->hasTwoFactor()) return response()->json(['two_factor' => 'verify', 'challenge' => $challenge]);

        // A key not yet confirmed is kept, so signing in again shows the same QR code.
        if (! $user->two_factor_secret) $user->forceFill(['two_factor_secret' => Totp::secret()])->save();
        $account = $user->email ?: ($user->phone ?: $user->name);

        return response()->json(['two_factor' => 'setup', 'challenge' => $challenge, 'setup' => [
            'secret' => $user->two_factor_secret,
            'uri' => Totp::uri($user->two_factor_secret, $account, (string) (config('mail.from.name') ?: config('app.name'))),
        ]]);
    }

    /** The second step: a code from the app (or a backup code) finishes signing in; the first one also switches it on. */
    public function twoFactor(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string'], 'code' => ['nullable', 'string', 'max:20'], 'recovery_code' => ['nullable', 'string', 'max:20']]);
        $again = fn () => throw ValidationException::withMessages(['challenge' => 'Signing in took too long. Please sign in again.']);
        try {
            $challenge = json_decode(Crypt::decryptString($data['challenge']), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $again();
        }
        if (($challenge['expires'] ?? 0) < now()->timestamp) $again();
        $user = User::find($challenge['user'] ?? null);
        if (! $user || ! $user->two_factor_secret) $again();

        $attempts = 'two-factor-attempts:'.$challenge['nonce'];
        if (Cache::get($attempts, 0) >= self::TWO_FACTOR_ATTEMPTS) throw ValidationException::withMessages(['challenge' => 'Too many wrong codes. Please sign in again.']);
        $wrong = function (string $field, string $message) use ($attempts): never {
            Cache::put($attempts, Cache::get($attempts, 0) + 1, now()->addMinutes(self::TWO_FACTOR_MINUTES));
            throw ValidationException::withMessages([$field => $message]);
        };

        $settingUp = ! $user->hasTwoFactor();
        $recoveryCode = strtolower(trim((string) ($data['recovery_code'] ?? '')));
        if ($recoveryCode !== '' && ! $settingUp) {
            $codes = $user->two_factor_recovery_codes ?? [];
            $used = collect($codes)->search(fn (string $hash) => Hash::check($recoveryCode, $hash));
            if ($used === false) $wrong('recovery_code', 'That backup code isn’t right, or it was already used.');
            unset($codes[$used]);
            $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
            \App\Models\ActivityLog::record('account.backup_code_used', $user, ['backup_codes_left' => count($codes)], $user->name, $user);
        } else {
            $step = Totp::match($user->two_factor_secret, preg_replace('/\s/', '', (string) ($data['code'] ?? '')));
            // A code already used to sign in can't be used again.
            if ($step === null || ($user->two_factor_last_step !== null && $step <= $user->two_factor_last_step)) {
                $wrong('code', 'That code isn’t right. Enter the 6-digit code your authenticator app shows now.');
            }
            $user->forceFill(['two_factor_last_step' => $step])->save();
        }
        Cache::forget($attempts);

        $response = ['data' => new UserResource($user), 'token' => $this->issueToken($user)];
        if ($settingUp) {
            $response['recovery_codes'] = $this->newRecoveryCodes($user);
            $user->forceFill(['two_factor_confirmed_at' => now()])->save();
            \App\Models\ActivityLog::record('account.two_factor_enabled', $user, [], $user->name, $user);
        } else {
            $response['backup_codes_left'] = count($user->two_factor_recovery_codes ?? []);
        }

        return response()->json($response);
    }

    /** Fresh one-time backup codes ("abcd-2345", no look-alike 0/o or 1/l): shown once, stored hashed. */
    private function newRecoveryCodes(User $user): array
    {
        $part = fn () => implode('', array_map(fn () => 'abcdefghjkmnpqrstuvwxyz23456789'[random_int(0, 30)], range(1, 4)));
        $codes = collect(range(1, self::RECOVERY_CODE_COUNT))->map(fn () => $part().'-'.$part())->all();
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn (string $code) => Hash::make($code), $codes)])->save();

        return $codes;
    }

    /** How long an emailed reset code works, how many wrong tries it survives, and how soon another can be sent. */
    private const RESET_CODE_MINUTES = 15;
    private const RESET_CODE_ATTEMPTS = 5;
    private const RESET_CODE_RESEND_SECONDS = 60;

    /**
     * "Forgot password?": emails a 6-digit code. The answer is the same whether or not an account uses
     * the address, so the form can't be used to find out who has one.
     */
    public function sendResetCode(Request $request): \Illuminate\Http\JsonResponse
    {
        $email = trim($request->validate(['email' => ['required', 'email', 'max:150']])['email']);
        $sent = response()->json(['message' => 'If an account uses this email, a 6-digit code is on its way. Check your inbox and spam folder.', 'minutes' => self::RESET_CODE_MINUTES]);

        $user = User::where('email', $email)->first();
        if (! $user) return $sent;
        $previous = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        // Asking again straight away keeps the code already sent.
        if ($previous && now()->subSeconds(self::RESET_CODE_RESEND_SECONDS)->lt($previous->created_at)) return $sent;

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::table('password_reset_tokens')->updateOrInsert(['email' => $user->email], ['token' => Hash::make($code), 'attempts' => 0, 'created_at' => now()]);
        try {
            Mail::to($user->email)->send(new PasswordResetCode($user->name, $code, self::RESET_CODE_MINUTES));
        } catch (\Throwable $exception) {
            report($exception);
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            abort(503, 'The email couldn’t be sent right now. Please try again in a few minutes.');
        }

        return $sent;
    }

    /** Sets a new password with the emailed code, signs every device out, and signs this one in. */
    public function resetPassword(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'confirmed', 'min:8'],
        ]);
        $email = trim($data['email']);
        $user = User::where('email', $email)->first();
        $reset = $user ? DB::table('password_reset_tokens')->where('email', $user->email)->first() : null;
        $invalid = fn (string $message) => throw ValidationException::withMessages(['code' => $message]);

        if (! $reset || now()->subMinutes(self::RESET_CODE_MINUTES)->gt($reset->created_at)) $invalid('This code has expired or isn’t right. Ask for a new code.');
        if (! Hash::check($data['code'], $reset->token)) {
            $left = self::RESET_CODE_ATTEMPTS - $reset->attempts - 1;
            if ($left <= 0) {
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                $invalid('Too many wrong codes. Ask for a new code.');
            }
            DB::table('password_reset_tokens')->where('email', $user->email)->increment('attempts');
            $invalid($left === 1 ? 'That code isn’t right. You have 1 try left.' : "That code isn’t right. You have {$left} tries left.");
        }
        // Staff passwords open the admin tools, so they are also checked against known leaked passwords.
        if ($user->isStaff()) $request->validate(['password' => [Password::min(8)->uncompromised()]]);

        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $user->update(['password' => $data['password'], 'must_change_password' => false]);
        $user->tokens()->delete();
        \App\Models\ActivityLog::record('account.password_reset_by_email', $user, [], $user->name, $user);
        // The emailed code replaces the password, not the authenticator code.
        if ($user->requiresTwoFactor() || $user->hasTwoFactor()) {
            $challenge = $this->twoFactorChallenge($user);

            return $challenge->setData([...$challenge->getData(true), 'message' => 'Your password has been changed.']);
        }

        return response()->json(['data' => new UserResource($user->fresh()), 'token' => $this->issueToken($user), 'message' => 'Your password has been changed.']);
    }

    public function logout(Request $request): \Illuminate\Http\JsonResponse { $request->user()->currentAccessToken()?->delete(); return response()->json(['message' => 'Logged out.']); }

    // Staff tokens can open the admin tools, so they expire after a working day (and the browser signs staff out
    // after inactivity, frontend/src/utils/idleLogout.js). Attendees stay signed in while they use the site, so the
    // phone they registered on still opens their pass on every event day; any sign-in unused for
    // AppServiceProvider::SIGN_IN_IDLE_DAYS stops working. Each is named after its device for "Signed-in devices".
    private function issueToken(User $user): string
    {
        return $user->createToken(self::deviceName(request()->userAgent()), ['*'], $user->isStaff() ? now()->addHours(12) : null)->plainTextToken;
    }

    /** "Chrome on Windows", "Safari on iPhone"… from the browser's user agent; "Web browser" when it can't tell. */
    public static function deviceName(?string $agent): string
    {
        $agent = (string) $agent;
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => null,
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'Mac',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $browser && $system ? "{$browser} on {$system}" : ($browser ?? $system ?? 'Web browser');
    }
}
