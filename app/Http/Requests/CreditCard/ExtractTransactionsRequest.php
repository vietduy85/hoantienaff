<?php

namespace App\Http\Requests\CreditCard;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Tệp giọng nói / ảnh gửi lên để AI trích xuất giao dịch nháp.
 *
 * Hai dạng gửi:
 *   - `file`    : MỘT tệp (ghi âm hoặc một ảnh) — dạng cũ, vẫn giữ.
 *   - `files[]` : NHIỀU ẢNH (tối đa {@see MAX_IMAGES}) đọc chung trong MỘT lượt AI,
 *                 để AI bỏ được giao dịch lặp giữa các ảnh chụp chồng lấn.
 *
 * Giới hạn kích thước chặt vì client đã nén sẵn (ảnh ≤ 2000px JPEG, âm thanh WAV
 * 16kHz mono ≤ 90 giây ≈ 2,9MB). Loại tệp kiểm theo NỘI DUNG (`mimetypes`), không
 * tin phần mở rộng.
 */
class ExtractTransactionsRequest extends FormRequest
{
    public const AUDIO_MIMES = ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/mpeg', 'audio/ogg', 'audio/flac', 'audio/aac', 'audio/mp4'];

    public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Số ảnh tối đa mỗi lượt. */
    public const MAX_IMAGES = 6;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required_without:files',
                'prohibits:files',
                'file',
                'max:4096',
                'mimetypes:'.implode(',', [...self::AUDIO_MIMES, ...self::IMAGE_MIMES]),
            ],
            'files' => ['required_without:file', 'array', 'min:1', 'max:'.self::MAX_IMAGES],
            // Nhiều tệp chỉ nhận ẢNH: ghi âm luôn gửi một tệp.
            'files.*' => ['file', 'max:4096', 'mimetypes:'.implode(',', self::IMAGE_MIMES)],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required_without' => 'Vui lòng ghi âm hoặc chọn ảnh.',
            'files.required_without' => 'Vui lòng ghi âm hoặc chọn ảnh.',
            'file.prohibits' => 'Chỉ gửi một kiểu tệp mỗi lần.',
            'file.file' => 'Tệp tải lên không hợp lệ.',
            'file.max' => 'Tệp quá lớn (tối đa 4MB). Hãy ghi âm ngắn hơn hoặc chọn ảnh nhỏ hơn.',
            'file.mimetypes' => 'Chỉ nhận ảnh (JPG, PNG, WebP) hoặc âm thanh ghi âm.',
            'files.max' => 'Tối đa '.self::MAX_IMAGES.' ảnh mỗi lần.',
            'files.*.file' => 'Tệp tải lên không hợp lệ.',
            'files.*.max' => 'Có ảnh quá lớn (tối đa 4MB mỗi ảnh).',
            'files.*.mimetypes' => 'Chỉ nhận ảnh JPG, PNG hoặc WebP.',
        ];
    }

    /** Các tệp đã qua validate, theo thứ tự gửi lên. @return list<UploadedFile> */
    public function uploads(): array
    {
        $single = $this->file('file');

        return $single instanceof UploadedFile ? [$single] : array_values((array) $this->file('files'));
    }

    /**
     * Nội dung các tệp cho extractor.
     *
     * @return list<array{bytes: string, mime: string}>
     */
    public function media(): array
    {
        return array_map(fn (UploadedFile $file): array => [
            'bytes' => (string) file_get_contents($file->getRealPath()),
            'mime' => (string) $file->getMimeType(),
        ], $this->uploads());
    }

    /** 'audio' | 'image' theo MIME thật của tệp (nhiều tệp luôn là ảnh). */
    public function kind(): string
    {
        $first = $this->uploads()[0] ?? null;

        return $first !== null && str_starts_with((string) $first->getMimeType(), 'audio/') ? 'audio' : 'image';
    }
}
