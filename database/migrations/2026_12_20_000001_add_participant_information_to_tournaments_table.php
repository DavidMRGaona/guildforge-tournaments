<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «Información para los inscritos»: plain text with links that goes with the mails to the
     * participants and shows on the tournament's page to them and its organizers.
     */
    public function up(): void
    {
        Schema::table('tournaments_tournaments', function (Blueprint $table): void {
            $table->text('participant_information')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tournaments_tournaments', function (Blueprint $table): void {
            $table->dropColumn('participant_information');
        });
    }
};
