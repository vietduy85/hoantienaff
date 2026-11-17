<?php

namespace App\Http\Requests\Admin\CreditCard;

use App\Models\CreditCard\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Thêm / sửa một mã MCC trong "Quản trị → Mã MCC & danh mục".
 *
 * `mcc` chỉ bắt buộc khi THÊM (route không có `{mccCode}`); khi sửa, mã là khoá nên
 * không đổi được. Danh mục mặc định chỉ nhận danh mục HỆ THỐNG.
 */
class SaveMccCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $creating = $this->route('mccCode') === null;

        return [
            'mcc' => $creating
                ? ['required', 'regex:/^\d{4}$/', Rule::unique('creditcard.credit_card_mcc_codes', 'mcc')]
                : ['prohibited'],
            'description_vi' => ['required', 'string', 'max:500'],
            'keywords' => ['nullable', 'string', 'max:1000'],
            'default_category_id' => [
                'nullable',
                'integer',
                Rule::exists('creditcard.credit_card_categories', 'id')->where('scope', Category::SCOPE_SYSTEM),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'mcc.required' => 'Nhập mã MCC.',
            'mcc.regex' => 'Mã MCC gồm đúng 4 chữ số.',
            'mcc.unique' => 'Mã MCC này đã có.',
            'mcc.prohibited' => 'Không đổi được mã MCC đã có.',
            'description_vi.required' => 'Nhập mô tả tiếng Việt.',
            'default_category_id.exists' => 'Danh mục không hợp lệ.',
        ];
    }
}
