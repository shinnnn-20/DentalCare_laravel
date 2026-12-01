<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::rename('appointment_availability_blocks', 'archived_appointment_availability_blocks');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::rename('archived_appointment_availability_blocks', 'appointment_availability_blocks');
    }
};
