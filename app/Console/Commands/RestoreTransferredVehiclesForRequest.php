<?php

namespace App\Console\Commands;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Services\LtoRequestWorkflow;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RestoreTransferredVehiclesForRequest extends Command
{
    protected $signature = 'transfers:restore-for-request
        {record_ids* : IDs of the transferred vehicles to restore}
        {--apply : Save the restoration; otherwise only preview it}';

    protected $description = 'Restore selected transferred vehicles to For Request, keeping cancelled RFP history and a private backup';

    public function handle(LtoRequestWorkflow $workflow): int
    {
        $ids = $this->argument('record_ids');
        if (collect($ids)->contains(fn ($id) => ! ctype_digit((string) $id) || (int) $id < 1)) {
            $this->error('Supply positive vehicle record IDs.');

            return self::FAILURE;
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));

        try {
            $result = DB::transaction(function () use ($ids, $workflow) {
                $records = LtoRecord::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                $this->requireState($records->count() === count($ids), 'One or more vehicle records were not found.');
                foreach ($records as $record) {
                    $area = $workflow->areaAliases((string) $record->region);
                    $this->requireState($record->transfer_status === 'Transferred'
                        && $record->transferRequests()->where('status', AreaTransferRequest::STATUS_ACCEPTED)->whereIn('to_area', $area)->exists()
                        && ! $record->isAwaitingTransfer(), "Vehicle {$record->id} must have an accepted transfer to its current region.");
                    $this->requireState(! $record->wasImportedClosed()
                        && in_array(strtoupper(trim((string) $record->status)), ['ENCODED', 'RELEASED', 'FOR REQUEST', 'FUNDS REQUESTED'], true)
                        && in_array(strtoupper(trim((string) $record->yana_status)), ['', 'FOR REQUEST'], true)
                        && in_array(strtoupper(trim((string) $record->short_payment_status)), ['', 'NONE'], true),
                        "Vehicle {$record->id} has registration or short-payment work that must be reviewed before restoration.");
                }

                $requests = PaymentRequest::query()
                    ->whereHas('items', fn (Builder $items) => $items->whereIn('lto_record_id', $ids))
                    ->whereNotIn('status', ['Cancelled', 'Rejected'])->orderBy('id')->lockForUpdate()->get();
                $requests->load(['items.registrationDocuments', 'shortPaymentRfps']);
                foreach ($requests as $rfp) {
                    $this->requireState($rfp->request_type === LtoRequestWorkflow::REGISTRATION
                        && in_array($rfp->status, [PaymentRequest::STATUS_FOR_APPROVAL, 'Processing'], true)
                        && ! $rfp->approved_by && ! $rfp->approved_date && ! $rfp->closed_at && ! $rfp->finished_at
                        && $rfp->items->every(fn ($item) => $item->registrationDocuments->isEmpty() && ! $item->registration_verified_at)
                        && $rfp->shortPaymentRfps->isEmpty(), "RFP {$rfp->id} has progressed beyond an unapproved registration request.");
                    $this->requireState($rfp->items->pluck('lto_record_id')->filter()->diff($ids)->isEmpty(),
                        "RFP {$rfp->id} also covers vehicles outside the selected restoration.");
                }

                $rows = $records->map(fn ($record) => [$record->id, $record->region, $record->status, 'For Request'])->all();
                $changed = $requests->isNotEmpty() || $records->contains(fn ($record) => $record->status !== 'For Request' || $record->yana_status !== 'For Request');
                if (! $this->option('apply') || ! $changed) {
                    return ['rows' => $rows, 'request_ids' => $requests->modelKeys(), 'changed' => $changed, 'backup' => null];
                }

                $backup = 'maintenance/transfers-for-request/'.now('Asia/Manila')->format('Ymd_His').'_'.Str::uuid().'.json';
                $snapshot = [
                    'reason' => 'Restore existing accepted transfers to For Request for destination-region resubmission.',
                    'created_at' => now('Asia/Manila')->toIso8601String(),
                    'records' => $records->map->getAttributes()->all(),
                    'requests' => $requests->map(fn ($rfp) => [
                        'attributes' => $rfp->getAttributes(),
                        'items' => $rfp->items->map->getAttributes()->all(),
                    ])->all(),
                ];
                $this->requireState(Storage::disk('local')->put($backup, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)),
                    'The private backup could not be saved. No records were changed.');

                foreach ($requests as $rfp) {
                    $rfp->update([
                        'status' => 'Cancelled',
                        'notes' => trim(($rfp->notes ? $rfp->notes."\n" : '')
                            .'Cancelled during transfer restoration: return vehicle IDs '.implode(', ', $ids)
                            .' to For Request for destination-region resubmission on '.now('Asia/Manila')->format('Y-m-d H:i:s').'.'),
                    ]);
                }
                foreach ($records as $record) {
                    $record->update(['status' => 'For Request', 'yana_status' => 'For Request']);
                }
                $this->requireState($workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION)->whereKey($ids)->count() === count($ids),
                    'The vehicles could not be restored to the registration request queue. All database changes were rolled back.');

                return ['rows' => $rows, 'request_ids' => $requests->modelKeys(), 'changed' => true, 'backup' => $backup];
            });
        } catch (ValidationException $exception) {
            $this->error($exception->validator->errors()->first());

            return self::FAILURE;
        }

        $this->table(['Vehicle ID', 'Receiving region', 'Previous status', 'Restored status'], $result['rows']);
        $this->line('RFPs to cancel while preserving history: '.(implode(', ', $result['request_ids']) ?: 'none'));
        if ($result['backup']) {
            $this->info('Restored to For Request. Private backup: '.$result['backup']);
        } elseif (! $result['changed']) {
            $this->info('The selected vehicles are already For Request. No changes were needed.');
        } else {
            $this->info('Preview only. Use --apply to save this restoration.');
        }

        return self::SUCCESS;
    }

    private function requireState(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['transfer_restoration' => $message]);
        }
    }
}
