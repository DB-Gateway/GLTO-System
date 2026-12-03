<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

class ExportFilename
{
    public static function make(string $report, User $user, string $extension = 'xlsx'): string
    {
        $name = self::safePart($user->name);
        if ($name === '') {
            $name = self::safePart($user->username) ?: 'User_'.$user->getKey();
        }

        return 'GLS_'.self::safePart($report).'_'.now('Asia/Manila')->format('Y-m-d_H-i-s')
            .'_'.$name.'.'.self::safePart($extension);
    }

    private static function safePart(?string $value): string
    {
        return rtrim(substr(trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', Str::ascii($value ?? '')), '_-'), 0, 80), '_-');
    }
}
