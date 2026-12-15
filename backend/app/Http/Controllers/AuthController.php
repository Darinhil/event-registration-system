<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\Identity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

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
        return response()->json(['data' => new UserResource($user), 'token' => $this->issueToken($user)]);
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
