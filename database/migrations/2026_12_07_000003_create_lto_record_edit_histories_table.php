<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lto_record_edit_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lto_record_id')->constrained('lto_records')->cascadeOnDelete();
            $table->string('field', 64)->index();
            $table->string('field_label', 120);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('edited_by_name', 150);
            $table->string('edited_by_role', 60)->nullable();
            $table->string('source', 40)->default('manual_edit');
            $table->timestamp('edited_at')->index();
            $table->timestamps();

            $table->index(['lto_record_id', 'field', 'edited_at'], 'idx_lto_edit_history_record_field');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lto_record_edit_histories');
    }
};
