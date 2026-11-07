<?php

namespace App\Services\CreditCard\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Trích xuất giao dịch thẻ từ GIỌNG NÓI hoặc ẢNH bằng Gemini.
 *
 * Service này CHỈ đọc-hiểu: không ghi DB, không tính cashback. Kết quả là các
 * dòng NHÁP để người dùng xác nhận/sửa, rồi mới lưu qua đường lưu giao dịch
 * hiện có (`TransactionController::store`) — nên cảnh báo trùng, kỳ sao kê và
 * cashback vẫn do pipeline cũ xử lý.
 *
 * Thiết kế theo `HUONG_DAN_GEMINI_NHAP_GIAO_DICH.md` (đã test bên ngoài):
 *   - `temperature: 0`, output là dòng `ngày|số tiền|thẻ|danh mục` (ít token nhất).
 *   - Danh sách thẻ + danh mục ĐÓNG của chính người dùng, có "Không rõ" — tránh
 *     việc model nghe nhầm / bịa tên thẻ.
 *   - Mọi dòng trả về đều bị kiểm lại ở code; không tin output của model.
 *   - Key lấy từ config, đưa qua header (không nhét vào URL), không ghi log.
 */
class GeminiTransactionExtractor
{
    public const KIND_AUDIO = 'audio';

    public const KIND_IMAGE = 'image';

    private const UNKNOWN = 'Không rõ';

    private const WEEKDAYS = ['Chủ Nhật', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'];

    /** Trần số dòng nhận về từ một lượt (ảnh sao kê dài vẫn gọn, chặn output bất thường). */
    private const MAX_ROWS = 40;

    public function isConfigured(): bool
    {
        return trim((string) config('services.gemini.api_key')) !== '';
    }

    /**
     * @param  array<int, string>  $cards       [user_card_id => nhãn duy nhất trong danh sách]
     * @param  array<int, string>  $categories  [category_id => tên]
     * @return array{rows: list<array{date: string, amount: int, card_id: ?int, category_id: ?int}>, warnings: list<string>, usage: array<string, mixed>}
     *
     * @throws GeminiException
     */
    public function extract(
        string $kind,
        string $bytes,
        string $mime,
        array $cards,
        array $categories,
        CarbonImmutable $today,
        array $keywordGroups = [],
    ): array {
        if (! $this->isConfigured()) {
            throw new GeminiException('Tính năng nhập bằng AI chưa được cấu hình.', 503);
        }

        $response = $this->call([
            ['text' => $this->buildPrompt($kind, $today, array_values($cards), array_values($categories), $keywordGroups)],
            ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($bytes)]],
        ]);

        $text = collect($response['candidates'][0]['content']['parts'] ?? [])
            ->filter(fn ($part): bool => is_array($part) && empty($part['thought']))
            ->pluck('text')
            ->implode('');

        $usage = is_array($response['usageMetadata'] ?? null) ? $response['usageMetadata'] : [];
        $this->logUsage($kind, $usage);

        // `usage` để caller ghi chi phí (`GeminiUsageRecorder`).
        return $this->parse($text, $today, $cards, $categories) + ['usage' => $usage];
    }

    public function buildPrompt(string $kind, CarbonImmutable $today, array $cardLabels, array $categoryNames, array $keywordGroups = []): string
    {
        $task = $kind === self::KIND_AUDIO
            ? 'Nghe ghi âm tiếng Việt, trích xuất các giao dịch chi tiêu bằng thẻ tín dụng.'
            : 'Đọc ảnh (sao kê, thông báo ngân hàng hoặc hóa đơn), trích xuất MỌI khoản chi tiêu nhìn thấy. '
                .'Bỏ qua khoản thanh toán dư nợ, hoàn tiền, tiền vào. Chỉ ghi dữ liệu nhìn thấy, không suy đoán.';

        return $task.' Hôm nay là '.$today->toDateString().' ('.self::WEEKDAYS[$today->dayOfWeek].'). '
            .'Quy đổi ngày tương đối (hôm qua, sáng nay, mùng 3...) ra ngày cụ thể. '
            .'Nếu KHÔNG nói/không thấy ngày thì để ngày rỗng. '
            .'Thẻ chọn đúng 1 trong: '.implode(' | ', [...$cardLabels, self::UNKNOWN])
            ." (không chắc thì '".self::UNKNOWN."'). "
            .'Danh mục chọn đúng 1 trong: '.implode(' | ', [...$categoryNames, self::UNKNOWN])
            ." (không chắc thì '".self::UNKNOWN."'). "
            .$this->keywordHint($keywordGroups)
            .'Số tiền là số nguyên VNĐ dương (không dấu chấm, không đơn vị). '
            .'Mỗi giao dịch một dòng, đúng dạng: ngày|số tiền|thẻ|danh mục (không giải thích, không tiêu đề).';
    }

    /**
     * Từ khóa → danh mục do hệ thống/người dùng cấu hình. Là QUY TẮC ưu tiên: nội dung
     * có từ khóa nào thì dùng danh mục đó (từ khóa dài/cụ thể hơn thắng, vd. "shopeefood"
     * thắng "shopee"). Chỉ nhận danh mục có trong danh sách đóng.
     *
     * @param  array<string, list<string>>  $groups tên danh mục => từ khóa
     */
    private function keywordHint(array $groups): string
    {
        $parts = [];

        foreach ($groups as $category => $words) {
            if ($words !== []) {
                $parts[] = implode(', ', $words).' => '.$category;
            }
        }

        return $parts === []
            ? ''
            : 'Quy tắc từ khóa (nếu nội dung/tên cửa hàng chứa từ khóa thì CHỌN danh mục tương ứng, từ khóa dài hơn ưu tiên hơn): '
                .implode('; ', $parts).'. ';
    }

    /**
     * Kiểm từng dòng output. Dòng sai bị bỏ kèm cảnh báo — không lưu âm thầm.
     *
     * @param  array<int, string>  $cards
     * @param  array<int, string>  $categories
     * @return array{rows: list<array{date: string, amount: int, card_id: ?int, category_id: ?int}>, warnings: list<string>}
     */
    public function parse(string $text, CarbonImmutable $today, array $cards, array $categories): array
    {
        $cardIds = $this->nameIndex($cards);
        $categoryIds = $this->nameIndex($categories);

        $rows = [];
        $warnings = [];
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), 'strlen'));

        foreach ($lines as $i => $line) {
            $n = $i + 1;

            if (count($rows) >= self::MAX_ROWS) {
                $warnings[] = 'Chỉ lấy tối đa '.self::MAX_ROWS.' giao dịch mỗi lần.';
                break;
            }

            $parts = array_map('trim', explode('|', $line));

            if (count($parts) !== 4) {
                $warnings[] = "Dòng {$n}: không đọc được, đã bỏ qua.";

                continue;
            }

            [$rawDate, $rawAmount, $rawCard, $rawCategory] = $parts;

            $amount = $this->parseAmount($rawAmount);

            if ($amount === null || $amount <= 0) {
                $warnings[] = "Dòng {$n}: số tiền không hợp lệ ({$rawAmount}), đã bỏ qua.";

                continue;
            }

            $date = $today->toDateString();
            if ($rawDate !== '') {
                $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate);
                if ($parsed !== false && $parsed->format('Y-m-d') === $rawDate) {
                    $date = $rawDate;
                } else {
                    $warnings[] = "Dòng {$n}: ngày không hợp lệ, dùng hôm nay.";
                }
            }

            $rows[] = [
                'date' => $date,
                'amount' => $amount,
                'card_id' => $cardIds[$this->key($rawCard)] ?? null,
                'category_id' => $categoryIds[$this->key($rawCategory)] ?? null,
            ];
        }

        return ['rows' => $rows, 'warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GeminiException
     */
    private function call(array $parts): array
    {
        $url = rtrim((string) config('services.gemini.base_url'), '/')
            .'/models/'.config('services.gemini.model').':generateContent';

        try {
            $response = Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.api_key')])
                ->timeout(60)
                ->retry(2, 3000, fn ($e) => $e instanceof ConnectionException
                    || in_array($e->response?->status(), [429, 500, 503], true), throw: false)
                ->post($url, [
                    'contents' => [['parts' => $parts]],
                    'generationConfig' => ['temperature' => 0, 'responseMimeType' => 'text/plain'],
                ]);
        } catch (ConnectionException) {
            throw new GeminiException('Không kết nối được dịch vụ AI. Vui lòng thử lại.', 502);
        }

        if ($response->failed()) {
            // Chỉ ghi mã trạng thái: thân phản hồi/URL có thể chứa dữ liệu hoặc key.
            Log::warning('Gemini giao dịch thẻ: lỗi HTTP', ['status' => $response->status()]);

            throw new GeminiException(
                $response->status() === 429
                    ? 'Dịch vụ AI đang quá tải. Vui lòng thử lại sau ít phút.'
                    : 'Dịch vụ AI gặp lỗi. Vui lòng thử lại hoặc nhập tay.',
                502,
            );
        }

        $json = $response->json();

        if (! is_array($json) || ! isset($json['candidates'][0]['content']['parts'])) {
            throw new GeminiException('AI không đọc được nội dung này. Vui lòng thử lại hoặc nhập tay.', 422);
        }

        return $json;
    }

    private function logUsage(string $kind, array $usage): void
    {
        // Chỉ số token — để theo dõi chi phí thực tế, không ghi nội dung người dùng.
        Log::info('Gemini giao dịch thẻ: usage', [
            'kind' => $kind,
            'prompt_tokens' => $usage['promptTokenCount'] ?? null,
            'output_tokens' => ($usage['candidatesTokenCount'] ?? 0) + ($usage['thoughtsTokenCount'] ?? 0),
            'by_modality' => collect($usage['promptTokensDetails'] ?? [])
                ->mapWithKeys(fn ($d): array => [(string) ($d['modality'] ?? '?') => $d['tokenCount'] ?? 0])
                ->all(),
        ]);
    }

    private function parseAmount(string $raw): ?int
    {
        $digits = preg_replace('/\D+/', '', $raw);

        if ($digits === '' || $digits === null || strlen($digits) > 12) {
            return null;
        }

        return str_starts_with(trim($raw), '-') ? -(int) $digits : (int) $digits;
    }

    /**
     * Tên → id. Hai mục trùng tên (sau chuẩn hoá) bị loại khỏi chỉ mục: thà để
     * người dùng chọn lại còn hơn gán nhầm.
     *
     * @param  array<int, string>  $names
     * @return array<string, int>
     */
    private function nameIndex(array $names): array
    {
        $index = [];
        $dup = [];

        foreach ($names as $id => $name) {
            $key = $this->key($name);

            if (isset($index[$key])) {
                $dup[$key] = true;
            }
            $index[$key] = (int) $id;
        }

        return array_diff_key($index, $dup);
    }

    private function key(string $value): string
    {
        return Str::lower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }
}
