<?php

namespace App\Support;

/**
 * CSV cell hardening shared by exports and downloadable reports.
 *
 * Spreadsheet apps execute text cells that begin with = + - @ (or control
 * characters such as tab/CR). Prefixing such a cell with an apostrophe keeps
 * the visible value while forcing the spreadsheet to treat it as text.
 */
final class Csv
{
    public static function sanitizeCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r|]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * Encode one quoted, formula-safe CSV line.
     *
     * @param  array<int, mixed>  $values
     */
    public static function line(array $values): string
    {
        return implode(',', array_map(function (mixed $value): string {
            $value = (string) static::sanitizeCell((string) $value);

            return '"'.str_replace('"', '""', $value).'"';
        }, $values));
    }
}
