<?php

use App\Http\Controllers\AdminActivityLogController;
use App\Http\Controllers\AdminImportedTimelineController;
use App\Http\Controllers\AdminRecordMaintenanceController;
use App\Http\Controllers\AreaTransferController;
use App\Http\Controllers\CancelledRegistrationUploadController;
use App\Http\Controllers\CustomerTransmittalController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseBackupController;
use App\Http\Controllers\DealerReceiptConfirmationController;
use App\Http\Controllers\DealerReceiptDocumentController;
use App\Http\Controllers\DealershipBranchController;
use App\Http\Controllers\ImportedRegistrationController;
use App\Http\Controllers\LtoDataResetController;
use App\Http\Controllers\LtoRecordController;
use App\Http\Controllers\LtoTablePreferenceController;
use App\Http\Controllers\ManualVehicleDocumentController;
use App\Http\Controllers\ModelFeeReferenceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentRequestController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TablePreferenceController;
use App\Http\Controllers\UnifiedProcessingController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VehicleReceiptController;
use App\Http\Controllers\VehicleRegistrationController;
use App\Http\Controllers\WebPushController;
use App\Http\Middleware\CompletedActionNavigation;
use App\Http\Middleware\EnforceRolePermissions;
use App\Http\Middleware\LogUserActivity;
use App\Http\Middleware\RestrictGmAccess;
use App\Http\Middleware\SerializeVehicleImport;
use App\Http\Middleware\VerifyNotificationAccount;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

// These routes only read or update the signed-in account's own inbox and device.
Route::middleware(['auth', VerifyNotificationAccount::class, 'throttle:120,1'])->prefix('notifications')->name('notifications.')->group(function () {
    Route::get('/', [NotificationController::class, 'index'])->name('index');
    Route::patch('/read-all', [NotificationController::class, 'readAll'])->name('read-all');
    Route::patch('/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification')->name('read');
    Route::get('/{notification}/open', [NotificationController::class, 'open'])->whereUuid('notification')->name('open');
    Route::get('/{notification}/preview', [NotificationController::class, 'preview'])->whereUuid('notification')->name('preview');
    Route::post('/push/subscription', [WebPushController::class, 'store'])->name('push.store');
    Route::delete('/push/subscription', [WebPushController::class, 'destroy'])->name('push.destroy');
});

Route::middleware(['auth', RestrictGmAccess::class, EnforceRolePermissions::class, LogUserActivity::class, CompletedActionNavigation::class])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/customer-transmittals', [CustomerTransmittalController::class, 'index'])->name('customer-transmittals.index');
    Route::get('/customer-transmittals/create', [CustomerTransmittalController::class, 'create'])->name('customer-transmittals.create');
    Route::post('/customer-transmittals', [CustomerTransmittalController::class, 'store'])->name('customer-transmittals.store');
    Route::match(['post', 'patch'], '/customer-transmittals/bank-transmittal', [LtoRecordController::class, 'batchUpdateBankTransmittal'])->name('customer-transmittals.bank-transmittal.batch');
    Route::get('/customer-transmittals/{transmittal}', [CustomerTransmittalController::class, 'show'])->name('customer-transmittals.show');
    Route::get('/customer-transmittals/{transmittal}/export', [CustomerTransmittalController::class, 'export'])->name('customer-transmittals.export');
    Route::get('/customer-transmittals/{transmittal}/print', [CustomerTransmittalController::class, 'print'])->name('customer-transmittals.print');
    Route::post('/customer-transmittals/{transmittal}/signed-scan', [CustomerTransmittalController::class, 'upload'])->name('customer-transmittals.upload');
    Route::post('/customer-transmittals/{transmittal}/signed-scan/undo', [CustomerTransmittalController::class, 'undo'])->name('customer-transmittals.undo');
    Route::post('/customer-transmittals/{transmittal}/refresh', [CustomerTransmittalController::class, 'refresh'])->name('customer-transmittals.refresh');
    Route::get('/customer-transmittals/{transmittal}/signed-scan', [CustomerTransmittalController::class, 'preview'])->name('customer-transmittals.preview');
    Route::post('/customer-transmittals/{transmittal}/bank-receipt', [CustomerTransmittalController::class, 'uploadBankReceipt'])->name('customer-transmittals.bank-receipt.upload');
    Route::post('/customer-transmittals/{transmittal}/bank-receipt/undo', [CustomerTransmittalController::class, 'undoBankReceipt'])->name('customer-transmittals.bank-receipt.undo');
    Route::get('/customer-transmittals/{transmittal}/bank-receipt', [CustomerTransmittalController::class, 'previewBankReceipt'])->name('customer-transmittals.bank-receipt.preview');
    Route::post('/customer-transmittals/{transmittal}/admin/undo-scan', [AdminRecordMaintenanceController::class, 'undoTransmittalScan'])->middleware('throttle:10,1')->name('customer-transmittals.admin.undo-scan');
    Route::post('/customer-transmittals/{transmittal}/admin/undo-bank-receipt', [AdminRecordMaintenanceController::class, 'undoTransmittalBankReceipt'])->middleware('throttle:10,1')->name('customer-transmittals.admin.undo-bank-receipt');
    Route::delete('/customer-transmittals/{transmittal}/admin', [AdminRecordMaintenanceController::class, 'destroyTransmittal'])->middleware('throttle:10,1')->name('customer-transmittals.admin.destroy');

    // LTO Records - shared viewing/export plus Staff-only encoding and import.
    Route::get('/lto/search', [UnifiedProcessingController::class, 'index'])->name('lto.search');
    Route::post('/lto/manual-document/extract', [ManualVehicleDocumentController::class, 'extract'])->middleware('throttle:20,1')->name('lto.manual-document.extract');
    Route::get('/lto/manual-document/preview', [ManualVehicleDocumentController::class, 'preview'])->name('lto.manual-document.preview');
    Route::get('/lto/{record}/manual-source', [ManualVehicleDocumentController::class, 'savedPreview'])->name('lto.manual-source.preview');
    Route::get('/lto/export', [LtoRecordController::class, 'export'])->name('lto.export');
    Route::post('/lto/export/table', [UnifiedProcessingController::class, 'exportTable'])->name('lto.export.table');
    Route::get('/lto/import/activity', [LtoRecordController::class, 'importActivityStatus'])->name('lto.import.activity');
    Route::middleware(SerializeVehicleImport::class)->group(function () {
        Route::get('/lto/import', [LtoRecordController::class, 'importReview'])->block(300, 10)->name('lto.import.review');
        Route::post('/lto/import', [LtoRecordController::class, 'import'])->block(300, 10)->name('lto.import');
        Route::post('/lto/import/remove-record', [LtoRecordController::class, 'removeImportRecord'])->block(300, 10)->name('lto.import.remove');
        Route::post('/lto/import/confirm', [LtoRecordController::class, 'confirmImport'])->block(300, 10)->name('lto.import.confirm');
        Route::post('/lto/import/minimize', [LtoRecordController::class, 'minimizeImport'])->block(300, 10)->name('lto.import.minimize');
        Route::post('/lto/import/cancel', [LtoRecordController::class, 'cancelImport'])->block(300, 10)->name('lto.import.cancel');
    });
    Route::post('/lto/{record}/imported-registration-documents', [ImportedRegistrationController::class, 'store'])->name('lto.imported-registration.upload');
    Route::post('/lto/{record}/imported-registration-undo', [AdminImportedTimelineController::class, 'undo'])->name('lto.imported-timeline.undo');
    Route::get('/lto/{record}/imported-registration-undo/{audit}/download', [AdminImportedTimelineController::class, 'download'])->whereNumber('audit')->name('lto.imported-timeline.download');
    Route::post('/lto/{record}/imported-registration-documents/{document}/undo', [ImportedRegistrationController::class, 'undo'])->name('lto.imported-registration.undo');
    Route::get('/lto/{record}/imported-registration-documents/{document}', [ImportedRegistrationController::class, 'download'])->name('lto.imported-registration.download');
    Route::get('/lto/{record}/imported-registration-documents/{document}/preview', [ImportedRegistrationController::class, 'preview'])->name('lto.imported-registration.preview');
    Route::match(['get', 'head', 'post'], '/lto/{record}/receipt', [VehicleReceiptController::class, 'show'])->name('lto.receipt');
    Route::match(['get', 'head', 'post'], '/lto/{record}/receipt/pdf', [VehicleReceiptController::class, 'pdf'])->name('lto.receipt.pdf');
    Route::patch('/lto/{record}/receipt-confirmation', [DealerReceiptConfirmationController::class, 'update'])->name('lto.receipt-confirmation.update');
    Route::post('/lto/{record}/cr-reminder/acknowledge', [DealerReceiptConfirmationController::class, 'acknowledgeCrReminder'])->name('lto.cr-reminder.acknowledge');
    Route::patch('/lto/{record}/receipt-recipient', [DealerReceiptConfirmationController::class, 'updateRecipient'])->name('lto.receipt-recipient.update');
    Route::post('/lto/{record}/receipt-confirmation/undo', [DealerReceiptConfirmationController::class, 'undo'])->name('lto.receipt-confirmation.undo');
    Route::post('/lto/{record}/receipt-documents', [DealerReceiptDocumentController::class, 'store'])->name('lto.receipt-documents.upload');
    Route::post('/lto/{record}/receipt-documents/{document}/undo', [DealerReceiptDocumentController::class, 'undo'])->name('lto.receipt-documents.undo');
    Route::post('/lto/{record}/admin/undo-dealer-receipt', [AdminRecordMaintenanceController::class, 'undoDealerReceiptConfirmation'])->middleware('throttle:15,1')->name('lto.admin.undo-dealer-receipt');
    Route::post('/lto/{record}/admin/undo-dealer-receipt-document/{document}', [AdminRecordMaintenanceController::class, 'undoDealerReceiptDocument'])->middleware('throttle:15,1')->name('lto.admin.undo-dealer-receipt-document');
    Route::post('/lto/{record}/admin/undo-bank-transmittal', [AdminRecordMaintenanceController::class, 'undoBankTransmittal'])->middleware('throttle:15,1')->name('lto.admin.undo-bank-transmittal');
    Route::get('/lto/{record}/receipt-documents/{document}', [DealerReceiptDocumentController::class, 'download'])->name('lto.receipt-documents.download');
    Route::get('/lto/{record}/receipt-documents/{document}/preview', [DealerReceiptDocumentController::class, 'preview'])->name('lto.receipt-documents.preview');
    // Retained legacy URLs are intentionally omitted from the permission map and return 403 for every role.
    Route::post('/lto/assign-processor', [LtoRecordController::class, 'assignProcessor'])->name('lto.assign');
    Route::patch('/lto/{record}/status', [LtoRecordController::class, 'updateStatus'])->name('lto.status');
    Route::patch('/lto/{record}/physical-plate', [LtoRecordController::class, 'updatePhysicalPlate'])->name('lto.physical-plate.update');
    Route::patch('/lto/{record}/original-cr', [LtoRecordController::class, 'updateOriginalCr'])->name('lto.original-cr.update');
    Route::patch('/lto/{record}/bank-transmittal', [LtoRecordController::class, 'updateBankTransmittal'])->name('lto.bank-transmittal.update');
    Route::post('/lto/{record}/accepted-mismatch/ignore', [LtoRecordController::class, 'ignoreAcceptedMismatch'])->name('lto.accepted-mismatch.ignore');
    Route::resource('lto', LtoRecordController::class)->parameters(['lto' => 'record']);

    // Request for Payment (RFP) Forms
    Route::post('/rfp/{rfp}/undo', [AdminRecordMaintenanceController::class, 'undo'])->middleware('throttle:10,1')->name('rfp.undo');
    Route::get('/rfp/{rfp}/admin-undo-archive/{audit}', [AdminRecordMaintenanceController::class, 'downloadArchivedDocument'])->whereNumber('audit')->name('rfp.admin-undo-archive.download');
    Route::post('/rfp/{rfp}/vehicles/{item}/admin-undo/{action}', [AdminRecordMaintenanceController::class, 'undoRegistration'])->middleware('throttle:10,1')->whereIn('action', ['document', 'plate', 'verification', 'original_cr'])->name('rfp.admin-registration.undo');
    Route::delete('/rfp/{rfp}', [AdminRecordMaintenanceController::class, 'destroy'])->name('rfp.destroy');
    Route::get('/rfp/series', [PaymentRequestController::class, 'series'])->name('rfp.series');
    Route::post('/rfp/short-payment-draft', [PaymentRequestController::class, 'storeShortPaymentDraft'])->name('rfp.short-payment-draft.store');
    Route::patch('/rfp/short-payment-draft/{draft}', [PaymentRequestController::class, 'updateShortPaymentDraft'])->where('draft', '[A-Za-z0-9-]+')->name('rfp.short-payment-draft.update');
    Route::delete('/rfp/short-payment-draft/{draft}', [AdminRecordMaintenanceController::class, 'destroyShortPaymentDraft'])->middleware('throttle:10,1')->name('rfp.short-payment-draft.destroy');
    Route::post('/rfp/draft/preview', [PaymentRequestController::class, 'previewDraft'])->name('rfp.draft.preview');
    Route::get('/rfp/queue', [PaymentRequestController::class, 'queue'])->name('rfp.queue');
    Route::get('/rfp/timeline', [PaymentRequestController::class, 'timeline'])->name('rfp.timeline');
    Route::get('/rfp/import', [PaymentRequestController::class, 'import'])->name('rfp.import');
    Route::post('/rfp/import/preview', [PaymentRequestController::class, 'importPreview'])->middleware('throttle:20,1')->name('rfp.import.preview');
    Route::post('/rfp/import', [PaymentRequestController::class, 'importStore'])->name('rfp.import.store');
    Route::get('/rfp/export', [PaymentRequestController::class, 'exportQueue'])->name('rfp.export.list');
    Route::get('/rfp/{rfp}/export', [PaymentRequestController::class, 'export'])->name('rfp.export');
    Route::get('/rfp/{rfp}/print', [PaymentRequestController::class, 'print'])->name('rfp.print');
    Route::post('/rfp/batch-approve', [PaymentRequestController::class, 'batchApprove'])->name('rfp.batch.approve');
    Route::post('/rfp/batch-reject', [PaymentRequestController::class, 'batchReject'])->name('rfp.batch.reject');
    Route::post('/rfp/{rfp}/approve', [PaymentRequestController::class, 'approve'])->name('rfp.approve');
    Route::post('/rfp/{rfp}/reject', [PaymentRequestController::class, 'reject'])->name('rfp.reject');
    Route::post('/rfp/{rfp}/paid', [PaymentRequestController::class, 'markPaid'])->name('rfp.paid');
    Route::post('/rfp/{rfp}/short-payment-decision', [PaymentRequestController::class, 'decideShortPayment'])->name('rfp.short-payment-decision');
    Route::post('/rfp/{rfp}/vehicles/{item}/registration-documents', [VehicleRegistrationController::class, 'store'])->name('rfp.registration.upload');
    Route::patch('/rfp/{rfp}/vehicles/{item}/physical-plate', [VehicleRegistrationController::class, 'updatePhysicalPlate'])->name('rfp.registration.physical-plate');
    Route::patch('/rfp/{rfp}/vehicles/{item}/original-cr', [VehicleRegistrationController::class, 'updateOriginalCr'])->name('rfp.registration.original-cr');
    Route::post('/rfp/{rfp}/vehicles/{item}/registration/reopen', [VehicleRegistrationController::class, 'reopenRequest'])->name('rfp.registration.reopen');
    Route::post('/rfp/{rfp}/vehicles/{item}/registration/save', [VehicleRegistrationController::class, 'saveRequest'])->name('rfp.registration.save');
    Route::post('/rfp/{rfp}/vehicles/{item}/registration-documents/{document}/undo', [VehicleRegistrationController::class, 'undo'])->name('rfp.registration.undo');
    Route::get('/rfp/{rfp}/vehicles/{item}/registration-documents/{document}', [VehicleRegistrationController::class, 'download'])->name('rfp.registration.download');
    Route::post('/rfp/{rfp}/vehicles/{item}/registration/verify', [VehicleRegistrationController::class, 'verify'])->name('rfp.registration.verify');
    Route::get('/rfp/{rfp}/vehicles/{item}/registration-documents/{document}/preview', [VehicleRegistrationController::class, 'preview'])->name('rfp.registration.preview');
    Route::post('/rfp/{rfp}/finish', [VehicleRegistrationController::class, 'finish'])->name('rfp.finish');
    Route::post('/rfp/{rfp}/registration/close', [VehicleRegistrationController::class, 'close'])->name('rfp.registration.close');
    Route::get('/registration/cancelled-history', [CancelledRegistrationUploadController::class, 'index'])->name('registration.cancelled-history.index');
    Route::post('/registration/cancelled-history', [CancelledRegistrationUploadController::class, 'store'])->name('registration.cancelled-history.store');
    Route::delete('/registration/cancelled-history', [CancelledRegistrationUploadController::class, 'destroy'])->middleware('throttle:30,1')->name('registration.cancelled-history.destroy');
    Route::get('/rfp/{rfp}/activity', [VehicleRegistrationController::class, 'activityStatus'])->name('rfp.activity');
    Route::post('/rfp/{rfp}/activity/acquire', [VehicleRegistrationController::class, 'acquireActivity'])->name('rfp.activity.acquire');
    Route::post('/rfp/{rfp}/activity/release', [VehicleRegistrationController::class, 'releaseActivity'])->name('rfp.activity.release');
    Route::resource('rfp', PaymentRequestController::class)->except(['edit', 'update', 'destroy']);

    // Area Transfer Processing
    Route::get('/transfers', [AreaTransferController::class, 'index'])->name('transfers.index');
    Route::get('/transfers/export', [AreaTransferController::class, 'export'])->name('transfers.export');
    Route::get('/transfers/suggest-series', [AreaTransferController::class, 'suggestSeries'])->name('transfers.suggest-series');
    Route::post('/transfers/check-series', [AreaTransferController::class, 'checkSeries'])->name('transfers.check-series');
    Route::post('/transfers/accept-return', [AreaTransferController::class, 'acceptReturn'])->name('transfers.accept-return');
    Route::post('/transfers', [AreaTransferController::class, 'store'])->name('transfers.store');
    Route::get('/transfers/{transfer}', [AreaTransferController::class, 'show'])->name('transfers.show');
    Route::get('/transfers/{transfer}/documents/{document}', [AreaTransferController::class, 'downloadDocument'])->name('transfers.documents.download');
    Route::get('/transfers/{transfer}/documents/{document}/preview', [AreaTransferController::class, 'previewDocument'])->name('transfers.documents.preview');
    Route::post('/transfers/{transfer}/documents', [AreaTransferController::class, 'updateDocuments'])->name('transfers.documents.update');
    Route::post('/transfers/{transfer}/resubmit', [AreaTransferController::class, 'resubmit'])->name('transfers.resubmit');
    Route::post('/transfers/{transfer}/accept', [AreaTransferController::class, 'accept'])->name('transfers.accept');
    Route::post('/transfers/{transfer}/assign', [AreaTransferController::class, 'assign'])->name('transfers.assign');
    Route::post('/transfers/{transfer}/assignment/undo', [AreaTransferController::class, 'undoAssignment'])->name('transfers.assignment.undo');
    Route::post('/transfers/{transfer}/undo', [AdminRecordMaintenanceController::class, 'undoTransfer'])->middleware('throttle:10,1')->name('transfers.admin.undo');
    Route::post('/transfers/{transfer}/admin/undo-document/{document}', [AdminRecordMaintenanceController::class, 'undoTransferDocument'])->middleware('throttle:15,1')->name('transfers.admin.undo-document');
    Route::delete('/transfers/{transfer}/admin', [AdminRecordMaintenanceController::class, 'destroyTransfer'])->middleware('throttle:10,1')->name('transfers.admin.destroy');
    Route::post('/transfers/{transfer}/reject', [AreaTransferController::class, 'reject'])->name('transfers.reject');
    Route::post('/transfers/{transfer}/cancel', [AreaTransferController::class, 'cancel'])->name('transfers.cancel');

    // Fee management is available to active LTO Admins.
    Route::get('/fees/export', [ModelFeeReferenceController::class, 'export'])->name('fees.export');
    Route::get('/fees/import', [ModelFeeReferenceController::class, 'importReview'])->name('fees.import.review');
    Route::post('/fees/import/preview', [ModelFeeReferenceController::class, 'previewImport'])->name('fees.import.preview');
    Route::post('/fees/import/confirm', [ModelFeeReferenceController::class, 'confirmImport'])->name('fees.import.confirm');
    Route::post('/fees/import/cancel', [ModelFeeReferenceController::class, 'cancelImport'])->name('fees.import.cancel');
    Route::patch('/fees/area/{area}', [ModelFeeReferenceController::class, 'updateArea'])->name('fees.area.update');
    Route::get('/api/fees/lookup', [ModelFeeReferenceController::class, 'getFee'])->name('fees.lookup');
    Route::resource('fees', ModelFeeReferenceController::class)->except(['create', 'show', 'edit']);

    // User Management (ITAdmin)
    Route::get('/branches', [DealershipBranchController::class, 'index'])->name('branches.index');
    Route::post('/branches', [DealershipBranchController::class, 'store'])->name('branches.store');
    Route::put('/users/{targetUser}/reset-password', [UserController::class, 'resetPassword'])
        ->middleware('throttle:10,1')->name('users.password.reset');
    Route::resource('users', UserController::class)->except(['create', 'show', 'edit'])->parameters(['users' => 'targetUser']);

    Route::middleware('can:administer-processing-records')->group(function () {
        Route::get('/admin/activity-logs', [AdminActivityLogController::class, 'index'])->name('admin.activity-logs.index');
        Route::post('/admin/activity-logs/{log}/undo', [AdminActivityLogController::class, 'undo'])
            ->middleware('throttle:30,1')->name('admin.activity-logs.undo');
    });

    Route::middleware('can:backup-database')->group(function () {
        Route::get('/admin/database-backup', [DatabaseBackupController::class, 'index'])->name('admin.database-backup.index');
        Route::post('/admin/database-backup', [DatabaseBackupController::class, 'download'])
            ->middleware('throttle:6,1')->name('admin.database-backup.download');
        Route::post('/admin/database-backup/pending-uploads', [DatabaseBackupController::class, 'downloadRecovery'])
            ->middleware('throttle:6,1')->name('admin.database-backup.pending-uploads');
        Route::post('/admin/database-backup/snapshots/{snapshot}', [DatabaseBackupController::class, 'downloadRecovery'])
            ->where('snapshot', '[A-Za-z0-9_-]+')->middleware('throttle:6,1')->name('admin.database-backup.snapshot');
    });

    Route::middleware('can:reset-lto-data')->group(function () {
        Route::get('/admin/reset-lto-data', [LtoDataResetController::class, 'index'])->name('admin.lto-data-reset.index');
        Route::delete('/admin/reset-lto-data', [LtoDataResetController::class, 'destroy'])
            ->middleware('throttle:6,1')->name('admin.lto-data-reset.destroy');
    });

    // Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/lto-table-preferences', [LtoTablePreferenceController::class, 'update'])->name('profile.lto-table-preferences.update');
    Route::patch('/profile/table-preferences/{table}', [TablePreferenceController::class, 'update'])
        ->where('table', '[a-z][a-z0-9_-]{0,79}')->name('profile.table-preferences.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
