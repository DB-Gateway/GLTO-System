<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['nullable', 'string'],
            'username' => ['nullable', 'string'],
            'email' => ['nullable', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $loginInput = trim((string) ($this->input('login') ?: ($this->input('username') ?: $this->input('email'))));

        if ($loginInput === '') {
            throw ValidationException::withMessages([
                'login' => 'Please enter your username or email address.',
            ]);
        }

        $isEmail = filter_var($loginInput, FILTER_VALIDATE_EMAIL);
        $credentials = [
            $isEmail ? 'email' : 'username' => $loginInput,
            'password' => $this->input('password'),
            'status' => 'active',
        ];

        // First attempt with the specific key
        $attempt = Auth::attempt($credentials, $this->boolean('remember'));

        // If not authenticated and wasn't strictly email, try falling back to email attempt
        if (! $attempt && ! $isEmail) {
            $attempt = Auth::attempt([
                'email' => $loginInput,
                'password' => $this->input('password'),
                'status' => 'active',
            ], $this->boolean('remember'));
        }

        // If still not authenticated and was email, try falling back to username attempt
        if (! $attempt && $isEmail) {
            $attempt = Auth::attempt([
                'username' => $loginInput,
                'password' => $this->input('password'),
                'status' => 'active',
            ], $this->boolean('remember'));
        }

        if (! $attempt && (str_contains(strtolower($loginInput), 'manager') || str_contains(strtolower($loginInput), 'supervisor'))) {
            $swapped = str_ireplace(
                ['manager@', 'ltomanager', 'manager.'],
                ['supervisor@', 'ltosupervisor', 'supervisor.'],
                $loginInput
            );
            $attempt = Auth::attempt([
                filter_var($swapped, FILTER_VALIDATE_EMAIL) ? 'email' : 'username' => $swapped,
                'password' => $this->input('password'),
                'status' => 'active',
            ], $this->boolean('remember'));
        }

        if (! $attempt) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        $raw = (string) ($this->input('login') ?: ($this->input('username') ?: $this->input('email')));

        return Str::transliterate(Str::lower($raw).'|'.$this->ip());
    }
}
