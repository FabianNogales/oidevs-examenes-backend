<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * A CI identifies one person: it cannot repeat across students, teachers or staff accounts.
 */
class IdentityNumberAvailable implements ValidationRule
{
    private const SOURCES = [
        'students' => 'identity_number',
        'teachers' => 'identity_number',
        'users' => 'staff_identity_number',
    ];

    /**
     * @param  array<string, int|null>  $ignore  Own record per table, e.g. ['teachers' => 5, 'users' => 9].
     */
    public function __construct(private readonly array $ignore = []) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }
        foreach (self::SOURCES as $table => $column) {
            $query = DB::table($table)->whereRaw("TRIM({$column}) = ?", [trim($value)]);
            if (($this->ignore[$table] ?? null) !== null) {
                $query->where('id', '!=', $this->ignore[$table]);
            }
            if ($query->exists()) {
                $fail('El CI ya está registrado en el sistema.');

                return;
            }
        }
    }
}
