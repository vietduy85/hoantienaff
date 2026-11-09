<?php

namespace App\Support;

/**
 * Chuẩn hoá cookie ShopeeFood người dùng dán vào: chuỗi `a=b; c=d` dùng nguyên,
 * hoặc JSON xuất từ tiện ích trình duyệt (mảng `{name, value}` hay object `tên => giá trị`).
 */
final class ShopeeFoodCookie
{
    public static function normalize(string $input): string
    {
        $input = trim($input);

        if ($input === '' || ($input[0] !== '[' && $input[0] !== '{')) {
            return $input;
        }

        $decoded = json_decode($input, true);

        if (! is_array($decoded)) {
            return $input;
        }

        $parts = [];

        foreach ($decoded as $key => $item) {
            if (is_array($item)) {
                $name = $item['name'] ?? $item['key'] ?? null;
                $value = $item['value'] ?? null;
            } else {
                $name = $key;
                $value = $item;
            }

            if (is_string($name) && $name !== '' && (is_string($value) || is_numeric($value))) {
                $parts[] = $name.'='.$value;
            }
        }

        return implode('; ', $parts);
    }
}
