<?php

namespace App\Services\Social;

use App\Models\DataDeletionRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Xử lý yêu cầu xóa dữ liệu Facebook/Instagram.
 *
 * Nguyên tắc:
 * - Không có gì bị xóa khi chưa xác minh email VÀ chưa có Admin bấm xử lý (execute()).
 * - Không ghi token vào log; bảng yêu cầu cũng không chứa token.
 * - Không đụng ví, sổ cái, đơn hàng, hoàn tiền: chỉ dữ liệu Facebook/Instagram.
 */
class DataDeletionService
{
    public const VERIFY_TTL_HOURS = 48;

    /** Nội dung thay thế cho comment đã bị xóa (giữ dòng để không phá giới hạn/đối soát). */
    public const SCRUBBED_MESSAGE = '[đã xóa theo yêu cầu]';

    public function __construct(private MetaConfig $meta) {}

    /**
     * Tạo yêu cầu mới ở trạng thái chờ xác minh.
     *
     * @return array{0: DataDeletionRequest, 1: string} [yêu cầu, mã xác minh dạng rõ — chỉ để đưa vào email]
     */
    public function submit(string $email, string $platform, string $account): array
    {
        $token = Str::random(48);

        $request = DataDeletionRequest::create([
            'reference' => 'DDR-'.strtoupper(Str::random(10)),
            'email' => mb_strtolower(trim($email)),
            'platform' => $platform,
            'account' => trim($account),
            'status' => DataDeletionRequest::PENDING_VERIFICATION,
            'verification_token_hash' => hash('sha256', $token),
            'verification_sent_at' => now(),
        ]);

        return [$request, $token];
    }

    /** @return 'verified'|'already'|'expired'|'invalid' */
    public function verify(string $reference, string $token): string
    {
        $request = DataDeletionRequest::where('reference', $reference)->first();

        if (! $request) {
            return 'invalid';
        }

        if ($request->status !== DataDeletionRequest::PENDING_VERIFICATION) {
            return 'already';
        }

        if (! $request->verification_token_hash || ! hash_equals($request->verification_token_hash, hash('sha256', $token))) {
            return 'invalid';
        }

        if ($request->verification_sent_at === null
            || $request->verification_sent_at->lt(now()->subHours(self::VERIFY_TTL_HOURS))) {
            return 'expired';
        }

        $request->update([
            'status' => DataDeletionRequest::VERIFIED,
            'verified_at' => now(),
            'verification_token_hash' => null,
        ]);

        return 'verified';
    }

    /** Tài khoản HoanTien có email trùng email đã xác minh (nếu có). */
    public function matchedUser(DataDeletionRequest $request): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [$request->email])->first();
    }

    /** Số comment Reels của người dùng khớp email, thuộc các nền tảng của yêu cầu, chưa bị xóa nội dung. */
    public function commentsToScrub(DataDeletionRequest $request): int
    {
        $user = $this->matchedUser($request);

        return $user ? $this->commentQuery($user, $request)->count() : 0;
    }

    /**
     * Thông tin giúp Admin đối chiếu: tài khoản khai báo có khớp kết nối đang lưu không, token còn trong .env không.
     *
     * @return array<string, array{configured: bool, matches: bool, env_fallback: bool}>
     */
    public function connectionInfo(DataDeletionRequest $request): array
    {
        $needle = mb_strtolower($request->account);
        $info = [];

        foreach ($request->platformList() as $platform) {
            $id = $platform === 'instagram' ? $this->meta->igUserId() : $this->meta->pageId();
            $token = $platform === 'instagram' ? $this->meta->igToken() : $this->meta->pageToken();
            $envToken = (string) config($platform === 'instagram' ? 'services.meta.ig_token' : 'services.meta.page_token');

            $info[$platform] = [
                'configured' => $id !== '' && $token !== '',
                'matches' => $id !== '' && str_contains($needle, mb_strtolower($id)),
                'env_fallback' => trim($envToken) !== '',
            ];
        }

        return $info;
    }

    /**
     * Thực hiện xóa. Chỉ gọi từ thao tác của Admin, chỉ với yêu cầu đã xác minh.
     *
     * @return array{comments_scrubbed: int, account_matched: bool, disconnected: list<string>, reels_deactivated: int, env_fallback: list<string>}
     */
    public function execute(DataDeletionRequest $request, User $admin, bool $disconnect): array
    {
        $summary = DB::transaction(function () use ($request, $admin, $disconnect) {
            $locked = DataDeletionRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== DataDeletionRequest::VERIFIED) {
                throw new DomainException('Chỉ xử lý được yêu cầu đã xác minh email và chưa xử lý.');
            }

            $user = $this->matchedUser($locked);
            $scrubbed = $user
                ? $this->commentQuery($user, $locked)->update([
                    'message' => self::SCRUBBED_MESSAGE,
                    'platform_comment_id' => null,
                    'error' => null,
                ])
                : 0;

            $disconnected = [];
            $deactivated = 0;
            $envFallback = [];

            if ($disconnect) {
                foreach ($locked->platformList() as $platform) {
                    if ($platform === 'facebook') {
                        $this->meta->save(['clear_page_token' => true, 'page_id' => '']);
                        $this->meta->recordTokenInfo(null);
                    } else {
                        $this->meta->save(['clear_ig_token' => true, 'ig_user_id' => '']);
                    }

                    $disconnected[] = $platform;
                    $deactivated += SocialReel::where('platform', $platform)->update(['is_active' => false, 'verified_at' => null]);

                    $envKey = $platform === 'instagram' ? 'services.meta.ig_token' : 'services.meta.page_token';
                    if (trim((string) config($envKey)) !== '') {
                        $envFallback[] = $platform;
                    }
                }

                // Tắt tính năng comment Reels: không còn kết nối hợp lệ để đăng.
                $this->meta->save(['enabled' => false]);
            }

            $summary = [
                'comments_scrubbed' => $scrubbed,
                'account_matched' => $user !== null,
                'disconnected' => $disconnected,
                'reels_deactivated' => $deactivated,
                'env_fallback' => $envFallback,
            ];

            $locked->update([
                'status' => DataDeletionRequest::COMPLETED,
                'processed_at' => now(),
                'processed_by' => $admin->id,
                'result' => $summary,
            ]);

            return $summary;
        });

        // Chỉ ghi id và số lượng — không bao giờ ghi token.
        Log::info('[DataDeletion] Đã xử lý yêu cầu', [
            'request_id' => $request->id,
            'processed_by' => $admin->id,
            'comments_scrubbed' => $summary['comments_scrubbed'],
            'disconnected' => $summary['disconnected'],
        ]);

        return $summary;
    }

    public function reject(DataDeletionRequest $request, User $admin, ?string $note): void
    {
        if (! in_array($request->status, [DataDeletionRequest::PENDING_VERIFICATION, DataDeletionRequest::VERIFIED], true)) {
            throw new DomainException('Yêu cầu này đã được xử lý.');
        }

        $request->update([
            'status' => DataDeletionRequest::REJECTED,
            'processed_at' => now(),
            'processed_by' => $admin->id,
            'admin_note' => $note,
            'verification_token_hash' => null,
        ]);

        Log::info('[DataDeletion] Đã từ chối yêu cầu', ['request_id' => $request->id, 'processed_by' => $admin->id]);
    }

    private function commentQuery(User $user, DataDeletionRequest $request)
    {
        return SocialReelComment::query()
            ->where('user_id', $user->id)
            ->whereIn('platform', $request->platformList())
            ->where('message', '!=', self::SCRUBBED_MESSAGE);
    }
}
