<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imported_timeline_undo_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lto_record_id')->constrained('lto_records')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->json('previous_state');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imported_timeline_undo_audits');
    }
};
