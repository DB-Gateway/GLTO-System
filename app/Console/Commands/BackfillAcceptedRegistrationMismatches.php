<?php

namespace App\Console\Commands;

use App\Models\LtoRecord;
use App\Models\PaymentRequestItem;
use App\Services\RegistrationDocumentAcceptance;
use App\Services\RegistrationDocumentVerification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class BackfillAcceptedRegistrationMismatches extends Command
{
    protected $signature = 'registration:backfill-accepted-mismatches';

    protected $description = 'Record accepted field differences for current, previously acknowledged OR/CR pairs';

    public function handle(RegistrationDocumentVerification $verification, RegistrationDocumentAcceptance $acceptance): int
    {
        $updated = 0;
        $skipped = 0;
        $pending = fn (Builder $query) => $query->whereNotNull('mismatch_accepted_signature')->whereNull('accepted_mismatches');

        PaymentRequestItem::whereHas('registrationDocuments', $pending)->chunkById(100, function ($items) use ($verification, $acceptance, &$updated, &$skipped) {
            foreach ($items as $item) {
                $count = DB::transaction(function () use ($item, $verification, $acceptance) {
                    $locked = PaymentRequestItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
                    $vehicle = $verification->vehicleForItem($locked);
                    $documents = $locked->registrationDocuments()->lockForUpdate()->get()->all();

                    return $this->backfill($documents, $vehicle, $verification, $acceptance);
                });
                $updated += $count;
                $skipped += $count === 0 ? 1 : 0;
            }
        });

        LtoRecord::whereHas('importedRegistrationDocuments', $pending)->chunkById(100, function ($records) use ($verification, $acceptance, &$updated, &$skipped) {
            foreach ($records as $record) {
                $count = DB::transaction(function () use ($record, $verification, $acceptance) {
                    $locked = LtoRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
                    $vehicle = app(\App\Services\RegistrationDocumentContext::class)->forRecord($locked);
                    $documents = $locked->importedRegistrationDocuments()->lockForUpdate()->get()->all();

                    return $this->backfill($documents, $vehicle, $verification, $acceptance);
                });
                $updated += $count;
                $skipped += $count === 0 ? 1 : 0;
            }
        });

        $this->info("Backfilled {$updated} document(s); skipped {$skipped} stale, incomplete or unreadable pair(s).");

        return self::SUCCESS;
    }

    private function backfill(array $documents, array $vehicle, RegistrationDocumentVerification $verification, RegistrationDocumentAcceptance $acceptance): int
    {
        if (! $acceptance->storedPairAcknowledged($documents, $vehicle)) {
            return 0;
        }
        try {
            $mismatches = $verification->mismatchesForFiles([], $vehicle, storedDocuments: $documents);
        } catch (Throwable) {
            return 0;
        }
        $updated = 0;
        foreach ($documents as $document) {
            if ($document->accepted_mismatches === null) {
                $document->update(['accepted_mismatches' => $acceptance->forDocument($mismatches, $document->document_type)]);
                $updated++;
            }
        }

        return $updated;
    }
}
