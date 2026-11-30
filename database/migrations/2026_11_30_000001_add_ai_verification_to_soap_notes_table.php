<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soap_notes', function (Blueprint $table) {
            $table->boolean('ai_verified_by_doctor')
                ->default(false)
                ->after('ai_summary');

            $table->timestamp('ai_verified_at')
                ->nullable()
                ->after('ai_verified_by_doctor');

            $table->foreignId('ai_verified_by')
                ->nullable()
                ->after('ai_verified_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('soap_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_verified_by');
            $table->dropColumn(['ai_verified_at', 'ai_verified_by_doctor']);
        });
    }
};
