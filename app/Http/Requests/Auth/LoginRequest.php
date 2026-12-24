<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Concerns\SetsLocaleFromRequest;
use App\Models\User;
use App\Services\Auth\EmailVerificationService;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    use SetsLocaleFromRequest;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email'    => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'locale'   => ['nullable', 'string', 'in:en,ar'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->applyRequestLocale();
    }

    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        // The refusals below are decided before anyone is signed in. A
        // sign-in that is refused straight after still fires the Login
        // event, which records a visit that never happened.
        $user = null;

        $signedIn = Auth::attemptWhen(
            $this->only('email', 'password'),
            function (User $found) use (&$user) {
                $user = $found;

                return $found->hasVerifiedEmail() && $found->accessDenialReason() === null;
            },
            $this->boolean('remember')
        );

        // The callback only runs once the password was right.
        if (! $signedIn && $user === null) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        if (! $user->hasVerifiedEmail()) {
            $this->applyRequestLocale(
                $this->input('locale') ?: $user->language
            );

            $codeSent = app(EmailVerificationService::class)->sendForLogin($user);

            // The other way onto the verification screen. Remembering
            // it here means the screen works the same whether someone
            // arrived by signing up or by signing in to an account
            // that was never verified.
            \App\Support\AuthVerification::rememberPendingEmail($this, $user->email);

            throw ValidationException::withMessages([
                'needs_verification'     => '1',
                'verification_code_sent' => $codeSent ? '1' : '0',
            ]);
        }

        // Covers both the user's own is_active flag and their
        // company's — see User::accessDenialReason(). A deactivated
        // company must not be able to sign in through any of its
        // employees, which the old user-only check allowed.
        if ($denialReason = $user->accessDenialReason()) {
            throw ValidationException::withMessages([
                'email' => __($denialReason),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
