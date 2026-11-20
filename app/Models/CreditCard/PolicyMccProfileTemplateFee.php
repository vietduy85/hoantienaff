<?php

namespace App\Models\CreditCard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PolicyMccProfileTemplateFee — thông số thẻ RIÊNG của một mẫu (hạng thẻ) trong hồ sơ
 * MCC dùng chung nhiều hạng (VIB One Gold/Platinum/Signature…).
 *
 * Mỗi ô NULL = dùng giá trị CHUNG của hồ sơ ({@see PolicyMccProfile}). Phí (`annual_fee`,
 * `annual_spend_for_annual_fee_waiver`) là số QUY NĂM; `annual_fee_cycle_months` là chu kỳ
 * thu (12/3/1). Chỉ là thông tin tham khảo — không tham gia tính hoàn tiền hay ví.
 *
 * @property int $id
 * @property int $policy_mcc_profile_id
 * @property int $policy_template_id
 * @property string|null $annual_fee
 * @property int|null $annual_fee_cycle_months
 * @property string|null $annual_spend_for_annual_fee_waiver
 * @property string|null $foreign_fee_percent
 * @property int|null $lounge_visits_per_year
 * @property string|null $annual_fee_note
 * @property string|null $welcome_offer
 * @property CarbonImmutable|null $welcome_offer_until
 * @property bool|null $online_application
 * @property bool|null $card_to_card_issuance
 */
class PolicyMccProfileTemplateFee extends CreditCardModel
{
    protected $table = 'credit_card_policy_mcc_profile_template_fees';

    protected $fillable = [
        'policy_mcc_profile_id',
        'policy_template_id',
        'annual_fee',
        'annual_fee_cycle_months',
        'annual_spend_for_annual_fee_waiver',
        'foreign_fee_percent',
        'lounge_visits_per_year',
        'annual_fee_note',
        'welcome_offer',
        'welcome_offer_until',
        'online_application',
        'card_to_card_issuance',
        'availability_note',
        'info_source_url',
        'info_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'policy_mcc_profile_id' => 'integer',
            'policy_template_id' => 'integer',
            'annual_fee' => 'decimal:2',
            'annual_fee_cycle_months' => 'integer',
            'annual_spend_for_annual_fee_waiver' => 'decimal:2',
            'foreign_fee_percent' => 'decimal:2',
            'lounge_visits_per_year' => 'integer',
            'welcome_offer_until' => 'immutable_date',
            'online_application' => 'boolean',
            'card_to_card_issuance' => 'boolean',
            'info_checked_at' => 'immutable_date',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(PolicyMccProfile::class, 'policy_mcc_profile_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PolicyTemplate::class, 'policy_template_id');
    }
}
