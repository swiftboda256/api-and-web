<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which other vehicle types' requests a vehicle type also receives, e.g. Car XL riders
     * also get Car requests. One-way: Car riders don't get Car XL requests unless set too.
     */
    public function up(): void
    {
        Schema::create('vehicle_type_serves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('served_vehicle_type_id')->constrained('vehicle_types')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['vehicle_type_id', 'served_vehicle_type_id']);
            $table->index('served_vehicle_type_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_type_serves');
    }
};
