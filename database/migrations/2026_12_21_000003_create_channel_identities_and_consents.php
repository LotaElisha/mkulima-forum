<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per address on a messaging channel. user_id stays null while
        // the number matches an account whose owner has not confirmed it.
        Schema::create('channel_identities', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 20);
            $table->string('external_id', 191);
            $table->string('display_name')->nullable();
            $table->string('link_method', 20)->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamps();

            $table->unique(['channel', 'external_id']);
            $table->index(['user_id', 'channel']);
        });

        // Append-only. The latest row for a user and purpose is the answer, and
        // the earlier ones are the proof of what was agreed and when.
        Schema::create('consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 40);
            $table->boolean('granted');
            $table->string('policy_version', 20);
            $table->string('channel', 20);
            $table->timestamp('recorded_at');

            $table->index(['user_id', 'purpose', 'id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('profile_flag', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('profile_flag');
        });
        Schema::dropIfExists('consents');
        Schema::dropIfExists('channel_identities');
    }
};
