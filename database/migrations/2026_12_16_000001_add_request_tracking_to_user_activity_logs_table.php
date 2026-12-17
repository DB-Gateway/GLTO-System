<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_activity_logs')) {
            return;
        }

        Schema::table('user_activity_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('user_activity_logs', 'payment_request_id')) {
                $table->unsignedBigInteger('payment_request_id')->nullable()->after('subject_id');
                $table->index('payment_request_id', 'idx_user_activity_payment_request');
            }
            if (! Schema::hasColumn('user_activity_logs', 'is_admin_undo')) {
                $table->boolean('is_admin_undo')->default(false)->after('is_undoable');
                $table->index('is_admin_undo', 'idx_user_activity_admin_undo');
            }
        });

        // Backfill existing rows cleanly so existing request actions immediately show accurate X/Y counts.
        DB::table('user_activity_logs')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $updates = [];
                    $action = (string) ($row->action ?? '');
                    $isAdminUndo = in_array($action, [
                        'admin.activity.undone',
                        'rfp.undo',
                        'transfer.admin.undo',
                        'transmittal.signed_scan.admin_undone',
                        'transmittal.bank_receipt.admin_undone',
                    ], true) || str_starts_with($action, 'admin.registration.undo.');

                    if ($isAdminUndo && ! $row->is_admin_undo) {
                        $updates['is_admin_undo'] = true;
                    }

                    if ($row->payment_request_id === null) {
                        $rfpId = null;
                        if ($row->subject_type === \App\Models\PaymentRequest::class && $row->subject_id) {
                            $rfpId = (int) $row->subject_id;
                        } else {
                            $payload = is_string($row->undo_payload) ? json_decode($row->undo_payload, true) : null;
                            if (is_array($payload)) {
                                if (! empty($payload['rfp_id'])) {
                                    $rfpId = (int) $payload['rfp_id'];
                                } elseif (! empty($payload['rfp']['id'])) {
                                    $rfpId = (int) $payload['rfp']['id'];
                                } elseif (! empty($payload['source_rfp_id'])) {
                                    $rfpId = (int) $payload['source_rfp_id'];
                                }
                            }
                        }
                        if ($rfpId !== null && $rfpId > 0) {
                            $updates['payment_request_id'] = $rfpId;
                        }
                    }

                    if ($updates !== []) {
                        DB::table('user_activity_logs')->where('id', $row->id)->update($updates);
                    }
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_activity_logs')) {
            return;
        }

        Schema::table('user_activity_logs', function (Blueprint $table) {
            if (Schema::hasColumn('user_activity_logs', 'payment_request_id')) {
                $table->dropIndex('idx_user_activity_payment_request');
                $table->dropColumn('payment_request_id');
            }
            if (Schema::hasColumn('user_activity_logs', 'is_admin_undo')) {
                $table->dropIndex('idx_user_activity_admin_undo');
                $table->dropColumn('is_admin_undo');
            }
        });
    }
};
