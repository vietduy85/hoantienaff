<?php

namespace App\Http\Requests\CreditCard;

use App\Models\CreditCard\CreditCardUserSetting;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Lưu thiết lập CHUNG của người dùng cho module Thẻ tín dụng.
 *
 * ---------------------------------------------------------------------------
 * `payment_reminder_days` LUÔN BẮT BUỘC, CÔNG TẮC TUỲ CHỌN
 * ---------------------------------------------------------------------------
 * Số ngày luôn phải có (kể cả khi tắt) để bật lại là dùng tiếp, không có trạng
 * thái "tắt mà không biết nhắc trước mấy ngày". `payment_reminder_enabled` chỉ tắt
 * nhắc TRƯỚC HẠN — cảnh báo đến hạn/quá hạn không tắt được (xem
 * `CreditCardUserSettingService::effectiveReminderDaysFor()`). Thiếu trường ⇒ giữ
 * nguyên công tắc đang có.
 *
 * ---------------------------------------------------------------------------
 * `user_id` KHÔNG CÓ TRONG `rules()` ⇒ BỊ BỎ QUA
 * ---------------------------------------------------------------------------
 * Người dùng lấy từ `auth()->id()`, không bao giờ từ request. Cùng nguyên tắc với
 * mọi endpoint khác của module.
 */
class UpdateCreditCardSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'payment_reminder_days' => [
                'required',
                'integer',
                'min:'.CreditCardUserSetting::MIN_PAYMENT_REMINDER_DAYS,
                'max:'.CreditCardUserSetting::MAX_PAYMENT_REMINDER_DAYS,
            ],
            'payment_reminder_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment_reminder_days.required' => 'Vui lòng nhập số ngày nhắc trước.',
            'payment_reminder_days.integer' => 'Số ngày nhắc trước phải là số nguyên.',
            'payment_reminder_days.min' => 'Số ngày nhắc trước phải từ '
                .CreditCardUserSetting::MIN_PAYMENT_REMINDER_DAYS.' ngày trở lên.',
            'payment_reminder_days.max' => 'Số ngày nhắc trước không được vượt quá '
                .CreditCardUserSetting::MAX_PAYMENT_REMINDER_DAYS.' ngày.',
        ];
    }

    /**
     * Số ngày đã ép về kiểu int.
     *
     * Ép kiểu ở đây thay vì để service nhận chuỗi: request đã bảo đảm là số nguyên
     * trong khoảng hợp lệ, nên chỗ ghi không cần đoán lại.
     */
    public function reminderDays(): int
    {
        return (int) $this->input('payment_reminder_days');
    }

    /** null = request không gửi công tắc ⇒ giữ nguyên. */
    public function reminderEnabled(): ?bool
    {
        return $this->has('payment_reminder_enabled') ? $this->boolean('payment_reminder_enabled') : null;
    }
}