<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A non-overridable OR/CR validation failure that still carries read-only field comparisons. */
class RegistrationValidationFailed extends ValidationException
{
    public function __construct(array $errors, public readonly array $mismatches = [])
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
            'message' => $this->getMessage(),
            'errors' => $this->errors(),
            'mismatch_required' => false,
            'mismatches' => $this->mismatches,
        ], 422);
    }
}
