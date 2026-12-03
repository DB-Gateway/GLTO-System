<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UppercaseCustomerName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && mb_strtoupper($value, 'UTF-8') !== $value) {
            $fail('CUSTOMER NAME must be entered in ALL CAPS.');
        }
    }
}
