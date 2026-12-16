<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Answers to an event's own questions after check-in, by question id (photo consent and the gift keep their columns). */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->json('after_check_in_answers')->nullable()->after('after_check_in_answered_at');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn('after_check_in_answers');
        });
    }
};
