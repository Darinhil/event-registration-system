<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The check-in desk lists check-ins newest first, a page at a time. */
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->index(['checked_in_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex(['checked_in_at', 'id']);
        });
    }
};
