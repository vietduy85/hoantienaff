<?php

namespace App\Models\CreditCard;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * PolicyMccProfileDocument — tài liệu ngân hàng đính kèm của một hồ sơ MCC.
 *
 * File được lưu trên PRIVATE disk (`local` → `storage/app/private`), KHÔNG public.
 * Truy cập qua route tải có kiểm tra quyền; `path` không bao giờ lộ ra view công
 * khai (chỉ hiển thị `original_name`).
 *
 * @property int $id
 * @property int $policy_mcc_profile_id
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string|null $mime
 * @property string|null $extension
 * @property int $size
 * @property int|null $uploaded_by
 */
class PolicyMccProfileDocument extends CreditCardModel
{
    protected $table = 'credit_card_policy_mcc_documents';

    protected $fillable = [
        'policy_mcc_profile_id',
        'disk',
        'path',
        'original_name',
        'mime',
        'extension',
        'size',
        'uploaded_by',
        'doc_type',
        'issued_at',
        'effective_from',
        'effective_to',
        'doc_status',
        'source_url',
        'checked_at',
    ];

    /** Loại tài liệu ⇒ nhãn. */
    public const TYPES = [
        'terms' => 'Thể lệ hoàn tiền',
        'fee' => 'Biểu phí',
        'mcc_list' => 'Danh sách MCC',
        'web' => 'Trang web',
        'other' => 'Khác',
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_REFERENCE = 'reference';

    /** Trạng thái ⇒ nhãn (NULL = chưa phân loại). */
    public const STATUSES = [
        self::STATUS_ACTIVE => 'Đang áp dụng',
        self::STATUS_SUPERSEDED => 'Đã thay thế',
        self::STATUS_REFERENCE => 'Tham khảo',
    ];

    protected function casts(): array
    {
        return [
            'policy_mcc_profile_id' => 'integer',
            'size' => 'integer',
            'uploaded_by' => 'integer',
            'issued_at' => 'date',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'checked_at' => 'date',
        ];
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->doc_type] ?? 'Chưa phân loại';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->doc_status] ?? 'Chưa phân loại';
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(PolicyMccProfile::class, 'policy_mcc_profile_id');
    }

    public function exists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }

    public function humanSize(): string
    {
        $bytes = (int) $this->size;

        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1, ',', '.').' KB';
        }

        return number_format($bytes / (1024 * 1024), 1, ',', '.').' MB';
    }
}
