<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomato_pilot_cases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('submission_id');
            $table->string('symptoms', 1000);
            $table->text('photo_base64');
            $table->string('photo_mime', 32);
            $table->char('payload_hash', 64);
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reply_sw', 1500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('received_at');
            $table->unique(['tenant_id', 'farmer_id', 'submission_id']);
            $table->index(['tenant_id', 'reviewed_at', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomato_pilot_cases');
    }
};
