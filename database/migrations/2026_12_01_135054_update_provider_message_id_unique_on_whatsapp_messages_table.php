<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Run the migrations */
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->dropUnique(['provider_message_id']);
            $table->unique(['whatsapp_instance_id', 'provider_message_id'], 'whatsapp_messages_instance_provider_message_id_unique');
        });
    }

    /** Reverse the migrations */
    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->dropUnique('whatsapp_messages_instance_provider_message_id_unique');
            $table->unique('provider_message_id');
        });
    }
};
