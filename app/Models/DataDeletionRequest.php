<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Yêu cầu xóa dữ liệu Facebook/Instagram gửi từ trang công khai /data-deletion. */
class DataDeletionRequest extends Model
{
    public const PENDING_VERIFICATION = 'pending_verification';

    public const VERIFIED = 'verified';

    public const COMPLETED = 'completed';

    public const REJECTED = 'rejected';

    public const STATUSES = [
        self::PENDING_VERIFICATION => 'Chờ xác minh email',
        self::VERIFIED => 'Đã xác minh, chờ xử lý',
        self::COMPLETED => 'Đã xử lý xong',
        self::REJECTED => 'Đã từ chối',
    ];

    public const PLATFORMS = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'both' => 'Facebook và Instagram',
    ];

    protected $fillable = [
        'reference',
        'email',
        'platform',
        'account',
        'status',
        'verification_token_hash',
        'verification_sent_at',
        'verified_at',
        'processed_at',
        'processed_by',
        'admin_note',
        'result',
    ];

    protected $hidden = ['verification_token_hash'];

    protected $casts = [
        'verification_sent_at' => 'datetime',
        'verified_at' => 'datetime',
        'processed_at' => 'datetime',
        'result' => 'array',
    ];

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function platformLabel(): string
    {
        return self::PLATFORMS[$this->platform] ?? $this->platform;
    }

    /** Danh sách nền tảng cụ thể (facebook/instagram) mà yêu cầu này nhắm tới. */
    public function platformList(): array
    {
        return $this->platform === 'both' ? ['facebook', 'instagram'] : [$this->platform];
    }
}
