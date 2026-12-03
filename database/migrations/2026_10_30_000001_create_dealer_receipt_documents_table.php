<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealer_receipt_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lto_record_id')->constrained()->cascadeOnDelete();
            $table->string('document_type');
            $table->string('disk');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['lto_record_id', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealer_receipt_documents');
    }
};
