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
        Schema::create('withdrawal_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->onDelete('cascade');
            $table->decimal('amount', 10, 2);
            $table->string('method')->nullable();
            $table->string('bank_name');
            $table->string('account_number');
            $table->string('iban')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected','cancelled'])->default('pending');
            $table->text('admin_note')->nullable();
            
           

            $table->timestamp('processed_at')->nullable();
            $table->timestamps();


               $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('withdrawal_requests');
    }
};
