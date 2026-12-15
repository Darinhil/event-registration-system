<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * One sign-in per role, to try what each role can reach. Local installs only:
 * php artisan db:seed --class=RoleExamplesSeeder
 */
class RoleExamplesSeeder extends Seeder
{
    public const PASSWORD = 'Example-Pass-123';

    public const ACCOUNTS = [
        'admin' => ['Master Admin Example', 'master.admin@example.com'],
        'event_admin' => ['Event Admin Example', 'event.admin@example.com'],
        'manager' => ['Manager Example', 'manager@example.com'],
        'officer_3' => ['Officer Level 3 Example', 'officer3@example.com'],
        'officer_2' => ['Officer Level 2 Example', 'officer2@example.com'],
        'officer_1' => ['Officer Level 1 Example', 'officer1@example.com'],
        'officer_0' => ['Officer Level 0 Example', 'officer0@example.com'],
        'attendee' => ['Attendee Example', 'attendee@example.com'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) throw new RuntimeException('Example accounts share a known password. Never seed them in production.');

        foreach (self::ACCOUNTS as $role => [$name, $email]) {
            User::updateOrCreate(['email' => $email], ['name' => $name, 'role' => $role, 'password' => self::PASSWORD, 'must_change_password' => false]);
        }
    }
}
