<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 150);
            $table->string('user_role', 60)->nullable()->index();
            $table->string('module', 60)->index();
            $table->string('action', 100)->index();
            $table->text('description');
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 180)->nullable();
            $table->string('method', 10)->nullable();
            $table->string('route_name', 120)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('undo_handler', 80)->nullable();
            $table->json('undo_payload')->nullable();
            $table->boolean('is_undoable')->default(false)->index();
            $table->timestamp('undone_at')->nullable()->index();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('undone_by_name', 150)->nullable();
            $table->text('undo_notes')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id'], 'idx_user_activity_subject');
            $table->index('created_at', 'idx_user_activity_created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activity_logs');
    }
};
