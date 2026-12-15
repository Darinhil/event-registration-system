<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Answers attendees give on their pass after check-in: the gift, and when they answered (photo consent already has a column). */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->boolean('gift_received')->nullable()->after('photo_consent');
            $table->timestamp('after_check_in_answered_at')->nullable()->after('gift_received');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn(['gift_received', 'after_check_in_answered_at']);
        });
    }
};
