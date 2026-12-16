<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * How staff are organised: their position (one each), the teams (projects) they work in, and what they
 * may do in each team's approvals, from Maker to Approver. One person can be in several teams with a
 * different authority in each; a team keeps its people when it is archived.
 */
return new class extends Migration
{
    private const TEAMS = ['Management', 'Operation', 'CREFA', 'ESCM', 'AWR', 'CLIMART', 'GROWTH-2', 'PV-SKILL', 'FNC', 'CHILL', 'SIDA CSO'];
    private const POSITIONS = ['Executive Director', 'Senior Manager', 'Manager', 'Coordinator', 'Officer', 'Assistant', 'Volunteer', 'Intern', 'Others'];

    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('positions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('team_authorities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('authority', 20);
            $table->timestamps();
            $table->unique(['team_id', 'user_id', 'authority']);
            $table->index(['team_id', 'authority']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('position_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('finance_budgets', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
        });

        $now = now();
        DB::table('teams')->insert(array_map(fn (string $name) => ['name' => $name, 'created_at' => $now, 'updated_at' => $now], self::TEAMS));
        DB::table('positions')->insert(array_map(fn (string $name, int $index) => ['name' => $name, 'sort_order' => $index + 1, 'created_at' => $now, 'updated_at' => $now], self::POSITIONS, array_keys(self::POSITIONS)));
    }

    public function down(): void
    {
        Schema::table('finance_budgets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_id');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('position_id');
        });
        Schema::dropIfExists('team_authorities');
        Schema::dropIfExists('positions');
        Schema::dropIfExists('teams');
    }
};
