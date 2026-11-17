<?php

use App\Services\CreditCard\MccEligibilityService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hai trường admin chỉnh được trên chính sách hệ thống, hiện cho người dùng khi
 * tạo/sửa thẻ và chọn chính sách:
 *   - `user_notice`  "Lưu ý": loại trừ MCC, loại trừ danh mục/sàn, nhóm xét theo MCC…
 *   - `option_hint`  "Danh mục tuỳ chọn": chính sách cho chủ thẻ tự chọn nhóm ưu đãi
 *                    (Cake, VPBank Flex, Techcombank Spark) — nhắc người dùng chỉnh lại.
 *
 * Nội dung ban đầu: `user_notice` sinh từ hồ sơ MCC (dòng loại trừ + nhóm định nghĩa
 * theo MCC); `option_hint` theo mô tả chính thức của từng sản phẩm. Chỉ điền khi đang
 * NULL (không ghi đè nội dung admin đã sửa). Cột nullable, additive.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /** Sàn bị ngân hàng loại khỏi nhóm ưu đãi (đồng bộ migration 000005). */
    private const PLATFORM_NOTES = [
        'vpbank-stepup-mastercars' => 'Shopee, ShopeeFood KHÔNG thuộc nhóm chi tiêu online — chỉ hưởng mức cơ bản 0,1%.',
    ];

    private const OPTION_HINTS = [
        'vpbank-cake-freedom-visa' => 'Ngoài 3 danh mục cố định, thẻ cho chọn thêm 2 danh mục 20%. Hãy bấm "Chi tiết" → chỉnh lại 2 danh mục tự chọn theo đăng ký của bạn trên ứng dụng Cake.',
        'vpbank-flex' => 'Thẻ cho chọn 1 trong 4 nhóm 8%: Ăn uống, Du lịch, Thể thao, Mua sắm. Mẫu đang để mặc định Ăn uống — nếu bạn đăng ký nhóm khác, hãy bấm "Chi tiết" và đổi danh mục của quy tắc 8%.',
        'cake-2in1-premium' => 'Thẻ cho chọn 1 trong 3 nhóm 20%: Giáo dục; Đồ điện tử – điện máy; Du lịch – khách sạn – hàng không. Mẫu đang để mặc định Giáo dục — nếu bạn chọn nhóm khác, hãy bấm "Chi tiết" và đổi danh mục của quy tắc 20%.',
        'techcombank-spark-du-lich' => 'Spark cho chọn 1 lĩnh vực (đổi tối đa 1 lần/ngày). Hãy chọn đúng mẫu Spark theo lĩnh vực bạn đang đăng ký: Du lịch, Thời trang, Ẩm thực hoặc Tiêu dùng Online.',
        'techcombank-spark-thoi-trang' => 'Spark cho chọn 1 lĩnh vực (đổi tối đa 1 lần/ngày). Hãy chọn đúng mẫu Spark theo lĩnh vực bạn đang đăng ký: Du lịch, Thời trang, Ẩm thực hoặc Tiêu dùng Online.',
        'techcombank-spark-am-thuc' => 'Spark cho chọn 1 lĩnh vực (đổi tối đa 1 lần/ngày). Hãy chọn đúng mẫu Spark theo lĩnh vực bạn đang đăng ký: Du lịch, Thời trang, Ẩm thực hoặc Tiêu dùng Online.',
        'techcombank-spark-online' => 'Spark cho chọn 1 lĩnh vực (đổi tối đa 1 lần/ngày). Hãy chọn đúng mẫu Spark theo lĩnh vực bạn đang đăng ký: Du lịch, Thời trang, Ẩm thực hoặc Tiêu dùng Online.',
    ];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasColumn('credit_card_policy_templates', 'user_notice')) {
            $schema->table('credit_card_policy_templates', function (Blueprint $table): void {
                $table->text('user_notice')->nullable()->after('description');
                $table->text('option_hint')->nullable()->after('user_notice');
            });
        }

        $this->fillDefaults(force: false);
    }

    /**
     * Điền nội dung mặc định. `force` = sinh lại `user_notice` kể cả khi đã có (chỉ dùng
     * khi chắc chắn chưa ai chỉnh tay, vd. sửa lỗi bản sinh tự động ngay sau khi chạy).
     */
    public function fillDefaults(bool $force): void
    {
        $db = DB::connection($this->connection);
        $templates = $db->table('credit_card_policy_templates')->where('scope', 'system')->get(['id', 'slug', 'user_notice', 'option_hint']);

        foreach ($templates as $template) {
            $fill = [];

            if (($force || $template->user_notice === null) && ($notice = $this->noticeFor($template)) !== null) {
                $fill['user_notice'] = $notice;
            }

            if ($template->option_hint === null && isset(self::OPTION_HINTS[$template->slug])) {
                $fill['option_hint'] = self::OPTION_HINTS[$template->slug];
            }

            if ($fill !== []) {
                $db->table('credit_card_policy_templates')->where('id', $template->id)->update($fill);
            }
        }
    }

    private function noticeFor(object $template): ?string
    {
        $db = DB::connection($this->connection);
        $profileIds = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->pluck('id')
            ->merge($db->table('credit_card_policy_mcc_profile_template_links')->where('policy_template_id', $template->id)->pluck('policy_mcc_profile_id'))
            ->unique();
        $rows = $db->table('credit_card_policy_mcc_rows')->whereIn('policy_mcc_profile_id', $profileIds)->orderBy('display_order')->get();
        $codes = $db->table('credit_card_policy_mcc_row_codes')->whereIn('policy_mcc_row_id', $rows->pluck('id'))->get()->groupBy('policy_mcc_row_id');

        $lines = [];

        if (isset(self::PLATFORM_NOTES[$template->slug])) {
            $lines[] = '• '.self::PLATFORM_NOTES[$template->slug];
        }

        // Cùng quy ước với MccEligibilityService: bỏ dòng "giao dịch khác/còn lại";
        // chỉ khi MỌI nhóm ưu đãi đều có mã MCC mới nói "MCC khác ⇒ mức cơ bản".
        $special = $rows->where('row_type', 'included')
            ->reject(fn ($row) => preg_match(MccEligibilityService::BASE_ROW_PATTERN, (string) $row->category_name) === 1);
        $mccGroups = $special
            ->map(function ($row) use ($codes) {
                $list = ($codes->get($row->id) ?? collect())->pluck('mcc')->values();

                if ($list->isEmpty() || $row->category_name === null) {
                    return null;
                }

                $shown = $list->take(6)->implode(', ').($list->count() > 6 ? '…' : '');

                return "{$row->category_name} (MCC {$shown})";
            })
            ->filter()
            ->values();

        if ($mccGroups->isNotEmpty()) {
            $allByMcc = $mccGroups->count() === $special->count();
            $lines[] = '• Xét theo MCC: '.$mccGroups->implode('; ').'.'
                .($allByMcc ? ' Giao dịch có MCC khác chỉ hưởng mức cơ bản.' : '');
        }

        // Dòng loại trừ phạm vi hẹp (chỉ khỏi chi tiêu tối thiểu / doanh số, có ngoại lệ
        // theo đơn vị…) KHÔNG phải "không hoàn tiền" ⇒ ghi riêng.
        $scoped = MccEligibilityService::SCOPED_EXCLUSION_PATTERN;
        $excludedRows = $rows->where('row_type', 'excluded')->filter(fn ($row) => $row->category_name !== null);
        $hardExcluded = $excludedRows->reject(fn ($row) => preg_match($scoped, $row->category_name.' '.$row->description) === 1)
            ->pluck('category_name')->unique()->values();
        $softExcluded = $excludedRows->filter(fn ($row) => preg_match($scoped, $row->category_name.' '.$row->description) === 1)
            ->map(function ($row) use ($codes) {
                $list = ($codes->get($row->id) ?? collect())->pluck('mcc')->values();
                $mcc = $list->isEmpty() ? '' : ' (MCC '.$list->take(8)->implode(', ').($list->count() > 8 ? '…' : '').')';

                return trim($row->category_name.$mcc.(($row->description ?? '') !== '' ? ': '.$row->description : ''));
            })
            ->unique()->values();

        if ($hardExcluded->isNotEmpty()) {
            $lines[] = '• Không hoàn tiền: '.$hardExcluded->implode('; ').'.';
        }

        foreach ($softExcluded as $text) {
            $lines[] = '• '.$text;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_policy_templates', function (Blueprint $table): void {
            $table->dropColumn(['user_notice', 'option_hint']);
        });
    }
};
