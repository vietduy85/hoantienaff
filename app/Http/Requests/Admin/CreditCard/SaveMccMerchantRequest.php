<?php

namespace App\Http\Requests\Admin\CreditCard;

use App\Models\CreditCard\MccMerchant;
use App\Services\CreditCard\MccMerchantService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Thêm/sửa một cặp (cửa hàng, MCC) ở "Quản trị → Merchant ↔ MCC". Quyền kiểm tra ở route.
 */
class SaveMccMerchantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'mcc' => ['required', 'regex:/^\d{4}$/'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nhập tên cửa hàng.',
            'mcc.required' => 'Nhập mã MCC.',
            'mcc.regex' => 'Mã MCC phải gồm đúng 4 chữ số.',
            'note.max' => 'Ghi chú tối đa 1000 ký tự.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $current = $this->route('mccMerchant');
            $dupe = MccMerchant::withTrashed()
                ->where('name_key', MccMerchantService::key((string) $this->input('name')))
                ->where('mcc', (string) $this->input('mcc'))
                ->when($current instanceof MccMerchant, fn ($q) => $q->where('id', '!=', $current->id))
                ->first();
            if ($dupe !== null) {
                $validator->errors()->add('name', $dupe->trashed()
                    ? "Cặp {$dupe->name} – {$dupe->mcc} đang nằm trong mục đã xoá; hãy khôi phục thay vì tạo mới."
                    : "Đã có cặp {$dupe->name} – {$dupe->mcc}.");
            }
        }];
    }

    /** @return array{name: string, name_key: string, mcc: string, note: string|null} */
    public function payload(): array
    {
        $name = trim((string) $this->input('name'));
        $note = trim((string) $this->input('note'));

        return [
            'name' => $name,
            'name_key' => MccMerchantService::key($name),
            'mcc' => (string) $this->input('mcc'),
            'note' => $note === '' ? null : $note,
        ];
    }
}
