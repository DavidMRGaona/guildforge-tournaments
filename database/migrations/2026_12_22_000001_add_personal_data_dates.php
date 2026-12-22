<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments_tournaments', function (Blueprint $table): void {
            // The guests' retention period counts from here. Tournaments cancelled before this
            // column existed have none: TournamentEndRule takes their last change instead
            $table->dateTime('cancelled_at')->nullable();
        });

        Schema::table('tournaments_participants', function (Blueprint $table): void {
            // When a guest's name, address and links were erased
            $table->dateTime('anonymized_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tournaments_participants', function (Blueprint $table): void {
            $table->dropColumn('anonymized_at');
        });

        Schema::table('tournaments_tournaments', function (Blueprint $table): void {
            $table->dropColumn('cancelled_at');
        });
    }
};
