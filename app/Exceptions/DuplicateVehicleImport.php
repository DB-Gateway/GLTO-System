<?php

namespace App\Exceptions;

use RuntimeException;

class DuplicateVehicleImport extends RuntimeException
{
    public function __construct(public readonly array $draft)
    {
        parent::__construct('A saved import draft already exists for this filename.');
    }
}
