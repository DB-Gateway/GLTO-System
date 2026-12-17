<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class UserPasswordReset
{
    public function reset(User $user, string $password, bool $mustChangePassword = false): void
    {
        DB::transaction(function () use ($user, $password, $mustChangePassword) {
            $user->forceFill([
                'password' => $password,
                'must_change_password' => $mustChangePassword,
                'remember_token' => Str::random(60),
            ])->save();

            if ($user->email !== null && $user->email !== '') {
                Password::deleteToken($user);
            }

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)->delete();
            }
        });
    }
}
