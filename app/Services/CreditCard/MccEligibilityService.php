<?php

namespace App\Services\CreditCard;

use Illuminate\Support\Facades\DB;

/**
 * Đối chiếu MCC của giao dịch với HỒ SƠ MCC của chính sách (template) mà kỳ đang áp.
 *
 * Ngân hàng xét hoàn tiền theo MCC, còn engine xét theo danh mục người dùng chọn.
 * Khi giao dịch CÓ MCC, service này cho biết:
 *   - `excluded`: MCC thuộc danh sách loại trừ của hồ sơ ⇒ không hoàn, không vào tổng kỳ.
 *   - `outside` : MCC không thuộc nhóm ưu đãi nào ⇒ chỉ hưởng mức "Các danh mục còn
 *                 lại". CHỈ áp khi MỌI nhóm ưu đãi của hồ sơ đều định nghĩa bằng mã MCC
 *                 (bỏ qua dòng "giao dịch khác/còn lại"). Hồ sơ có nhóm xác định theo
 *                 kênh online hoặc theo đơn vị (merchant/MID) ⇒ không đủ căn cứ để hạ mức.
 *   - `null`    : không đủ dữ liệu ⇒ tính theo danh mục như cũ.
 *
 * Giao dịch KHÔNG có MCC, hoặc chính sách tự tạo (không từ template) ⇒ luôn `null`.
 */
class MccEligibilityService
{
    public const EXCLUDED = 'excluded';

    public const OUTSIDE = 'outside';

    /**
     * Dòng included mô tả mức cơ bản ("Giao dịch khác", "… còn lại"), không phải nhóm
     * ưu đãi. "khác" phải là NGUYÊN TỪ — không khớp "khách sạn". Không dùng "cố định":
     * Cake Freedom có nhóm ưu đãi tên "Hoàn tiền cố định".
     */
    public const BASE_ROW_PATTERN = '/((?<!\p{L})khác(?!\p{L})|còn lại)/iu';

    /**
     * Dòng excluded có PHẠM VI HẸP — không phải "không hoàn tiền" cho mọi giao dịch:
     * chỉ loại khỏi chi tiêu tối thiểu / doanh số điều kiện, chỉ áp cho một nhóm
     * ("khi hoàn tiền tại Shopee"), hoặc có ngoại lệ theo đơn vị ("ngoại trừ GS25…")
     * mà MCC không phân biệt được ⇒ bỏ qua, giữ cách tính theo danh mục.
     */
    public const SCOPED_EXCLUSION_PATTERN = '/(chi tiêu tối thiểu|doanh số|khi hoàn tiền tại|ngoại trừ)/iu';

    /** @var array<int, array{excluded: array<string, true>, included: array<string, true>, mcc_defined: bool}|null> */
    private array $guards = [];

    public function verdict(?int $templateId, ?string $mcc): ?string
    {
        $mcc = self::normalize($mcc);

        if ($templateId === null || $mcc === null) {
            return null;
        }

        $guard = $this->guardFor($templateId);

        if ($guard === null) {
            return null;
        }

        if (isset($guard['excluded'][$mcc])) {
            return self::EXCLUDED;
        }

        if ($guard['mcc_defined'] && ! isset($guard['included'][$mcc])) {
            return self::OUTSIDE;
        }

        return null;
    }

    public static function normalize(?string $mcc): ?string
    {
        $mcc = trim((string) $mcc);

        return preg_match('/^\d{4}$/', $mcc) === 1 ? $mcc : null;
    }

    /**
     * @return array{excluded: array<string, true>, included: array<string, true>, mcc_defined: bool}|null
     */
    private function guardFor(int $templateId): ?array
    {
        if (array_key_exists($templateId, $this->guards)) {
            return $this->guards[$templateId];
        }

        $db = DB::connection('creditcard');
        $profileIds = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->pluck('id')
            ->merge($db->table('credit_card_policy_mcc_profile_template_links')->where('policy_template_id', $templateId)->pluck('policy_mcc_profile_id'))
            ->unique()
            ->values();

        if ($profileIds->isEmpty()) {
            return $this->guards[$templateId] = null;
        }

        $rows = $db->table('credit_card_policy_mcc_rows')->whereIn('policy_mcc_profile_id', $profileIds)->get(['id', 'row_type', 'category_name', 'description']);
        $codes = $db->table('credit_card_policy_mcc_row_codes')->whereIn('policy_mcc_row_id', $rows->pluck('id'))->get(['policy_mcc_row_id', 'mcc'])
            ->groupBy('policy_mcc_row_id');

        $excluded = [];
        $included = [];
        $hasSpecialRow = false;
        $mccDefined = true;

        foreach ($rows as $row) {
            $rowCodes = ($codes->get($row->id) ?? collect())->pluck('mcc')->map(fn ($mcc) => (string) $mcc)->all();

            if ($row->row_type === 'excluded') {
                if (preg_match(self::SCOPED_EXCLUSION_PATTERN, $row->category_name.' '.$row->description) === 1) {
                    continue;
                }

                foreach ($rowCodes as $mcc) {
                    $excluded[$mcc] = true;
                }

                continue;
            }

            if (preg_match(self::BASE_ROW_PATTERN, (string) $row->category_name) === 1) {
                continue;
            }

            $hasSpecialRow = true;

            if ($rowCodes === []) {
                $mccDefined = false;
            }

            foreach ($rowCodes as $mcc) {
                $included[$mcc] = true;
            }
        }

        return $this->guards[$templateId] = [
            'excluded' => $excluded,
            'included' => $included,
            'mcc_defined' => $hasSpecialRow && $mccDefined,
        ];
    }
}
