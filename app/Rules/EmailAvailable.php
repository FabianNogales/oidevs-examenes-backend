<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * Emails are compared without case or surrounding spaces, so Juan@ and juan@ are the same account.
 */
class EmailAvailable implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        $query = DB::table('users')->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($value))]);
        if ($this->ignoreUserId !== null) {
            $query->where('id', '!=', $this->ignoreUserId);
        }
        if ($query->exists()) {
            $fail('El correo institucional ya está registrado.');
        }
    }
}
