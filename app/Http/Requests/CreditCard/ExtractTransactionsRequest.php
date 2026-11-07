<?php

namespace App\Http\Requests\CreditCard;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Tệp giọng nói / ảnh gửi lên để AI trích xuất giao dịch nháp.
 *
 * Giới hạn kích thước chặt vì client đã nén sẵn (ảnh ≤ 1600px, âm thanh WAV
 * 16kHz mono ≤ 30 giây ≈ 1MB). Loại tệp kiểm theo NỘI DUNG (`mimetypes`), không
 * tin phần mở rộng.
 */
class ExtractTransactionsRequest extends FormRequest
{
    public const AUDIO_MIMES = ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/mpeg', 'audio/ogg', 'audio/flac', 'audio/aac', 'audio/mp4'];

    public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'max:4096',
                'mimetypes:'.implode(',', [...self::AUDIO_MIMES, ...self::IMAGE_MIMES]),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Vui lòng ghi âm hoặc chọn ảnh.',
            'file.file' => 'Tệp tải lên không hợp lệ.',
            'file.max' => 'Tệp quá lớn (tối đa 4MB). Hãy ghi âm ngắn hơn hoặc chọn ảnh nhỏ hơn.',
            'file.mimetypes' => 'Chỉ nhận ảnh (JPG, PNG, WebP) hoặc âm thanh ghi âm.',
        ];
    }

    /** 'audio' | 'image' theo MIME thật của tệp. */
    public function kind(): string
    {
        return str_starts_with((string) $this->file('file')->getMimeType(), 'audio/') ? 'audio' : 'image';
    }
}
