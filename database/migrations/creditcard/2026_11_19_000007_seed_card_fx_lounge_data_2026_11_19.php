<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nạp PHÍ NGOẠI TỆ + LƯỢT PHÒNG CHỜ (và vài mức phí/miễn phí còn trống) theo tài
 * liệu chính thức của ngân hàng, tra ngày 19/11/2026.
 *
 * Quy ước:
 *   - `foreign_fee_percent`: tổng phí một giao dịch bằng ngoại tệ theo biểu phí chuẩn
 *     (cộng các cấu phần nếu ngân hàng tách: chuyển đổi + xử lý). KHÔNG lấy mức
 *     khuyến mãi có thời hạn. Ghi chú nêu "chưa VAT" khi biểu phí ghi như vậy.
 *   - `lounge_visits_per_year`: số lượt phòng chờ MIỄN PHÍ CỐ ĐỊNH/năm. Lượt phụ thuộc
 *     doanh số / chương trình có thời hạn KHÔNG cộng vào, chỉ ghi chú. 0 = trang sản
 *     phẩm/biểu phí chính thức không có quyền lợi phòng chờ miễn phí.
 *   - Thẻ chưa tìm được nguồn (VIB One, MB JCB, Sacombank Uniq/Tiki, TPBank EVO lounge,
 *     VPBank lounge…) KHÔNG có trong danh sách ⇒ giữ NULL.
 *
 * AN TOÀN: chỉ ĐIỀN Ô TRỐNG trên hồ sơ MCC sở hữu duy nhất của mẫu; ghi chú được NỐI
 * thêm (không ghi đè). Chạy lại không đổi gì. down() không xoá (đã backup).
 *
 * @see 2026_11_19_000005_add_fee_cycle_fx_lounge_fields
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    /**
     * slug mẫu sở hữu hồ sơ ⇒ dữ liệu. Khoá: fx (%), lounge (lượt/năm), fee, waiver, note.
     *
     * @var array<string, array{fx?:string, lounge?:int, fee?:int, waiver?:int, note?:string}>
     */
    private const DATA = [
        // VPBank — Biểu phí thẻ tín dụng KHCN 27/11/2025 (chưa VAT).
        'vpbank-stepup-mastercars' => ['fx' => '1.50', 'note' => 'Phí ngoại tệ 1,5% (tối thiểu 10.000đ) theo biểu phí VPBank 27/11/2025, chưa VAT.'],
        'vpbank-lady-mastercard' => ['fx' => '3.00', 'note' => 'Phí ngoại tệ 3% (tối thiểu 10.000đ) theo biểu phí VPBank 27/11/2025, chưa VAT.'],
        'vpbank-z-card-jcb' => ['fx' => '3.00', 'note' => 'Phí ngoại tệ 3% (tối thiểu 10.000đ) theo biểu phí VPBank 27/11/2025, chưa VAT.'],
        'vpbank-super-shopee-platinum-visa' => ['fx' => '3.00', 'note' => 'Phí ngoại tệ 3% (tối thiểu 10.000đ) theo biểu phí VPBank 27/11/2025, chưa VAT.'],
        'vpbank-flex' => ['fx' => '3.00', 'fee' => 299_000, 'note' => 'Tính năng thẻ tín dụng: phí thường niên 299.000đ, phí ngoại tệ 3% theo biểu phí VPBank 27/11/2025, chưa VAT.'],
        'vpbank-cake-freedom-visa' => ['fx' => '4.00', 'note' => 'Phí quản lý giao dịch ngoại tệ 4% (tối thiểu 10.000đ), chưa VAT — biểu phí Cake Freedom hiệu lực 01/06/2025.'],
        'cake-2in1-premium' => ['fx' => '0.00', 'lounge' => 8, 'note' => 'Gói Premium: phí ngoại tệ 0% (phí giao dịch ở nước ngoài 1,1%); 8 lượt phòng chờ, +1 lượt/quý khi chi 20tr/tháng 3 tháng liên tiếp (tối đa 2 lượt/quý). Biểu phí còn ghi phí thường niên 599.000đ (hoàn khi chi 150tr/năm) ngoài phí gói — cần xác nhận. Hiệu lực 10/11/2026, chưa VAT.'],
        // MSB — biểu phí hiệu lực 26/03/2025.
        'msb-mdigi-mastercard' => ['fx' => '3.00', 'lounge' => 0, 'note' => 'Phí quản lý GD ngoại tệ 3% (biểu phí MSB 26/03/2025). Trang sản phẩm không có quyền lợi phòng chờ.'],
        'msb-online-visa' => ['fx' => '3.00', 'lounge' => 0, 'note' => 'Phí quản lý GD ngoại tệ 3% (biểu phí MSB 26/03/2025). Trang sản phẩm không có quyền lợi phòng chờ.'],
        // LPBank — biểu phí JCB Ultimate (chưa VAT).
        'lpbank-ultimate-jcb' => ['fx' => '3.00', 'lounge' => 0, 'note' => 'Phí quản lý chuyển đổi chi tiêu ngoại tệ 3% (chưa VAT). Phòng chờ nội địa thu 409.091đ/lượt; lượt miễn phí chỉ theo chương trình JCB Premium Service (có thời hạn, theo chi tiêu nước ngoài).'],
        // BIDV — biểu phí áp dụng từ 21/11/2025 (chưa VAT): 1,36% xử lý + 1% chuyển đổi.
        'bidv-cashback-online-visa' => ['fx' => '2.36', 'lounge' => 0, 'note' => 'Phí ngoại tệ = 1,36% xử lý GD tại ĐVCNT nước ngoài + 1% chuyển đổi ngoại tệ (biểu phí BIDV 21/11/2025, chưa VAT). Không có quyền lợi phòng chờ.'],
        'bidv-visa-cashback-360' => ['fx' => '2.36', 'lounge' => 0, 'note' => 'Phí ngoại tệ = 1,36% xử lý GD tại ĐVCNT nước ngoài + 1% chuyển đổi ngoại tệ (biểu phí BIDV 21/11/2025, chưa VAT). Không có quyền lợi phòng chờ.'],
        // SeABank — biểu phí 11/06/2024 (bản mới nhất tìm được).
        'seabank-sea-easy-visa' => ['fx' => '3.52', 'lounge' => 0, 'fee' => 440_000, 'note' => 'Phí thường niên 440.000đ, phí chuyển đổi ngoại tệ và xử lý GD 3,52% (tối thiểu 11.000đ) theo biểu phí SeABank 11/06/2024. Không có quyền lợi phòng chờ.'],
        // Shinhan — biểu phí thẻ tín dụng cá nhân.
        'shinhan-supreme-visa' => ['fx' => '2.90', 'lounge' => 0, 'waiver' => 55_000_000],
        'shinhan-365-cashback-platinum' => ['fx' => '2.00', 'lounge' => 0, 'waiver' => 110_000_000],
        'shinhan-mylife-visa-bach-kim' => ['fx' => '2.90', 'lounge' => 0, 'waiver' => 110_000_000],
        'shinhan-visa-hi-point-chuan' => ['fx' => '2.90', 'lounge' => 0, 'waiver' => 35_000_000],
        'shinhan-visa-hi-point-vang' => ['fx' => '2.90', 'lounge' => 0, 'waiver' => 55_000_000],
        'shinhan-visa-hi-point-bach-kim' => ['fx' => '2.90', 'lounge' => 0, 'waiver' => 110_000_000],
        // Sacombank.
        'sacombank-visa-platinum-cashback' => ['lounge' => 0, 'note' => 'Phòng chờ chỉ tặng theo doanh số: +1 lượt khi đạt 100tr/quý (tối đa 6 lượt/quý, dùng 12 tháng) kèm thẻ Priority Pass — quy định Sacombank.'],
        'sacombank-platinum-amex' => ['fx' => '1.99', 'lounge' => 0, 'note' => 'Phí chuyển đổi ngoại tệ 1,99% (trang sản phẩm Sacombank). Trang sản phẩm không có quyền lợi phòng chờ.'],
        // UOB — biểu phí hiệu lực 28/07/2026.
        'uob-one' => ['fx' => '4.00', 'lounge' => 0, 'note' => 'Phí giao dịch nước ngoài 4% (biểu phí UOB 28/07/2026). Không có quyền lợi phòng chờ.'],
        // HSBC — biểu phí hiệu lực 01/09/2026.
        'hsbc-cash-back' => ['fx' => '3.50', 'lounge' => 0],
        'hsbc-live-plus' => ['fx' => '3.50', 'lounge' => 0],
        // TPBank — biểu phí hiệu lực 24/04/2026 (đã gồm VAT).
        'tpb-evo' => ['fx' => '3.00', 'note' => 'Phí chuyển đổi GD ngoại tệ 3% đã gồm VAT (biểu phí TPBank 24/04/2026); EVO thu "phí quản lý hạn mức" 495.000đ thay phí thường niên.'],
        // VIB — trang VIB chặn đọc trực tiếp; số theo trích dẫn trang biểu phí VIB.
        'vib-online-plus-2in1' => ['fx' => '3.50', 'note' => 'Phí quản lý GD ngoại tệ 3,5% (tối thiểu 10.000đ) — biểu phí VIB hiệu lực 19/03/2026.'],
        'vib-max-card-visa-starter' => ['fx' => '4.40', 'note' => 'Phí quản lý GD ngoại tệ 4,4% (tối thiểu 10.000đ); trang biểu phí Max Card ghi thêm phí thường niên 5.000đ/tháng cho gói Plus trở lên ngoài phí hội viên — cần xác nhận.'],
        // OCB — biểu phí áp dụng từ 16/01/2026.
        'ocb-jcb-platinum' => ['fx' => '2.95', 'note' => 'Phí xử lý GD ngoại tệ 2,95% (tối thiểu 10.000đ) — biểu phí OCB 16/01/2026.'],
        'ocb-igen-mastercard-platinum' => ['fx' => '2.95', 'note' => 'Phí xử lý GD ngoại tệ 2,95% (tối thiểu 10.000đ) — biểu phí OCB 16/01/2026.'],
        'ocb-mastercard-lifestyle' => ['fx' => '2.95', 'lounge' => 0, 'note' => 'Phí xử lý GD ngoại tệ 2,95% (tối thiểu 10.000đ) — biểu phí OCB 16/01/2026. Không có quyền lợi phòng chờ.'],
        // ACB.
        'acb-visa-signature' => ['fx' => '1.90', 'lounge' => 4, 'note' => 'Phòng chờ Dragon Pass 1 lượt/quý (4 lượt/năm). Phí xử lý GD ngoại tệ 1,9% + chênh lệch tỷ giá 0–1% (trang ACB).'],
        // Techcombank — phụ lục biểu phí 10/2026 (phí ngoại tệ áp dụng từ 11/4/2026).
        'techcombank-everyday' => ['fx' => '2.95', 'lounge' => 0],
        'techcombank-visa-signature' => ['fx' => '1.10', 'lounge' => 0, 'note' => 'Lượt phòng chờ chỉ có trong chương trình dành cho KH Private/Priority (theo chi tiêu, đã hết hạn).'],
        'techcombank-spark-du-lich' => ['fx' => '2.59', 'lounge' => 0],
        'techcombank-spark-thoi-trang' => ['fx' => '2.59', 'lounge' => 0],
        'techcombank-spark-am-thuc' => ['fx' => '2.59', 'lounge' => 0],
        'techcombank-spark-online' => ['fx' => '2.59', 'lounge' => 0],
        // VietinBank — biểu phí thẻ tín dụng quốc tế 30/03/2026 (chưa VAT).
        'vietinbank-visa-platinum-cashback' => ['fx' => '2.73', 'lounge' => 0, 'note' => 'Phí ngoại tệ = 1,82% chuyển đổi + 0,91% xử lý GD ngoại tệ (biểu phí VietinBank 30/03/2026, chưa VAT). Không thuộc chương trình phòng chờ Priority Pass.'],
        // BVBank — biểu phí áp dụng từ 11/10/2026.
        'bvbank-visa-ms' => ['fx' => '3.50', 'lounge' => 0],
        'bvbank-jcb-ms' => ['fx' => '3.50', 'lounge' => 0, 'waiver' => 60_000_000],
    ];

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $templateIds = $db->table('credit_card_policy_templates')
            ->where('scope', 'system')
            ->whereIn('slug', array_keys(self::DATA))
            ->pluck('id', 'slug');

        $db->transaction(function () use ($db, $templateIds): void {
            foreach (self::DATA as $slug => $data) {
                $templateId = $templateIds[$slug] ?? null;

                if ($templateId === null) {
                    continue;
                }

                $profiles = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->get();

                if ($profiles->count() !== 1) {
                    continue;
                }

                $profile = $profiles->first();
                $changes = [];

                if ($profile->foreign_fee_percent === null && isset($data['fx'])) {
                    $changes['foreign_fee_percent'] = $data['fx'];
                }

                if ($profile->lounge_visits_per_year === null && isset($data['lounge'])) {
                    $changes['lounge_visits_per_year'] = $data['lounge'];
                }

                if ($profile->annual_fee_primary === null && isset($data['fee'])) {
                    $changes['annual_fee_primary'] = $data['fee'];
                }

                if ($profile->annual_spend_for_annual_fee_waiver === null && isset($data['waiver'])) {
                    $changes['annual_spend_for_annual_fee_waiver'] = $data['waiver'];
                }

                if (isset($data['note']) && ! str_contains((string) $profile->annual_fee_note, $data['note'])) {
                    $note = trim(trim((string) $profile->annual_fee_note).' '.$data['note']);
                    $changes['annual_fee_note'] = mb_substr($note, 0, 500);
                }

                if ($changes !== []) {
                    $db->table('credit_card_policy_mcc_profiles')->where('id', $profile->id)
                        ->update($changes + ['updated_at' => now()]);
                }
            }
        });
    }

    public function down(): void
    {
        // Dữ liệu tham khảo — không tự xoá; khôi phục bằng backup nếu cần.
    }
};
