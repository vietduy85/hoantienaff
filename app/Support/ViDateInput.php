<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Ô nhập ngày dạng dd/mm/yyyy (thay `<input type="date">` vốn hiện theo ngôn ngữ trình duyệt).
 *
 * - normalize(): trước khi validate, đổi "22/11/2026" → "2026-11-22". Giá trị sai (31/02/2026, chữ…)
 *   để nguyên để rule `date` báo lỗi. Vẫn nhận sẵn Y-m-d (API/test cũ).
 * - display(): giá trị lưu (Carbon hoặc Y-m-d) → "dd/mm/yyyy" để điền lại vào ô.
 */
final class ViDateInput
{
    public const PLACEHOLDER = 'dd/mm/yyyy';

    /** @param  array<int, string>  $fields */
    public static function normalize(Request $request, array $fields): void
    {
        $merge = [];
        foreach ($fields as $field) {
            $value = $request->input($field);
            if (is_string($value) && preg_match('#^\s*(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})\s*$#', $value, $m)
                && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                $merge[$field] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
        }
        if ($merge !== []) {
            $request->merge($merge);
        }
    }

    public static function display(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }
        $value = trim((string) $value);
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $value, $m)) {
            return $m[3].'/'.$m[2].'/'.$m[1];
        }

        return $value;
    }

    /**
     * Giá trị ISO của ô `<x-vi-date>` → chữ hiển thị theo mode (khớp `viDateFormat()` ở
     * resources/js/vi-date.js): date `Y-m-d` → dd/mm/yyyy, month `Y-m` → mm/yyyy,
     * datetime `Y-m-dTH:i` → dd/mm/yyyy hh:mm. Không đọc được ⇒ `''`.
     */
    public static function displayMode(string $mode, mixed $value): string
    {
        $value = trim((string) $value);

        return match ($mode) {
            'month' => preg_match('#^(\d{4})-(\d{2})#', $value, $m) ? "{$m[2]}/{$m[1]}" : '',
            'datetime' => preg_match('#^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2})#', $value, $m) ? "{$m[3]}/{$m[2]}/{$m[1]} {$m[4]}" : '',
            default => preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $value, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '',
        };
    }
}
