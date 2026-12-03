<?php

namespace App\Services;

use App\Models\LtoRecord;
use Illuminate\Validation\ValidationException;

/** Validate registration vehicles against the same catalog used for pricing. */
class RegistrationFeeValidation
{
    public function messageForRecord(LtoRecord $record): ?string
    {
        $catalog = app(VehicleFeeCatalog::class);
        if ($catalog->resolve($record->brand, $record->model, $record->region)) {
            return null;
        }

        return 'CS No. '.$record->cs_no.': '.$catalog->validationMessage($record->brand, $record->model, $record->region);
    }

    public function errorsByRecord(iterable $records): array
    {
        $errors = [];
        foreach ($records as $record) {
            $message = $this->messageForRecord($record);
            if ($message !== null) {
                $errors[$record->id] = $message;
            }
        }

        return $errors;
    }

    public function errors(iterable $records): array
    {
        return array_values($this->errorsByRecord($records));
    }

    public function validate(iterable $records): void
    {
        if ($errors = $this->errors($records)) {
            throw ValidationException::withMessages(['record_ids' => $errors]);
        }
    }
}
