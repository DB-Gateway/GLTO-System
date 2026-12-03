<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A readable OR/CR pair differs from system data and needs upload confirmation. */
class RegistrationOverrideRequired extends ValidationException
{
    public function __construct(array $errors, public readonly array $mismatches)
    {
        $validator = Validator::make([], []);
        foreach ($errors as $field => $messages) {
            foreach ((array) $messages as $message) {
                $validator->errors()->add($field, $message);
            }
        }

        parent::__construct($validator);
    }

    public function render(Request $request): ?JsonResponse
    {
        // Standard form submissions keep Laravel's validation redirect and file controls.
        if (! $request->expectsJson()) {
            return null;
        }

        return response()->json([
            'message' => 'The uploaded OR/CR does not match the system. Continue uploading these files? Saved vehicle details will stay the same.',
            'errors' => $this->errors(),
            'mismatch_required' => true,
            'mismatches' => $this->mismatches,
        ], 422);
    }
}
