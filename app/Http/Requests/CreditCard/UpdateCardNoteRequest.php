<?php

namespace App\Http\Requests\CreditCard;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ghi chú riêng của người dùng cho một thẻ (số TK thanh toán, số thẻ, mật khẩu sao kê…).
 *
 * Rỗng/toàn khoảng trắng ⇒ xoá ghi chú.
 */
class UpdateCardNoteRequest extends FormRequest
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
            'note' => ['present', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.max' => 'Ghi chú tối đa 500 ký tự.',
            'note.string' => 'Ghi chú không hợp lệ.',
        ];
    }

    public function note(): ?string
    {
        $note = trim((string) $this->input('note'));

        return $note === '' ? null : $note;
    }
}
