<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\SpendQualification;
use App\Services\CreditCard\SpendQualificationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gắn "điều kiện hoàn tiền đặc biệt" vào blueprint mẫu hệ thống "MB Ultimate JCB" (23/11/2026).
 *
 * Điều kiện đã có sẵn ở mẫu điều kiện `dieu-kien-mb-ultimate-jcb` (chi tiêu khác ≥ 2.000.000đ/kỳ,
 * không tính Bảo hiểm, Y tế, Giáo dục, Nước ngoài online, Cửa hàng tiện lợi, Xăng dầu) và đã gắn vào
 * chính sách trên thẻ người dùng, nhưng CHƯA gắn vào blueprint của mẫu hệ thống ⇒ bộ tối ưu đề xuất
 * thẻ MB Ultimate mới chỉ với Bảo hiểm mà không đạt điều kiện.
 *
 * Chỉ THÊM (bỏ qua nếu blueprint đã có điều kiện). Không đụng chính sách trên thẻ người dùng.
 * down(): xoá đúng bản ghi điều kiện của blueprint do migration này tạo (dấu vết source_template_id).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        [$blueprintId, $qualificationTemplateId] = $this->targets();

        if ($blueprintId === null || $qualificationTemplateId === null) {
            return;
        }

        if (SpendQualification::query()->where('policy_version_id', $blueprintId)->exists()) {
            return;
        }

        $service = app(SpendQualificationService::class);
        $payload = $service->payloadForTemplate($qualificationTemplateId);

        if ($payload === null || ($payload['conditions'] ?? []) === []) {
            return;
        }

        $payload['source_template_id'] = $qualificationTemplateId;
        $service->persistForPolicyVersion($blueprintId, $payload, null);
    }

    public function down(): void
    {
        [$blueprintId, $qualificationTemplateId] = $this->targets();

        if ($blueprintId === null || $qualificationTemplateId === null) {
            return;
        }

        SpendQualification::query()
            ->where('policy_version_id', $blueprintId)
            ->where('source_template_id', $qualificationTemplateId)
            ->get()
            ->each->delete();
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function targets(): array
    {
        $db = DB::connection($this->connection);

        // Cùng blueprint mà bộ tối ưu dùng (`defaultBlueprint()`).
        $blueprint = PolicyTemplate::query()->system()->where('slug', 'mb-ultimate-jcb')->first()?->defaultBlueprint();
        $qualificationTemplateId = $db->table('credit_card_spend_qualification_templates')
            ->where('slug', 'dieu-kien-mb-ultimate-jcb')->value('id');

        return [
            $blueprint === null ? null : (int) $blueprint->id,
            $qualificationTemplateId === null ? null : (int) $qualificationTemplateId,
        ];
    }
};
