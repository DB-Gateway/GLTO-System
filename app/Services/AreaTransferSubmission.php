<?php

namespace App\Services;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AreaTransferSubmission
{
    /** Save a rejected request's attachments, or copy them to a fresh transfer attempt. */
    public function reviseRejected(AreaTransferRequest $transfer, User $user, array $files, array $removeIds, ?array $retry = null): AreaTransferRequest
    {
        $createdPaths = [];

        try {
            $saved = DB::transaction(function () use ($transfer, $user, $files, $removeIds, $retry, &$createdPaths) {
                LtoRecord::whereKey($transfer->lto_record_id)->lockForUpdate()->firstOrFail();
                $current = AreaTransferRequest::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
                abort_unless($current->canBeResubmittedBy($user), 403, 'This rejected transfer can no longer be changed.');

                $documents = $current->documents()->lockForUpdate()->get();
                if ($removeIds !== []) {
                    throw ValidationException::withMessages(['remove_documents' => 'Previously sent attachments must remain in the transfer history. Add the corrected files instead.']);
                }
                if (count($files) > AreaTransferDocument::MAX_FILES) {
                    throw ValidationException::withMessages(['documents' => 'You may add up to 10 new attachments at a time.']);
                }

                $saved = $current;
                if ($retry !== null) {
                    if ($retry['to_area'] === RfpRates::canonicalArea($current->from_area)) {
                        throw ValidationException::withMessages(['to_area' => 'Choose a destination different from the current area.']);
                    }
                    $saved = AreaTransferRequest::create([
                        'lto_record_id' => $current->lto_record_id,
                        'from_area' => $current->from_area,
                        'to_area' => $retry['to_area'],
                        'request_series_code' => RfpSeries::reserveCode(null, $current->vehicle->brand ?: 'HONDA', $retry['to_area'], now('Asia/Manila')->toDateString()),
                        'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                        'requested_by' => $user->id,
                        'transfer_notes' => $retry['transfer_notes'],
                    ]);
                    foreach ($documents as $document) {
                        $path = 'transfer-documents/'.$saved->id.'/'.Str::uuid().'.'.pathinfo($document->path, PATHINFO_EXTENSION);
                        $createdPaths[] = ['disk' => 'local', 'path' => $path];
                        $stream = Storage::disk($document->disk)->readStream($document->path);
                        if (! is_resource($stream)) {
                            throw new RuntimeException('An existing transfer attachment could not be read.');
                        }
                        try {
                            if (! Storage::disk('local')->put($path, $stream, ['visibility' => 'private'])) {
                                throw new RuntimeException('An existing transfer attachment could not be copied.');
                            }
                        } finally {
                            fclose($stream);
                        }
                        $saved->documents()->create(array_merge($document->only(['original_name', 'mime_type', 'size']), ['disk' => 'local', 'path' => $path]));
                    }
                    $current->vehicle->update([
                        'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                        'transfer_from_area' => $current->from_area,
                        'transfer_to_area' => $retry['to_area'],
                    ]);
                }

                foreach ($files as $file) {
                    $directory = 'transfer-documents/'.$saved->id;
                    $filename = $file->hashName();
                    $path = $directory.'/'.$filename;
                    $createdPaths[] = ['disk' => 'local', 'path' => $path];
                    if (! Storage::disk('local')->putFileAs($directory, $file, $filename, ['visibility' => 'private'])) {
                        throw new RuntimeException('Transfer document storage did not return a path.');
                    }
                    $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'transfer-document';
                    $saved->documents()->create([
                        'disk' => 'local', 'path' => $path, 'original_name' => mb_substr($name, 0, 255),
                        'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
                    ]);
                }

                return $saved;
            });
        } catch (Throwable $exception) {
            $this->cleanup($createdPaths);
            if ($exception instanceof ValidationException || $exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
            report($exception);
            throw ValidationException::withMessages(['documents' => 'The attachments could not be saved. Select your new files again and retry.']);
        }

        return $saved;
    }

    private function cleanup(array $paths): void
    {
        foreach ($paths as $file) {
            try {
                if (! Storage::disk($file['disk'])->delete($file['path'])) {
                    report(new RuntimeException('A transfer attachment could not be removed from storage.'));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** @param array<int, UploadedFile> $files */
    public function create(array $attributes, array $files, Closure $updateTargets): AreaTransferRequest
    {
        $paths = [];
        $storage = Storage::disk('local');

        try {
            return DB::transaction(function () use ($attributes, $files, $updateTargets, &$paths, $storage) {
                $transfer = AreaTransferRequest::create($attributes);

                foreach ($files as $file) {
                    $directory = 'transfer-documents/'.$transfer->id;
                    $filename = $file->hashName();
                    $paths[] = $directory.'/'.$filename;
                    if (! $storage->putFileAs($directory, $file, $filename, ['visibility' => 'private'])) {
                        throw new RuntimeException('Transfer document storage did not return a path.');
                    }

                    $originalName = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                    $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?? '';
                    $transfer->documents()->create([
                        'disk' => 'local',
                        'path' => $directory.'/'.$filename,
                        'original_name' => mb_substr($originalName ?: 'transfer-document', 0, 255),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                    ]);
                }

                $updateTargets();

                return $transfer;
            });
        } catch (Throwable $exception) {
            foreach ($paths as $path) {
                try {
                    if (! $storage->delete($path)) {
                        report(new RuntimeException('An uncommitted transfer document could not be removed.'));
                    }
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            report($exception);
            throw ValidationException::withMessages([
                'documents' => 'The transfer could not be saved. Please select your documents again and retry.',
            ]);
        }
    }
}
