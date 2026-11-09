<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LinkRequest extends Model
{
    protected $fillable = [
        'user_id',
        'original_url',
        'platform',
        'affiliate_account_id',
        'affiliate_url',
        'channel_links',
        'estimated_cashback',
        'status',
        'notes',
        'is_pinned',
        'pinned_at',
        'item_id',
        'shop_id',
        'product_name',
        'product_price',
        'product_link',
        'user_estimated_cashback',
        'cashback_rate',
        'shopee_commission_rate_at_create',
        'seller_commission_rate_at_create',
        'commission_rate_source',
        'commission_rate_captured_at',
        'commission_rate_status',
        'seller_commission',
        'shopee_commission',
        'rating',
        'is_xtra',
        'product_image',
        'shop_name',
        'sales',
        'data_source',
    ];

    protected function casts(): array
    {
        return [
            'channel_links' => 'array',
            'estimated_cashback' => 'decimal:2',
            'user_estimated_cashback' => 'decimal:2',
            'cashback_rate' => 'decimal:2',
            'shopee_commission_rate_at_create' => 'decimal:2',
            'seller_commission_rate_at_create' => 'decimal:2',
            'commission_rate_captured_at' => 'datetime',
            'is_pinned' => 'boolean',
            'pinned_at' => 'datetime',
            'is_xtra' => 'boolean',
            'rating' => 'decimal:2',
        ];
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeProcessing($query)
    {
        return $query->where('status', 'processing');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeRejected($query)
    {
        return $query->where('status', 'rejected');
    }

    public function scopeFailed($query)
    {
        return $query->where('status', 'failed');
    }

    public function scopePinned($query)
    {
        return $query->where('is_pinned', true);
    }

    public function scopeForUser($query, User $user)
    {
        return $query->where('user_id', $user->id);
    }

    public function getShortUrlAttribute(): string
    {
        $url = $this->affiliate_url;
        if (!$url) {
            return '';
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        $host = preg_replace('/^www\./', '', $host);

        $code = substr(md5($url), 0, 8);

        return $host . '/' . $code;
    }

    /**
     * Link dùng khi đăng lên Reels của kênh `facebook` / `instagram`: link riêng của kênh
     * (Affiliate ID của kênh) nếu có, không thì link thường.
     */
    public function urlForChannel(string $channel): ?string
    {
        $url = $this->channel_links[$channel]['url'] ?? null;

        return filled($url) ? (string) $url : $this->affiliate_url;
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isProcessing(): bool
    {
        return $this->status === 'processing';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
