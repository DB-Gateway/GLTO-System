<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->timestamp('imported_closed_at')->nullable();
            $table->foreignId('imported_closed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('imported_registration_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lto_record_id')->constrained('lto_records')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('disk', 80);
            $table->string('path', 1024);
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['lto_record_id', 'document_type'], 'imported_registration_record_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imported_registration_documents');

        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('imported_closed_by');
            $table->dropColumn('imported_closed_at');
        });
    }
};
