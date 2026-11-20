<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nạp thông số thẻ từ NGUỒN THAY THẾ cho các trang chặn đọc tự động + tình trạng phát hành
 * (tra 20/11/2026):
 *
 *   - MB: biểu phí thẻ tín dụng cập nhật 29/04/2026 trên CDN chính thức của MB
 *     (pilotwebcdn.mbbank.com.vn — mbbank.com.vn chặn bot). Phí ngoại tệ = phí chuyển đổi
 *     ngoại tệ + phí xử lý giao dịch nước ngoài 1%.
 *   - VIB: trang biểu phí One Card / Max Card trên vib.com.vn (chặn đọc trực tiếp; nội dung
 *     trích qua công cụ tìm kiếm) ⇒ kèm lưu ý "cần xác minh trực tiếp" trong `profile_todo`.
 *   - VPBank: thông báo dừng phát hành mới thẻ Shopee Visa từ 07/01/2026; "Cập nhật biểu phí
 *     thẻ tín dụng" 19/10/2026 (phí ngoại tệ 3,5% mọi dòng thẻ).
 *
 * Quy ước như các migration nạp trước: chỉ ĐIỀN Ô TRỐNG, ghi chú NỐI thêm (không trùng),
 * lượt phòng chờ chỉ tính lượt cố định (có điều kiện ⇒ ghi chú).
 *
 * Ngoại lệ do admin quyết định 20/11/2026:
 *   - VPBank: GHI ĐÈ phí thường niên + phí ngoại tệ theo biểu phí mới 19/10/2026 (số cũ theo
 *     biểu phí 27/11/2025, chưa VAT) và bỏ câu ghi chú cũ nhắc biểu phí 27/11/2025.
 *   - VIB Max Starter: phí thường niên 0đ (ô riêng của gói, không lan sang gói khác).
 *   - Phòng chờ MB JCB Ultimate: chưa có nguồn chính thức ⇒ để trống.
 *
 * Chạy lại không đổi gì. down() không xoá (đã backup trước khi chạy).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const CHECKED = '2026-11-20';

    private const MB_SRC = 'https://pilotwebcdn.mbbank.com.vn/public/media/3d31081e-352b-481e-b5af-cb8f18d64dc6.pdf';

    private const VIB_ONE_SRC = 'https://www.vib.com.vn/vn/the-tin-dung/vib-one-card/bieu-phi-va-dieu-kien';

    private const VIB_MAX_SRC = 'https://www.vib.com.vn/vn/max-card/bieu-phi-va-dieu-kien-the-tin-dung';

    private const VPB_FEE_SRC = 'https://www.vpbank.com.vn/-/media/vpbank-latest/1retail/cards/Cap-nhat-bieu-phi-the-tin-dung-tai-VPBANK---Khoi-KHCN-20261019-tt.pdf';

    private const VPB_SHOPEE_SRC = 'https://www.vpbank.com.vn/tin-tuc/tin-vpbank/2026/thong-bao-dung-phat-hanh-moi-the-tin-dung-vpbank-shopee-visa';

    private const VIB_VERIFY = 'Số liệu VIB trích từ trang biểu phí vib.com.vn qua công cụ tìm kiếm (trang chặn đọc tự động) — nên mở trang xác minh trực tiếp.';

    /**
     * Ô chung của hồ sơ MCC SỞ HỮU mẫu (mẫu phải sở hữu đúng 1 hồ sơ).
     *
     * @var array<string, array{fx?:float, lounge?:int, availability?:string, note?:string, source?:string}>
     */
    private const PROFILES = [
        'mb-ultimate-jcb' => ['fx' => 1.5, 'note' => 'Phí ngoại tệ = chuyển đổi 0,5% + xử lý GD nước ngoài 1% (biểu phí MB 29/04/2026).', 'source' => self::MB_SRC],
        'mb-jcb-platinum' => ['fx' => 3.0, 'note' => 'Phí ngoại tệ = chuyển đổi 2% + xử lý GD nước ngoài 1% (biểu phí MB 29/04/2026).', 'source' => self::MB_SRC],
        'mb-jcb-classic-gold' => ['fx' => 3.0, 'note' => 'Phí ngoại tệ = chuyển đổi 2% + xử lý GD nước ngoài 1% (biểu phí MB 29/04/2026).', 'source' => self::MB_SRC],
        'vpbank-s-rewards-mastercard' => [
            'availability' => 'Không còn trong danh sách mở thẻ trên trang VPBank (tra 19/11/2026); vẫn có trong biểu phí 19/10/2026 — có thể đã ngừng mở mới.',
            'source' => self::VPB_FEE_SRC,
        ],
        'vpbank-flex' => [
            'availability' => 'Không còn trong danh sách mở thẻ trên trang VPBank (tra 19/11/2026); vẫn có trong biểu phí 19/10/2026 — có thể đã ngừng mở mới.',
            'source' => self::VPB_FEE_SRC,
        ],
        'vpbank-super-shopee-platinum-visa' => [
            'availability' => 'VPBank dừng phát hành mới thẻ Shopee Visa (Shopee Platinum, Super Shopee Platinum) từ 07/01/2026; thẻ đã phát hành vẫn dùng bình thường.',
            'source' => self::VPB_SHOPEE_SRC,
        ],
        'vib-one-card-visa-gold' => [
            'note' => 'Phòng chờ: hạng Gold/Platinum chỉ có lượt theo điều kiện (1 lượt mỗi 30 triệu chi tiêu ngoại tệ). Một bài cẩm nang VIB ghi phí ngoại tệ 4,4% khi không đủ điều kiện.',
            'source' => self::VIB_ONE_SRC,
        ],
        'vib-max-card-visa-starter' => [
            'note' => 'Phòng chờ: mọi gói thêm 1 lượt mỗi 30 triệu chi tiêu ngoại tệ ở nước ngoài; gói Elite có 2 lượt cố định/năm. Trang cẩm nang VIB ghi gói Starter miễn phí thường niên.',
            'source' => self::VIB_MAX_SRC,
        ],
    ];

    /**
     * Ô riêng từng hạng của hồ sơ dùng chung: [slug mẫu sở hữu hồ sơ, slug hạng].
     *
     * @var list<array{0:string, 1:string, 2: array{fee?:int, fx?:float, lounge?:int, note?:string, source:string}}>
     */
    private const OVERRIDES = [
        ['vib-max-card-visa-starter', 'vib-max-card-visa-starter', ['fee' => 0, 'note' => 'Gói Starter miễn phí thường niên.', 'source' => self::VIB_MAX_SRC]],
        ['vib-one-card-visa-gold', 'vib-one-card-visa-gold', ['fx' => 3.5, 'note' => 'Phí quản lý GD ngoại tệ 3,5% (tối thiểu 10.000đ).', 'source' => self::VIB_ONE_SRC]],
        ['vib-one-card-visa-gold', 'vib-one-card-visa-platinum', ['fx' => 3.0, 'note' => 'Phí quản lý GD ngoại tệ 3% (tối thiểu 10.000đ).', 'source' => self::VIB_ONE_SRC]],
        ['vib-one-card-visa-gold', 'vib-one-card-visa-signature', ['fx' => 1.0, 'lounge' => 4, 'note' => 'Phí quản lý GD ngoại tệ 1% (tối thiểu 10.000đ), miễn trong 3 kỳ sao kê đầu; 4 lượt phòng chờ/năm.', 'source' => self::VIB_ONE_SRC]],
        ['vib-max-card-visa-starter', 'vib-max-card-visa-elite', ['lounge' => 2, 'note' => '2 lượt phòng chờ cố định/năm.', 'source' => 'https://www.vib.com.vn/vn/max-card/diem-thuong-hoan-tien']],
    ];

    /**
     * Biểu phí VPBank 19/10/2026: [phí thường niên thẻ chính, phí ngoại tệ %] — GHI ĐÈ số
     * đang lưu (admin quyết định dùng biểu phí mới).
     *
     * @var array<string, array{0:int, 1:float}>
     */
    private const VPB_SCHEDULE = [
        'vpbank-stepup-mastercars' => [599000, 3.5],
        'vpbank-lady-mastercard' => [599000, 3.5],
        'vpbank-z-card-jcb' => [599000, 3.5],
        'vpbank-super-shopee-platinum-visa' => [599000, 3.5],
        'vpbank-flex' => [359000, 3.5],
        'vpbank-s-rewards-mastercard' => [599000, 3.5],
    ];

    /** @var array<string, string> Lưu ý thêm cho admin (nối vào `profile_todo`). */
    private const TODOS = [
        'vib-one-card-visa-gold' => self::VIB_VERIFY,
        'vib-one-card-visa-signature' => self::VIB_VERIFY.' Lượt phòng chờ Signature (4/năm) cần xác nhận.',
    ];

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $slugs = array_unique(array_merge(
            array_keys(self::PROFILES),
            array_keys(self::VPB_SCHEDULE),
            array_keys(self::TODOS),
            array_merge(...array_map(fn (array $o): array => [$o[0], $o[1]], self::OVERRIDES)),
        ));

        $templateIds = $db->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', $slugs)
            ->pluck('id', 'slug');

        $db->transaction(function () use ($db, $templateIds): void {
            foreach (self::PROFILES as $slug => $data) {
                $profile = $this->ownedProfile($db, $templateIds[$slug] ?? null);

                if ($profile !== null) {
                    $this->fill($db, 'credit_card_policy_mcc_profiles', $profile, $data);
                }
            }

            foreach (self::OVERRIDES as [$ownerSlug, $tierSlug, $data]) {
                $profile = $this->ownedProfile($db, $templateIds[$ownerSlug] ?? null);
                $tierId = $templateIds[$tierSlug] ?? null;

                if ($profile === null || $tierId === null) {
                    continue;
                }

                $key = ['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => $tierId];
                $row = $db->table('credit_card_policy_mcc_profile_template_fees')->where($key)->first();

                if ($row === null) {
                    $db->table('credit_card_policy_mcc_profile_template_fees')->insert($key + ['created_at' => now(), 'updated_at' => now()]);
                    $row = $db->table('credit_card_policy_mcc_profile_template_fees')->where($key)->first();
                }

                $this->fill($db, 'credit_card_policy_mcc_profile_template_fees', $row, $data);
            }

            foreach (self::VPB_SCHEDULE as $slug => [$fee, $fx]) {
                $profile = $this->ownedProfile($db, $templateIds[$slug] ?? null);

                if ($profile === null) {
                    continue;
                }

                $changes = [];

                if ($profile->annual_fee_primary === null || (float) $profile->annual_fee_primary !== (float) $fee) {
                    $changes['annual_fee_primary'] = $fee;
                }

                if ($profile->foreign_fee_percent === null || (float) $profile->foreign_fee_percent !== $fx) {
                    $changes['foreign_fee_percent'] = $fx;
                }

                // Bỏ câu ghi chú nhắc biểu phí cũ 27/11/2025, nối câu theo biểu phí mới.
                $sentences = preg_split('/(?<=\.)\s+/u', trim((string) $profile->annual_fee_note), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $sentences = array_values(array_filter($sentences, fn (string $s): bool => ! str_contains($s, '27/11/2025')));
                $line = 'Phí thường niên '.number_format($fee, 0, ',', '.').'đ, phí ngoại tệ '.str_replace('.', ',', (string) $fx).'% theo cập nhật biểu phí VPBank 19/10/2026.';

                if (! in_array($line, $sentences, true)) {
                    $sentences[] = $line;
                }

                $note = mb_substr(implode(' ', $sentences), 0, 500);

                if ($note !== (string) $profile->annual_fee_note) {
                    $changes['annual_fee_note'] = $note;
                }

                if ($changes !== []) {
                    if ($profile->info_source_url === null) {
                        $changes['info_source_url'] = self::VPB_FEE_SRC;
                        $changes['info_checked_at'] = self::CHECKED;
                    }

                    $db->table('credit_card_policy_mcc_profiles')->where('id', $profile->id)->update($changes + ['updated_at' => now()]);
                }
            }

            foreach (self::TODOS as $slug => $line) {
                if (isset($templateIds[$slug])) {
                    $this->appendTodo($db, (int) $templateIds[$slug], $line);
                }
            }
        });
    }

    public function down(): void
    {
        // Dữ liệu tham khảo — không tự xoá; khôi phục bằng backup nếu cần.
    }

    private function ownedProfile($db, ?int $templateId): ?object
    {
        if ($templateId === null) {
            return null;
        }

        $profiles = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->get();

        return $profiles->count() === 1 ? $profiles->first() : null;
    }

    /**
     * @param  array{fx?:float, lounge?:int, availability?:string, note?:string, source?:string}  $data
     */
    private function fill($db, string $table, object $row, array $data): void
    {
        $changes = [];

        // Phí thường niên chỉ nạp vào ô riêng hạng (cột `annual_fee` của bảng template_fees).
        if (isset($data['fee']) && property_exists($row, 'annual_fee') && $row->annual_fee === null) {
            $changes['annual_fee'] = $data['fee'];
        }

        if (isset($data['fx']) && $row->foreign_fee_percent === null) {
            $changes['foreign_fee_percent'] = $data['fx'];
        }

        if (isset($data['lounge']) && $row->lounge_visits_per_year === null) {
            $changes['lounge_visits_per_year'] = $data['lounge'];
        }

        if (isset($data['availability']) && $row->availability_note === null) {
            $changes['availability_note'] = $data['availability'];
        }

        if (isset($data['source']) && $row->info_source_url === null) {
            $changes['info_source_url'] = $data['source'];
            $changes['info_checked_at'] = self::CHECKED;
        }

        if (isset($data['note']) && ! str_contains((string) $row->annual_fee_note, $data['note'])) {
            $changes['annual_fee_note'] = mb_substr(trim(trim((string) $row->annual_fee_note).' '.$data['note']), 0, 500);
        }

        if ($changes !== []) {
            $db->table($table)->where('id', $row->id)->update($changes + ['updated_at' => now()]);
        }
    }

    private function appendTodo($db, int $templateId, string $line): void
    {
        $todo = (string) $db->table('credit_card_policy_templates')->where('id', $templateId)->value('profile_todo');

        if (str_contains($todo, $line)) {
            return;
        }

        $db->table('credit_card_policy_templates')->where('id', $templateId)
            ->update(['profile_todo' => mb_substr(trim($todo."\n".$line), 0, 5000)]);
    }
};
