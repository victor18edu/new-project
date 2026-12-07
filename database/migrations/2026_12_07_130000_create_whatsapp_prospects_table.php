<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_prospects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('whatsapp_instance_id')->constrained('whatsapp_instances')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('whatsapp_agents')->nullOnDelete();
            $table->uuid('batch_id')->nullable();
            $table->string('status', 20)->default('queued');
            $table->unsignedTinyInteger('step')->default(0);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_send_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->text('error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['contact_id', 'whatsapp_instance_id'], 'whatsapp_prospects_contact_instance_unique');
            $table->index(['status', 'next_send_at']);
            $table->index('batch_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_prospects');
    }
};
