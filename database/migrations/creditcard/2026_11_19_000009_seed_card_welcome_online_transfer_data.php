<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nạp "khuyến mãi mở thẻ", "mở thẻ online", "mở thẻ sang ngang" theo trang chính thức
 * của ngân hàng, tra ngày 19/11/2026.
 *
 * Quy ước:
 *   - `welcome_offer`: chỉ chương trình đang còn hiệu lực tại ngày tra; `welcome_offer_until`
 *     = ngày kết thúc ghi trên trang (NULL khi trang sản phẩm không ghi hạn).
 *   - `online_application = true` khi trang chính thức nêu đăng ký/mở thẻ online (web/app).
 *   - `card_to_card_issuance = true` chỉ khi ngân hàng công bố nhận thẻ tín dụng ngân hàng
 *     khác làm căn cứ mở thẻ. Không thấy công bố ⇒ để NULL (chưa rõ), KHÔNG ghi false.
 *   - Thẻ chưa tìm được nguồn (LPBank, BVBank, MB, VPBank Super Shopee/Flex/S Rewards…)
 *     không có trong danh sách ⇒ giữ NULL.
 *
 * AN TOÀN: chỉ ĐIỀN Ô TRỐNG trên hồ sơ MCC sở hữu duy nhất của mẫu; ghi chú NỐI thêm.
 * Chạy lại không đổi gì. down() không xoá (đã backup trước khi chạy).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const TCB_NOTE = 'Mở online trên Techcombank Mobile; thẻ mở điện tử chưa giao dịch quốc tế được tới khi cập nhật hồ sơ tại quầy.';

    private const SACOMBANK = ['online' => true, 'transfer' => true, 'note' => 'Sang ngang: chương trình cho chủ thẻ tín dụng ngân hàng khác, không cần chứng minh thu nhập, hạn mức 1,2× thẻ đang có (tối đa 500tr; thẻ hiện có từ 30tr). Mở online qua Sacombank Pay/website.'];

    private const MSB = ['online' => true, 'transfer' => true, 'note' => 'Đơn mở thẻ online chấp nhận thẻ tín dụng ngân hàng uy tín khác làm hồ sơ tài chính thay thế (trang hỏi đáp MSB).'];

    private const OCB_OFFER = ['online' => true, 'offer' => 'Mở thẻ chốt quà: tặng vali du lịch khi chi tiêu từ 10 triệu và từ 7 giao dịch trong 30 ngày kể từ kích hoạt.', 'until' => '2027-05-31'];

    /**
     * @var array<string, array{online?:bool, transfer?:bool, offer?:string, until?:string, note?:string}>
     */
    private const DATA = [
        // VPBank — trang mở thẻ 100% online cards.vpbank.com.vn + trang sản phẩm.
        'vpbank-stepup-mastercars' => ['online' => true, 'offer' => 'Hoàn tiền 400.000đ cho chủ thẻ mới (trang VPBank, không ghi hạn).'],
        'vpbank-lady-mastercard' => ['online' => true],
        'vpbank-z-card-jcb' => ['online' => true, 'offer' => 'Hoàn tiền 300.000đ cho khách hàng mở thẻ (trang VPBank, không ghi hạn).'],
        // Cake by VPBank — mở thẻ 100% online trên ứng dụng.
        'vpbank-cake-freedom-visa' => ['online' => true],
        'cake-2in1-premium' => ['online' => true],
        // TPBank — EVO mở 100% online.
        'tpb-evo' => ['online' => true],
        // VIB — đăng ký online qua website/MyVIB/Max; CT ưu đãi mở mới Q4/2026.
        'vib-one-card-visa-gold' => ['online' => true, 'offer' => 'Miễn phí thường niên năm đầu khi đạt chi tiêu tối thiểu (theo hạng thẻ) với ít nhất 2 giao dịch trong 30 ngày kể từ kích hoạt.', 'until' => '2026-12-31'],
        'vib-max-card-visa-starter' => ['online' => true, 'offer' => 'Miễn phí thường niên năm đầu; hoàn 1 tháng phí hội viên khi chi tiêu từ 1.000.000đ với ít nhất 2 giao dịch trong 30 ngày kể từ kích hoạt.', 'until' => '2026-12-31'],
        'vib-online-plus-2in1' => ['online' => true],
        // Techcombank — mở online trên app.
        'techcombank-everyday' => ['online' => true, 'note' => self::TCB_NOTE],
        'techcombank-visa-signature' => ['online' => true, 'note' => self::TCB_NOTE],
        'techcombank-spark-du-lich' => ['online' => true, 'note' => self::TCB_NOTE],
        'techcombank-spark-thoi-trang' => ['online' => true, 'note' => self::TCB_NOTE],
        'techcombank-spark-am-thuc' => ['online' => true, 'note' => self::TCB_NOTE],
        'techcombank-spark-online' => ['online' => true, 'note' => self::TCB_NOTE],
        // Shinhan — mở thẻ trực tuyến qua ứng dụng SOL.
        'shinhan-supreme-visa' => ['online' => true, 'offer' => 'Thưởng chào mừng 550.000đ khi kích hoạt và chi tiêu từ 1.000.000đ trong 60 ngày kể từ ngày phê duyệt (trang Shinhan, không ghi hạn).'],
        'shinhan-365-cashback-platinum' => ['online' => true],
        'shinhan-mylife-visa-bach-kim' => ['online' => true],
        'shinhan-visa-hi-point-chuan' => ['online' => true],
        'shinhan-visa-hi-point-vang' => ['online' => true],
        'shinhan-visa-hi-point-bach-kim' => ['online' => true],
        // HSBC — đăng ký trực tuyến; CT chào mừng Q4/2026 (Cash Back, Live+).
        'hsbc-cash-back' => ['online' => true, 'offer' => 'Miễn phí phát hành năm đầu và hoàn tối đa 2.000.000đ cho chủ thẻ chính mới (điều kiện theo thể lệ).', 'until' => '2026-12-31'],
        'hsbc-live-plus' => ['online' => true, 'offer' => 'Miễn phí phát hành năm đầu và hoàn tối đa 2.000.000đ cho chủ thẻ chính mới (điều kiện theo thể lệ).', 'until' => '2026-12-31'],
        // Sacombank.
        'sacombank-uniq-visa' => self::SACOMBANK,
        'sacombank-visa-platinum-cashback' => self::SACOMBANK,
        'sacombank-platinum-amex' => self::SACOMBANK,
        'sacombank-tiki-platinum' => self::SACOMBANK,
        // MSB.
        'msb-mdigi-mastercard' => self::MSB,
        'msb-online-visa' => self::MSB,
        // BIDV — SmartBanking/đăng ký trực tuyến; CT mở mới Q4/2026 cho Cashback 360.
        'bidv-visa-cashback-360' => ['online' => true, 'offer' => 'Hoàn 30% giao dịch từ 200.000đ, tối đa 300.000đ trong 30 ngày đầu.', 'until' => '2026-12-31'],
        'bidv-cashback-online-visa' => ['online' => true],
        // OCB — đăng ký trên OCB OMNI; CT "Mở thẻ chốt quà" 01/6/2026–31/5/2027.
        'ocb-jcb-platinum' => self::OCB_OFFER,
        'ocb-igen-mastercard-platinum' => self::OCB_OFFER,
        'ocb-mastercard-lifestyle' => self::OCB_OFFER,
        // UOB — CT chào mừng 01/10–31/12/2026.
        'uob-one' => ['offer' => 'Phiếu mua hàng 1.000.000đ khi kích hoạt và chi tiêu từ 3.000.000đ (tối thiểu 2 giao dịch) trong 60 ngày; miễn phí thường niên năm đầu.', 'until' => '2026-12-31'],
        // ACB — mở 100% online trên ACB ONE.
        'acb-visa-signature' => ['online' => true, 'offer' => 'Mở trên ACB ONE: e-voucher 100.000đ khi mở thành công + voucher 900.000đ khi chi tiêu từ 3 triệu trong 30 ngày (trang ACB, không ghi hạn).'],
        // VietinBank — CT hoàn tiền mở mới 01/09–31/12/2026.
        'vietinbank-visa-platinum-cashback' => ['offer' => 'Hoàn 200.000đ khi chi tiêu tích lũy từ 5 triệu trong 30 ngày, kèm 1 giao dịch gắn thẻ/thanh toán hóa đơn tự động/trả góp trên iPay.', 'until' => '2026-12-31'],
        // SeABank — mở trực tuyến qua website/SeAMobile.
        'seabank-sea-easy-visa' => ['online' => true],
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

                if ($profile->online_application === null && isset($data['online'])) {
                    $changes['online_application'] = $data['online'];
                }

                if ($profile->card_to_card_issuance === null && isset($data['transfer'])) {
                    $changes['card_to_card_issuance'] = $data['transfer'];
                }

                if ($profile->welcome_offer === null && isset($data['offer'])) {
                    $changes['welcome_offer'] = $data['offer'];
                    $changes['welcome_offer_until'] = $data['until'] ?? null;
                }

                if (isset($data['note']) && ! str_contains((string) $profile->annual_fee_note, $data['note'])) {
                    $changes['annual_fee_note'] = mb_substr(trim(trim((string) $profile->annual_fee_note).' '.$data['note']), 0, 500);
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
