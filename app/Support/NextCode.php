<?php

namespace App\Support;

// Next sequential code like "CH-0003" / "DOC-0012": highest number already
// used in $column (among rows matching $where) + 1, zero-padded to 4 digits.
class NextCode
{
    public static function for(string $modelClass, string $column, string $prefix, array $where = []): string
    {
        $max = 0;
        foreach ($modelClass::query()->where($where)->whereNotNull($column)->pluck($column) as $code) {
            $n = (int) preg_replace('/\D/', '', (string) $code);
            if ($n > $max) {
                $max = $n;
            }
        }

        return sprintf('%s-%04d', $prefix, $max + 1);
    }
}
