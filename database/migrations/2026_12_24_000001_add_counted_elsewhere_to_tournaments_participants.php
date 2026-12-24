<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments_participants', function (Blueprint $table): void {
            // An erased guest who still counts in the event through another registration, never which one.
            // What the ones erased before were cannot be known any more, so they stay unmarked
            $table->boolean('counted_elsewhere')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('tournaments_participants', function (Blueprint $table): void {
            $table->dropColumn('counted_elsewhere');
        });
    }
};
