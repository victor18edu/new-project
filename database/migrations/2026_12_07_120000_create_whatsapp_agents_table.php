<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_agents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('type')->default('support');
            $table->string('provider')->default('rules');
            $table->boolean('is_active')->default(true);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('model')->nullable();
            $table->string('base_url')->nullable();
            $table->text('api_key')->nullable();
            $table->text('system_prompt')->nullable();
            $table->text('fallback_message')->nullable();
            $table->unsignedInteger('inactivity_minutes')->default(15);
            $table->boolean('reply_when_no_human_attendance')->default(true);
            $table->boolean('reply_when_human_inactive')->default(true);
            $table->unsignedInteger('cooldown_seconds')->default(60);
            $table->unsignedInteger('context_messages')->default(10);
            $table->json('config')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_agents');
    }
};
