<?php

namespace App\Services\CreditCard\Ai;

use App\Models\Setting;

/**
 * Bảng giá Gemini do Admin chỉnh (lưu ở bảng `settings`) + công thức tính tiền.
 *
 * Giá là USD / 1 triệu token. `markup` là hệ số tính phí khách so với chi phí
 * thực: 1,1 = gấp 1,1 lần. Mọi phép tính tiền dùng bcmath (không dùng float).
 *
 * Mặc định = bảng giá trong tài liệu test (HUONG_DAN_GEMINI_NHAP_GIAO_DICH.md),
 * Admin cần đối chiếu lại với bảng giá hiện hành của Google.
 */
class GeminiPricing
{
    public const FIELDS = [
        'text_in' => ['label' => 'Chữ vào (USD / 1 triệu token)', 'default' => '0.25'],
        'image_in' => ['label' => 'Ảnh vào (USD / 1 triệu token)', 'default' => '0.25'],
        'audio_in' => ['label' => 'Âm thanh vào (USD / 1 triệu token)', 'default' => '0.50'],
        'output' => ['label' => 'Kết quả ra (USD / 1 triệu token)', 'default' => '1.50'],
        'usd_vnd' => ['label' => 'Tỷ giá (VNĐ / 1 USD)', 'default' => '26000'],
        'markup' => ['label' => 'Hệ số tính phí khách', 'default' => '1.1'],
        'daily_warn' => ['label' => 'Cảnh báo người dùng khi phí AI trong ngày vượt (VNĐ, 0 = tắt)', 'default' => '500'],
    ];

    private const SCALE = 10;

    /** @return array<string, string> */
    public function settings(): array
    {
        $out = [];

        foreach (self::FIELDS as $key => $meta) {
            $value = (string) Setting::get('gemini_pricing.'.$key, $meta['default']);
            $out[$key] = preg_match('/^\d+(\.\d+)?$/', $value) === 1 ? $value : $meta['default'];
        }

        return $out;
    }

    /** @param array<string, string> $values đã validate */
    public function save(array $values): void
    {
        foreach (array_keys(self::FIELDS) as $key) {
            if (array_key_exists($key, $values)) {
                Setting::set('gemini_pricing.'.$key, $values[$key]);
            }
        }
    }

    /**
     * Tính tiền một lượt từ `usageMetadata` của Gemini.
     *
     * Token vào không rõ loại (hoặc loại khác TEXT/IMAGE/AUDIO) tính giá chữ;
     * thiếu hẳn `promptTokensDetails` thì tính theo loại đầu vào của lượt gọi
     * (`$kind`). Token suy nghĩ (`thoughtsTokenCount`) tính như token ra.
     *
     * @param  array<string, mixed>  $usage
     * @return array{text_tokens: int, image_tokens: int, audio_tokens: int, output_tokens: int, cost_usd: string, usd_vnd: string, markup: string, cost_vnd: string, charge_vnd: string}
     */
    public function compute(array $usage, string $kind): array
    {
        $p = $this->settings();
        $tokens = ['text' => 0, 'image' => 0, 'audio' => 0];

        $details = is_array($usage['promptTokensDetails'] ?? null) ? $usage['promptTokensDetails'] : [];

        foreach ($details as $d) {
            $bucket = match (strtoupper((string) ($d['modality'] ?? ''))) {
                'IMAGE' => 'image',
                'AUDIO' => 'audio',
                default => 'text',
            };
            $tokens[$bucket] += max(0, (int) ($d['tokenCount'] ?? 0));
        }

        if ($details === []) {
            $bucket = $kind === GeminiTransactionExtractor::KIND_AUDIO ? 'audio' : 'image';
            $tokens[$bucket] = max(0, (int) ($usage['promptTokenCount'] ?? 0));
        }

        $output = max(0, (int) ($usage['candidatesTokenCount'] ?? 0)) + max(0, (int) ($usage['thoughtsTokenCount'] ?? 0));

        $sum = '0';
        foreach ([[$tokens['text'], 'text_in'], [$tokens['image'], 'image_in'], [$tokens['audio'], 'audio_in'], [$output, 'output']] as [$n, $field]) {
            $sum = bcadd($sum, bcmul((string) $n, $p[$field], self::SCALE), self::SCALE);
        }

        $usd = bcdiv($sum, '1000000', self::SCALE);
        $costVnd = bcmul($usd, $p['usd_vnd'], self::SCALE);

        return [
            'text_tokens' => $tokens['text'],
            'image_tokens' => $tokens['image'],
            'audio_tokens' => $tokens['audio'],
            'output_tokens' => $output,
            'cost_usd' => bcadd($usd, '0', 8),
            'usd_vnd' => bcadd($p['usd_vnd'], '0', 2),
            'markup' => bcadd($p['markup'], '0', 4),
            'cost_vnd' => bcadd($costVnd, '0', 4),
            'charge_vnd' => bcadd(bcmul($costVnd, $p['markup'], self::SCALE), '0', 4),
        ];
    }
}
