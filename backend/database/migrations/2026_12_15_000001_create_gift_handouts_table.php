<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One gift per registration, recorded by the staff member who handed it over. */
    public function up(): void
    {
        Schema::create('gift_handouts', function (Blueprint $table): void {
            $table->id();
            // Unique: two desks scanning the same pass at once can't both hand out a gift.
            $table->foreignId('registration_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('given_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('given_at');
            $table->timestamps();
            $table->index(['event_id', 'given_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_handouts');
    }
};
