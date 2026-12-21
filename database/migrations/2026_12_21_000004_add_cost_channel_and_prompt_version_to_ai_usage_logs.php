<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The master prompt asks for an ai_usage table. ai_usage_logs is that table
 * under another name and already has a writer, so it gains the missing columns
 * and there is no second place to look.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_logs', function (Blueprint $table) {
            $table->string('channel', 20)->nullable();
            $table->string('prompt_version', 40)->nullable();
            // Null means the price was not known. Zero would mean free.
            $table->decimal('cost_tzs', 12, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_logs', function (Blueprint $table) {
            $table->dropColumn(['channel', 'prompt_version', 'cost_tzs']);
        });
    }
};
