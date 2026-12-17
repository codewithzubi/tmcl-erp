<?php

namespace App\Support;

use Closure;

// Validation rule: the name must not already exist (ignoring case and
// surrounding spaces) among rows matching $where, other than $ignoreId.
// Records link to these setup lists by name, so " chiller 1" and
// "Chiller 1" must count as the same name.
class UniqueName
{
    // $column: the name column (suppliers keep it in supplier_name).
    public static function rule(string $modelClass, ?int $ignoreId = null, array $where = [], string $column = 'name'): Closure
    {
        return function (string $attribute, $value, Closure $fail) use ($modelClass, $ignoreId, $where, $column) {
            if (! is_string($value)) {
                return;
            }
            $exists = $modelClass::query()
                ->where($where)
                ->whereRaw('LOWER(TRIM('.$column.')) = ?', [mb_strtolower(trim($value))])
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists();
            if ($exists) {
                $fail('This name already exists.');
            }
        };
    }
}
