<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stores the exact context/critic output behind an AI abstract so that
     * RAGAS can evaluate faithfulness and the doctor can audit the draft.
     */
    public function up(): void
    {
        Schema::table('soap_notes', function (Blueprint $table) {
            $table->longText('ai_context_snapshot')
                ->nullable()
                ->after('ai_verified_by');

            $table->json('ai_critic_report')
                ->nullable()
                ->after('ai_context_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('soap_notes', function (Blueprint $table) {
            $table->dropColumn(['ai_critic_report', 'ai_context_snapshot']);
        });
    }
};
