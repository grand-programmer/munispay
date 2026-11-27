<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('munis_payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('application_id')->index();
            $table->char('transaction_key', 64)->unique();
            $table->string('bid', 255);
            $table->string('tid', 255);
            $table->string('sid', 255);
            $table->string('currency', 16);
            $table->unsignedBigInteger('amount_minor');
            $table->string('document_number', 255);
            $table->string('document_date', 255);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('munis_payments');
    }
};
