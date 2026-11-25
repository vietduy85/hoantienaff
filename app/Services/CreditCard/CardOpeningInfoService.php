<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyTemplate;
use App\Models\Setting;
use App\Models\User;

/**
 * Thông tin mở thẻ ở các chỗ đề xuất thẻ (trang "Lựa chọn thẻ"):
 *   - MỘT thông tin Sale chung (tên hiển thị, SĐT, Zalo) — khách liên hệ rồi báo thẻ muốn mở;
 *   - link "Mở thẻ online" riêng từng mẫu thẻ hệ thống + công tắc bật/tắt (không phải thẻ nào cũng có).
 *
 * Lưu ở bảng `settings` (DB chính) — không cần bảng mới. Chỉ để HIỂN THỊ, không đụng cashback/ví.
 * Ai thấy nút: `config('credit_card.open_card_buttons')` = off | admin | all.
 */
class CardOpeningInfoService
{
    public const KEY_SALE_NAME = 'credit_card.open.sale_name';

    public const KEY_SALE_PHONE = 'credit_card.open.sale_phone';

    public const KEY_SALE_ZALO = 'credit_card.open.sale_zalo';

    /** JSON {"<template_id>": {"url": "...", "enabled": true}} */
    public const KEY_LINKS = 'credit_card.open.links';

    public const PHONE_REGEX = '/^\+?[0-9][0-9 .\-]{7,19}$/';

    public const ZALO_REGEX = '#^(\+?[0-9][0-9 .\-]{7,19}|https://(www\.)?zalo\.me/[A-Za-z0-9_./\-]+)$#';

    public function canSee(?User $user): bool
    {
        $mode = (string) config('credit_card.open_card_buttons', 'admin');

        return $user !== null && ($mode === 'all' || ($mode === 'admin' && $user->isAdmin()));
    }

    /** @return array{name: string, phone: string, zalo: string} giá trị admin đã nhập (rỗng nếu chưa có) */
    public function sale(): array
    {
        return [
            'name' => (string) Setting::get(self::KEY_SALE_NAME, ''),
            'phone' => (string) Setting::get(self::KEY_SALE_PHONE, ''),
            'zalo' => (string) Setting::get(self::KEY_SALE_ZALO, ''),
        ];
    }

    /** @param array{name?: ?string, phone?: ?string, zalo?: ?string} $data */
    public function saveSale(array $data): void
    {
        Setting::set(self::KEY_SALE_NAME, trim((string) ($data['name'] ?? '')));
        Setting::set(self::KEY_SALE_PHONE, trim((string) ($data['phone'] ?? '')));
        Setting::set(self::KEY_SALE_ZALO, trim((string) ($data['zalo'] ?? '')));
    }

    /** @return array<int, array{url: string, enabled: bool}> khoá = id mẫu thẻ */
    public function links(): array
    {
        $raw = json_decode((string) Setting::get(self::KEY_LINKS, '{}'), true);
        $links = [];

        foreach (is_array($raw) ? $raw : [] as $id => $row) {
            if ((int) $id > 0 && is_array($row)) {
                $links[(int) $id] = [
                    'url' => (string) ($row['url'] ?? ''),
                    'enabled' => (bool) ($row['enabled'] ?? false),
                ];
            }
        }

        return $links;
    }

    /**
     * Ghi link của các mẫu thẻ hệ thống được gửi lên (id lạ / mẫu của user bị bỏ qua).
     * Dòng không link và đang tắt thì không lưu.
     *
     * @param  array<int|string, array{url?: ?string, enabled?: mixed}>  $rows
     */
    public function saveLinks(array $rows): void
    {
        $systemIds = PolicyTemplate::query()->system()
            ->whereKey(array_map('intval', array_keys($rows)))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $links = [];

        foreach ($systemIds as $id) {
            $row = $rows[$id] ?? $rows[(string) $id] ?? [];
            $url = trim((string) ($row['url'] ?? ''));
            $enabled = filter_var($row['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) && $url !== '';

            if ($url !== '' || $enabled) {
                $links[$id] = ['url' => $url, 'enabled' => $enabled];
            }
        }

        ksort($links);
        Setting::set(self::KEY_LINKS, json_encode((object) $links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Dữ liệu cho trang người dùng; null khi người xem không được thấy nút.
     *
     * @return array{sale: array{name: string, phone: string, tel: string, zalo: string}|null, online: array<int, string>}|null
     */
    public function forViewer(?User $user): ?array
    {
        if (! $this->canSee($user)) {
            return null;
        }

        $online = [];

        foreach ($this->links() as $id => $row) {
            if ($row['enabled'] && preg_match('#^https?://#i', $row['url'])) {
                $online[$id] = $row['url'];
            }
        }

        return ['sale' => $this->saleContact(), 'online' => $online];
    }

    /** @return array{name: string, phone: string, tel: string, zalo: string}|null null khi chưa có SĐT lẫn Zalo */
    public function saleContact(): ?array
    {
        $sale = $this->sale();

        if ($sale['phone'] === '' && $sale['zalo'] === '') {
            return null;
        }

        return [
            'name' => $sale['name'] !== '' ? $sale['name'] : 'Sale tư vấn thẻ',
            'phone' => $sale['phone'],
            'tel' => $sale['phone'] === '' ? '' : 'tel:'.preg_replace('/[^0-9+]/', '', $sale['phone']),
            'zalo' => self::zaloUrl($sale['zalo']),
        ];
    }

    /** SĐT ⇒ https://zalo.me/<số>; link zalo.me giữ nguyên; rỗng ⇒ rỗng. */
    public static function zaloUrl(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        if (preg_match('#^https://(www\.)?zalo\.me/#', $value)) {
            return $value;
        }

        if (str_contains($value, ':')) {
            return ''; // link khác zalo.me ⇒ không dùng (chặn javascript:… và trang lạ)
        }

        $digits = preg_replace('/\D/', '', $value);

        return $digits === '' ? '' : 'https://zalo.me/'.$digits;
    }
}
