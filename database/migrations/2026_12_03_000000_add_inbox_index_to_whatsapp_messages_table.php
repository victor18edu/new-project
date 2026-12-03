<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Acelera a lista de conversas (MAX(id) por contato/instância) e o polling
     * de mensagens, que filtram por contato + instância e ordenam por id.
     */
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->index(
                ['contact_id', 'whatsapp_instance_id', 'id'],
                'whatsapp_messages_contact_instance_id_idx',
            );
        });
    }

    /** Reverse the migration */
    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->dropIndex('whatsapp_messages_contact_instance_id_idx');
        });
    }
};
