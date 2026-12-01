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
        Schema::create('whatsapp_instances', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 191)->unique();
            $table->string('label', 150);
            $table->string('phone_number', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('status', 30)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('is_active');
        });

        $name = (string) config('services.evolution.instance', 'crm');
        $name = $name !== '' ? $name : 'crm';

        DB::table('whatsapp_instances')->insert([
            'name' => $name,
            'label' => $name === 'crm' ? 'WhatsApp principal' : $name,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Reverse the migrations */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_instances');
    }
};
