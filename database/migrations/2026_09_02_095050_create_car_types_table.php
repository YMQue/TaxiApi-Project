<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('car_types', function (Blueprint $table) {
            $table->id();
            $table->enum('type',['Economy' , 'Comfort' , 'XL']);
            $table->string('icon')->nullable();
            $table->decimal('base_fare', 10, 2)->nullable();
            $table->decimal('per_km', 10, 2)->nullable();
            $table->decimal('per_minute', 10, 2)->nullable();
            $table->decimal('min_fare', 10, 2)->nullable();            
            $table->float('capacity')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('car_types');
    }
};
