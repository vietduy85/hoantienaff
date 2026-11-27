<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\SpendQualification;
use App\Services\CreditCard\SpendQualificationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gắn "điều kiện hoàn tiền đặc biệt" vào blueprint mẫu "MB JCB Gold / Classic / Modern Youth"
 * (`mb-jcb-classic-gold`, 24/11/2026).
 *
 * Thể lệ (MB — "Thông báo cập nhật đặc quyền bộ 03 thẻ MB JCB", áp dụng từ 09/10/2026): chỉ hoàn
 * khi doanh số giao dịch LĨNH VỰC KHÁC từ 500.000đ/kỳ sao kê; MCC loại khỏi doanh số này: vận tải
 * (4111, 4131, 4789), tiền mặt/tài chính (4829, 6011, 6051, 6211), tiện ích/xăng dầu (4900, 5499,
 * 5541, 5542), dịch vụ/cờ bạc (5968, 7311, 7801, 7995). Blueprint đang mô hình bằng bậc TỔNG chi
 * tiêu ≥ 500k (tính cả Grab/ứng dụng được hoàn, cả xăng dầu) ⇒ quá lỏng.
 *
 * Quy về danh mục hệ thống (user duyệt 24/11/2026): "chi tiêu khác ≥ 500.000đ", KHÔNG tính
 * Di chuyển (lĩnh vực được hoàn + vận tải), Ứng dụng số (lĩnh vực được hoàn), Xăng dầu, Hóa đơn
 * điện nước internet (4900), Cửa hàng tiện lợi (5499), Chi tiêu không hoàn tiền ("Chi tiêu không
 * tính doanh số" đã tự bị bỏ khỏi tổng). Bậc 500k giữ nguyên (điều kiện mới chặt hơn nên bậc không còn tác dụng riêng).
 *
 * Chỉ THÊM (bỏ qua nếu blueprint đã có điều kiện). Không đụng chính sách trên thẻ người dùng.
 * down(): xoá đúng bản ghi điều kiện do migration này tạo (nhận theo tên).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const NAME = 'Điều kiện MB JCB: lĩnh vực khác từ 500.000đ/kỳ';

    private const EXCLUDED_SLUGS = [
        'goi-xe-di-chuyen',
        'ung-dung-so-dich-vu-giai-tri',
        'xang-dau',
        'hoa-don-dien-nuoc-internet',
        'cua-hang-tien-loi',
        'chi-tieu-khong-hoan-tien',
        // Không đưa "chi-tieu-khong-tinh-doanh-so": gate đã tự bỏ danh mục này khỏi tổng, loại
        // trừ thêm sẽ trừ hai lần (sửa 26/11/2026, xem migration 2026_11_26_000002).
    ];

    public function up(): void
    {
        $blueprintId = $this->blueprintId();

        if ($blueprintId === null || SpendQualification::query()->where('policy_version_id', $blueprintId)->exists()) {
            return;
        }

        $excluded = DB::connection($this->connection)->table('credit_card_categories')
            ->where('scope', 'system')->whereIn('slug', self::EXCLUDED_SLUGS)->pluck('id')
            ->map(fn ($id): int => (int) $id)->all();

        if (count($excluded) !== count(self::EXCLUDED_SLUGS)) {
            throw new RuntimeException('Thiếu danh mục hệ thống để loại trừ khỏi điều kiện MB JCB.');
        }

        app(SpendQualificationService::class)->persistForPolicyVersion($blueprintId, [
            'enabled' => true,
            'name' => self::NAME,
            'note' => 'Theo thể lệ MB 09/10/2026; MCC loại trừ quy về danh mục hệ thống.',
            'conditions' => [[
                'type' => 'other',
                'min_spend' => 500000,
                'excluded_category_ids' => $excluded,
            ]],
        ], null);
    }

    public function down(): void
    {
        $blueprintId = $this->blueprintId();

        if ($blueprintId === null) {
            return;
        }

        SpendQualification::query()
            ->where('policy_version_id', $blueprintId)
            ->where('name', self::NAME)
            ->get()
            ->each->delete();
    }

    private function blueprintId(): ?int
    {
        $blueprint = PolicyTemplate::query()->system()->where('slug', 'mb-jcb-classic-gold')->first()?->defaultBlueprint();

        return $blueprint === null ? null : (int) $blueprint->id;
    }
};
