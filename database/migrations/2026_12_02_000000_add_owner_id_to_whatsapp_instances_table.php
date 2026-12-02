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
        Schema::table('whatsapp_instances', function (Blueprint $table): void {
            $table->foreignId('owner_id')
                ->nullable()
                ->after('id')
                ->constrained('users')
                ->nullOnDelete();
        });

        $adminId = DB::table('users')
            ->where('role', 'admin')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->value('id');

        if ($adminId !== null) {
            DB::table('whatsapp_instances')
                ->whereNull('owner_id')
                ->update(['owner_id' => $adminId]);
        }
    }

    /** Reverse the migrations */
    public function down(): void
    {
        Schema::table('whatsapp_instances', function (Blueprint $table): void {
            $table->dropForeign(['owner_id']);
            $table->dropColumn('owner_id');
        });
    }
};
