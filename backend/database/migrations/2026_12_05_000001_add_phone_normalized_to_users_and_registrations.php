<?php

use App\Support\Identity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phone numbers are stored as people typed them ("012 345 678", "+855 12345678"), so an exact
 * comparison treats one number as several: people could not sign in to the account they registered
 * with, and the check-in desk could not find them by phone. Each row also keeps the number in one
 * canonical form (Identity::phone) to match on. The numbers as typed are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone_normalized', 32)->nullable()->after('phone')->index();
        });
        Schema::table('registrations', function (Blueprint $table): void {
            $table->string('phone_normalized', 32)->nullable()->after('phone');
            $table->index(['event_id', 'phone_normalized']);
        });

        DB::table('users')->whereNotNull('phone')->select(['id', 'phone'])->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('users')->where('id', $row->id)->update(['phone_normalized' => Identity::phone($row->phone)]);
            }
        });
        DB::table('registrations')->select(['id', 'phone', 'telephone'])->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                $phone = Identity::phone($row->phone) ?? Identity::phone($row->telephone);
                if ($phone) DB::table('registrations')->where('id', $row->id)->update(['phone_normalized' => $phone]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropIndex(['event_id', 'phone_normalized']);
            $table->dropColumn('phone_normalized');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['phone_normalized']);
            $table->dropColumn('phone_normalized');
        });
    }
};
