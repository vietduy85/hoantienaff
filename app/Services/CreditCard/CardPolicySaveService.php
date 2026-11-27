<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\UserCard;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lưu User Card KÈM policy trong MỘT transaction.
 *
 * ---------------------------------------------------------------------------
 * VÌ SAO CẦN LỚP NÀY
 * ---------------------------------------------------------------------------
 * Nút "Lưu thẻ" trên form thêm/sửa thẻ phải ghi 3 nhóm dữ liệu: thẻ, bản policy
 * clone riêng của thẻ, và các version/tier/rule/combo snapshot đi kèm. Nếu tách
 * thành 2 request (POST thẻ, rồi POST policy) thì:
 *
 *   - POST thẻ xong, POST policy lỗi ⇒ thẻ nằm trong DB không có policy, đúng cái
 *     trạng thái mà yêu cầu cấm.
 *   - Người dùng đóng tab giữa 2 request cũng tạo ra trạng thái đó.
 *
 * Nên cả hai việc phải chung transaction. Cả `UserCardService` và
 * `PolicyService` đã tự mở transaction riêng, nhưng Laravel nest được trên cùng
 * connection (`creditcard`) bằng SAVEPOINT nên gọi lồng nhau vẫn là MỘT
 * transaction thật sự: exception ở bước policy làm rollback luôn bước thẻ.
 *
 * ---------------------------------------------------------------------------
 * VÌ SAO KHÔNG ĐỂ CONTROLLER TỰ GHÉP
 * ---------------------------------------------------------------------------
 * Controller chỉ nhận payload, validate, rồi gọi `create()` / `update()` ở đây.
 * Quy tắc "card có policy là một khối" là quy tắc nghiệp vụ, đặt ở controller
 * thì endpoint nào khác quên gọi là hỏng âm thầm.
 *
 * ---------------------------------------------------------------------------
 * POLICY ĐƯỢC CHỌN Ở MÀN HÌNH THÊM/SỬA THẺ
 * ---------------------------------------------------------------------------
 * `$policy['template_id']` + `$policy['tiers']` mô tả DUY NHẤT những gì user
 * đã chọn/sửa trên form. Ba nhánh:
 *
 *   - Không gửi `policy`              ⇒ giữ nguyên hiện trạng (thêm: thẻ không policy).
 *   - Có `template_id`, không tiers   ⇒ clone nguyên blueprint template.
 *   - Có `template_id` + tiers        ⇒ clone rồi ghi bằng cấu hình đã sửa, vẫn 1 version.
 *   - Không `template_id`, có tiers   ⇒ sửa policy RIÊNG của thẻ ⇒ ghi đè version đang
 *                                      chạy, KHÔNG tạo version mới.
 *
 * Nhánh cuối là nhánh của nút "Chỉnh sửa" ở màn Sửa thẻ. Nó cố tình KHÔNG theo
 * append-only của `PolicyCloneService`: bấm "Lưu thẻ" là chỉnh lại cấu hình của
 * chính mình, sinh version mới mỗi lần sẽ đầy lịch sử bản trùng nội dung. Xem
 * `PolicyService::updateCurrentVersionInPlace()` để biết chỗ nào vẫn bất biến.
 *
 * `$policy['min_total_spend']` (Vạch Min-Spend) đi theo CâNG version đó, nên:
 * thẻ luôn có policy RIÊNG (clone từ mẫu) nên chỉnh Min trên thẻ KHÔNG đụng
 * System Policy — thẻ khác chọn lại mẫu đó vẫn nhận giá trị mặc định của mẫu.
 */
class CardPolicySaveService
{
    /**
     * Đổi chính sách trên thẻ ĐÃ CÓ chính sách ⇒ người dùng chọn áp từ đâu (`policy.apply_from`,
     * user chốt 26/11/2026). Vắng khoá khi sửa cấu hình riêng = giữ hành vi cũ (ghi đè tại chỗ);
     * vắng khoá khi chọn mẫu = áp từ kỳ hiện tại.
     */
    public const APPLY_CURRENT = 'current';

    public const APPLY_NEXT = 'next';

    public const APPLY_ALL = 'all';

    public const APPLY_MODES = [self::APPLY_CURRENT, self::APPLY_NEXT, self::APPLY_ALL];

    public function __construct(
        private readonly UserCardService $cards,
        private readonly PolicyService $policies,
        private readonly PolicyChoiceService $choices,
        private readonly StatementPeriodService $periods,
    ) {}

    /**
     * Thêm thẻ mới kèm policy.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $policy
     */
    public function create(int $userId, array $attributes, ?array $policy = null): UserCard
    {
        return DB::connection('creditcard')->transaction(function () use ($userId, $attributes, $policy): UserCard {
            $card = $this->cards->create($userId, $attributes);

            $this->applyPolicySelection($card, $policy, creating: true);

            return $card->refresh();
        });
    }

    /**
     * Sửa thẻ kèm policy.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $policy
     */
    public function update(int $userId, int $userCardId, array $attributes, ?array $policy = null): UserCard
    {
        return DB::connection('creditcard')->transaction(function () use ($userId, $userCardId, $attributes, $policy): UserCard {
            $card = $this->cards->update($userId, $userCardId, $attributes);

            $this->applyPolicySelection($card, $policy, creating: false);

            return $card->refresh();
        });
    }

    /**
     * Ghi lựa chọn policy của form vào thẻ vừa lưu.
     *
     * @param  array<string, mixed>|null  $policy
     */
    private function applyPolicySelection(UserCard $card, ?array $policy, bool $creating): void
    {
        if ($policy === null) {
            return;
        }

        $picks = isset($policy['choices']) && is_array($policy['choices']) ? $policy['choices'] : null;

        if ($picks !== null && $this->applyChoicesFromNextPeriod($card, $policy, $picks, $creating)) {
            return;
        }

        $this->persistSelection($card, $policy, $creating);

        if ($picks !== null) {
            $card->unsetRelation('currentPolicy');
            $version = $card->refresh()->currentPolicy;
            $template = $version?->template_id === null ? null : PolicyTemplate::query()->find($version->template_id);
            if ($version !== null && $template !== null) {
                $this->choices->apply($card, $version, $template, $picks);
            }
        }
    }

    /**
     * "Áp dụng từ kỳ sau" khi SỬA thẻ đang dùng policy riêng: tạo version mới hiệu lực từ đầu kỳ
     * sao kê kế tiếp (kỳ đang mở giữ danh mục cũ) rồi áp lựa chọn lên version đó. Cấu hình khác đã
     * sửa trên form (nếu có) đi cùng version mới. Trả `false` khi không thuộc trường hợp này.
     *
     * @param  array<string, mixed>  $policy
     * @param  array<int, mixed>  $picks
     */
    private function applyChoicesFromNextPeriod(UserCard $card, array $policy, array $picks, bool $creating): bool
    {
        if ($creating || ($policy['choice_from'] ?? PolicyChoiceService::FROM_CURRENT) !== PolicyChoiceService::FROM_NEXT
            || ($policy['template_id'] ?? null) !== null || $card->current_policy_id === null) {
            return false;
        }

        $current = $card->unsetRelation('currentPolicy')->currentPolicy;
        $template = $current?->template_id === null ? null : PolicyTemplate::query()->find($current->template_id);
        $config = $this->choices->config($template);
        if ($config === null) {
            return false;
        }

        $picks = $this->choices->validatePicks($config, $picks);
        $currentPicks = $this->choices->picksOf($current, $config);
        if (array_diff($picks, $currentPicks) === [] && array_diff($currentPicks, $picks) === []) {
            return false; // Không đổi lựa chọn ⇒ lưu như thường.
        }

        $overrides = (isset($policy['tiers']) ? ['tiers' => $policy['tiers']] : [])
            + (array_key_exists('min_total_spend', $policy) ? ['min_total_spend' => $policy['min_total_spend'] ?? 0] : [])
            + (array_key_exists('spend_qualification', $policy) ? ['spend_qualification' => $policy['spend_qualification']] : []);

        $start = $this->policies->makeRoomForPolicy($card, $this->choices->nextPeriodStart($card));
        $version = $this->policies->createVersion($card, $start, $overrides);
        $this->choices->apply($card, $version, $template, $picks);

        return true;
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function persistSelection(UserCard $card, array $policy, bool $creating): void
    {
        $templateId = $policy['template_id'] ?? null;
        $tiers = $policy['tiers'] ?? null;
        $effectiveFrom = $this->effectiveFrom($policy['effective_from'] ?? null);

        // Vạch Min-Spend của version (khác `tiers[].min_total_spend` là ngưỡng bậc).
        // CHỈ đưa vào payload khi form gửi khoá: form đã có ô nhập thì gửi, còn
        // payload không có khoá thì service con rơi về giá trị mẫu — đúng hành vi cũ,
        // không bị ghi đè. Ô để trống ⇒ 0 (xoá vạch Min); cột `min_total_spend`
        // NOT NULL nên chuẩn hoá ngay ở đây thay vì đẩy `null` xuống tầng dưới.
        $minTotalSpend = array_key_exists('min_total_spend', $policy)
            ? ['min_total_spend' => $policy['min_total_spend'] ?? 0]
            : [];

        // Điều kiện hoàn tiền đặc biệt: CHỈ đưa vào payload khi form GỬI khoá
        // (form chỉ gửi khi đang chỉnh sửa một bộ điều kiện đã có — xem
        // registerEditorMeta trong UI). Khoá vắng ⇒ chạy đúng hành vi "copy/giữ
        // nguyên bản clone" của PolicyCloneService; khoá `null` ⇒ gỡ bỏ điều kiện.
        $spendQualification = array_key_exists('spend_qualification', $policy)
            ? ['spend_qualification' => $policy['spend_qualification']]
            : [];

        $qualificationOverrides = $spendQualification;

        // Thẻ ĐÃ có chính sách ⇒ đây là ĐỔI chính sách: áp từ kỳ hiện tại / kỳ sau / tất cả.
        // Thẻ mới hoặc thẻ chưa từng có chính sách ⇒ bản đầu tiên, tự áp ngược mọi kỳ cũ.
        $hasPolicy = ! $creating && $card->current_policy_id !== null;
        $mode = $hasPolicy ? ($policy['apply_from'] ?? null) : null;

        if ($templateId !== null) {
            // Lưu thẻ lần nữa "re-chọn đúng mẫu đang chạy" mà không đổi cấu hình
            // gì thì KHÔNG được sinh history row mới (append-only đã tạo chuỗi
            // newest-root mỗi lần clone). Điều kiện chặt: cùng template, không
            // mang tiers/min-spend/spend-qualification nào, cùng ngày hiệu lực.
            // Mọi trường hợp còn lại vẫn clone như trước.
            if (! $creating && $mode === null && $tiers === null && $minTotalSpend === [] && $spendQualification === []) {
                $current = $card->unsetRelation('currentPolicy')->currentPolicy;

                if ($current !== null
                    && $current->template_id !== null
                    && (int) $current->template_id === (int) $templateId
                    && $current->effective_from !== null
                    && $current->effective_from->toDateString() === CarbonImmutable::instance($effectiveFrom)->toDateString()) {
                    // Re-chọn đúng template đang chạy ⇒ không đổi gì.
                    return;
                }
            }

            if ($hasPolicy) {
                $effectiveFrom = $this->policies->makeRoomForPolicy($card, $this->applyStart($card, $mode ?? self::APPLY_CURRENT));
            }

            // `cloneUserTemplate` tự phân nhánh system/own-user và từ chối
            // template của user khác — nhận luôn id client nhưng không tin nó.
            // `$tiers === null` ⇒ chỉ chọn mẫu, KHÔNG đụng blueprint; có tiers ⇒
            // clone rồi ghi đè cấu hình đã sửa, vẫn ra đúng MỘT version.
            // Guard applicability (bank/sản phẩm) nằm ở `PolicyService::cloneTemplate`
            // — điểm chung duy nhất, API không bypass được.
            $this->policies->cloneUserTemplate(
                $card,
                (int) $templateId,
                $effectiveFrom,
                $policy['name'] ?? null,
                $tiers === null
                    ? $minTotalSpend + $qualificationOverrides
                    : ['tiers' => $tiers] + $minTotalSpend + $qualificationOverrides,
            );

            return;
        }

        if ($tiers === null) {
            // KHÔNG có lựa chọn nào (giữ nguyên hiện trạng) thì cũng không đụng
            // tới điều kiện chi tiêu — client đã gửi `policy` nhưng rỗng.
            return;
        }

        if ($creating) {
            // Form thêm mà không chọn template vẫn cho sửa cấu hình tay: dựng
            // version 1 rồi áp ngay để không phát sinh version 2 rỗng.
            $this->policies->createFromScratch($card, $effectiveFrom, [
                'name' => $policy['name'] ?? 'Chính sách của tôi',
                'tiers' => $tiers,
            ] + $minTotalSpend + $qualificationOverrides);

            return;
        }

        if ($card->current_policy_id === null) {
            // Sửa thẻ mà thẻ chưa từng có policy (ví dụ thẻ tạo trước khi có tính
            // năng này) ⇒ đây là lần ĐẦU có cấu hình, nên tạo version 1.
            $this->policies->createFromScratch($card, $effectiveFrom, [
                'name' => $policy['name'] ?? 'Chính sách của tôi',
                'tiers' => $tiers,
            ] + $minTotalSpend + $qualificationOverrides);

            return;
        }

        $overrides = [
            'name' => $policy['name'] ?? null,
            'tiers' => $tiers,
        ] + $minTotalSpend + $qualificationOverrides;

        // Sửa con số, áp từ kỳ hiện tại / kỳ sau ⇒ version MỚI từ mốc đó; các kỳ trước giữ
        // cấu hình cũ.
        if ($mode === self::APPLY_CURRENT || $mode === self::APPLY_NEXT) {
            $start = $this->policies->makeRoomForPolicy($card, $this->applyStart($card, $mode));
            if ($overrides['name'] === null) {
                unset($overrides['name']); // không gửi tên ⇒ giữ tên bản đang chạy
            }

            $this->policies->createVersion($card, $start, $overrides);

            return;
        }

        // Sửa policy RIÊNG của thẻ ⇒ ghi đè version đang chạy, KHÔNG tạo version mới.
        // Mỗi lần bấm "Lưu thẻ" chỉ là chỉnh lại cấu hình của chính mình, nên lịch
        // sử version của thẻ không bị nhân lên các bản trùng nội dung. Bản ghi nguồn
        // (System Policy / User Policy) là dữ liệu khác nên không bị đụng, và lịch
        // sử version của System Policy vốn append-only vẫn nguyên vẹn.
        $version = $this->policies->updateCurrentVersionInPlace($card, $overrides);

        // "Tất cả các kỳ" ⇒ bản vừa sửa phủ toàn bộ dòng thời gian, các bản khác bị thay thế.
        if ($mode === self::APPLY_ALL) {
            $this->policies->extendToAllPeriods($card, $version);
        }
    }

    /** Ngày bắt đầu áp chính sách mới theo lựa chọn; `null` = tất cả các kỳ. */
    private function applyStart(UserCard $card, string $mode): ?CarbonImmutable
    {
        return match ($mode) {
            self::APPLY_ALL => null,
            self::APPLY_NEXT => $this->choices->nextPeriodStart($card),
            default => CarbonImmutable::parse($this->periods->currentPeriod($card)->period_start)->startOfDay(),
        };
    }

    /**
     * Ngày hiệu lực từ payload (chuỗi `Y-m-d`) thành `DateTimeInterface`.
     *
     * FormRequest đã chặn sai định dạng nên ở đây chỉ cần phòng dữ liệu rỗng và
     * trả về hôm nay.
     */
    private function effectiveFrom(mixed $value): DateTimeInterface
    {
        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::createFromFormat('Y-m-d', $value) ?: CarbonImmutable::now();
        }

        return CarbonImmutable::now();
    }

    /**
     * Policy hiện hành của thẻ sau khi lưu (dùng để trả kèm response).
     */
    public function currentPolicyOf(UserCard $card): ?Policy
    {
        return $this->policies->currentVersion($card);
    }

    /**
     * Chặn payload policy rỗng rác từ client: `tiers` phải là mảng các bậc.
     *
     * Controller gọi hàm này TRƯỚC khi mở transaction để trả 422 sớm, thay vì
     * rollback sau khi đã insert thẻ.
     *
     * @param  array<string, mixed>  $policy
     */
    public function validateSelection(array $policy): void
    {
        if (isset($policy['template_id']) && $policy['template_id'] !== null && (int) $policy['template_id'] <= 0) {
            throw new InvalidArgumentException('Chính sách đã chọn không hợp lệ.');
        }

        if (array_key_exists('tiers', $policy) && $policy['tiers'] !== null && ! is_array($policy['tiers'])) {
            throw new InvalidArgumentException('Cấu hình chính sách không hợp lệ.');
        }
    }
}
