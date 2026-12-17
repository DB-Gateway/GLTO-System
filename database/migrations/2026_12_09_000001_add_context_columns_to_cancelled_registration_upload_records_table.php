<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cancelled_registration_upload_records', function (Blueprint $table) {
            if (! Schema::hasColumn('cancelled_registration_upload_records', 'subject_type')) {
                $table->string('subject_type', 64)->nullable()->after('id');
                $table->index(['subject_type', 'item_id'], 'cancelled_reg_uploads_subject_item_idx');
            }
            if (! Schema::hasColumn('cancelled_registration_upload_records', 'payment_request_id')) {
                $table->unsignedBigInteger('payment_request_id')->nullable()->after('subject_type')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('cancelled_registration_upload_records', function (Blueprint $table) {
            if (Schema::hasColumn('cancelled_registration_upload_records', 'payment_request_id')) {
                $table->dropIndex(['payment_request_id']);
                $table->dropColumn('payment_request_id');
            }
            if (Schema::hasColumn('cancelled_registration_upload_records', 'subject_type')) {
                $table->dropIndex('cancelled_reg_uploads_subject_item_idx');
                $table->dropColumn('subject_type');
            }
        });
    }
};
