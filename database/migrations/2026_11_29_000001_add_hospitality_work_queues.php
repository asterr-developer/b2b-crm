<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotel_waitlist', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_request_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('hotel_room_type_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('rooms');
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });
        Schema::create('company_room_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hotel_room_type_id')->constrained()->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('price', 10, 2);
            $table->timestamps();
            $table->unique(['company_id', 'hotel_room_type_id', 'starts_on', 'ends_on'], 'company_room_rates_period_unique');
        });
        Schema::create('erp_payment_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('fingerprint', 64)->unique();
            $table->json('details');
            $table->timestamp('created_at');
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->index(['department_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_payment_discrepancies');
        Schema::dropIfExists('company_room_rates');
        Schema::dropIfExists('hotel_waitlist');
    }
};
