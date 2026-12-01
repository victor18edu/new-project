<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Run the migrations */
    public function up(): void
    {
        Schema::table('whatsapp_attendances', function (Blueprint $table): void {
            $table->foreignId('whatsapp_instance_id')
                ->nullable()
                ->after('contact_id')
                ->constrained('whatsapp_instances')
                ->nullOnDelete();
            $table->index(['whatsapp_instance_id', 'contact_id', 'status'], 'whatsapp_attendances_instance_contact_status_idx');
        });

        $instanceId = DB::table('whatsapp_instances')->orderBy('id')->value('id');

        if ($instanceId !== null) {
            DB::table('whatsapp_attendances')
                ->whereNull('whatsapp_instance_id')
                ->update(['whatsapp_instance_id' => $instanceId]);
        }
    }

    /** Reverse the migrations */
    public function down(): void
    {
        Schema::table('whatsapp_attendances', function (Blueprint $table): void {
            $table->dropIndex('whatsapp_attendances_instance_contact_status_idx');
            $table->dropConstrainedForeignId('whatsapp_instance_id');
        });
    }
};
