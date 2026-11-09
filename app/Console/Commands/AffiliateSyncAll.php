<?php

namespace App\Console\Commands;

use App\Services\AddLiveTag\ShopeeApiSyncService;
use App\Services\AddLiveTag\ShopeeMissingOrdersAlert;
use App\Services\Lazada\LazadaFinalizeService;
use App\Services\Lazada\LazadaOrderSyncService;
use App\Services\ShopeeFood\ShopeeFoodOrderSyncService;
use App\Services\TikTok\TikTokOrderSyncService;
use App\Services\WalletService;
use App\Support\AffiliateOrderUpdateStatus;
use App\Support\AffiliateSyncAttempt;
use App\Support\AffiliateSyncLock;
use App\Support\AffiliateSyncStatus;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Aggregate affiliate sync orchestrator — drives the full multi-platform
 * workflow in ONE Windows Task Scheduler run (task `WindowScheduleSync`,
 * every 3 hours from 07:00: 07/10/13/16/19/22). Task `HoanTien-Shopee-Missing-Check`
 * runs `--shopee-only --if-shopee-missing` hourly 12:00–22:00 to re-fetch Shopee
 * while yesterday's orders are still missing (see ShopeeMissingOrdersAlert):
 *
 *   [1/5] TikTok Sync
 *   [2/5] Lazada Sync
 *   [3/5] Lazada Finalize   (ONLY after a fully successful Lazada Sync)
 *   [4/5] ShopeeFood Sync
 *   [5/5] Shopee/AddLiveTag API Sync
 *
 * This is the SINGLE scheduled entry point for affiliate sync: the standalone
 * `HoanTien-TikTok-Sync` Windows task is disabled (TikTok runs here as step
 * [1/5] via the SAME TikTokOrderSyncService). The shared `affiliate:sync:lock`
 * is taken ONCE here at the top — the inner steps call their services directly
 * (no nested lock) so an inner step can never be skipped by lock contention.
 *
 * Windows Task Scheduler invokes `php artisan affiliate:sync-all` (no Laravel
 * Scheduler / schedule:run anywhere). Each platform calls its own service
 * DIRECTLY (no nested artisan processes) and runs inside an isolated
 * try/catch so one failure is logged and reported without losing the other
 * platforms' already-synced data.
 *
 * After each platform step finishes SUCCESSFULLY (even with 0 records) it
 * records a last-run marker via App\Support\AffiliateSyncStatus — this is what
 * the admin "Lần đồng bộ gần nhất" labels read, instead of the row-write
 * timestamps (`last_<platform>_sync_at`) that never move for protected feeds.
 * A failed/skipped step records no success marker (never a fake success).
 *
 * Every outcome ALSO records a per-platform attempt marker
 * (App\Support\AffiliateSyncAttempt: success / failed / skipped + a short
 * safe reason such as `lock_timeout`, `order_errors`, `exception`) so the
 * admin 24h warning can explain WHY an order feed went quiet.
 *
 * Hard rules preserved from the underlying services (NOT reimplemented here):
 *   - idempotent upserts (no duplicate orders / credits / WalletTransactions)
 *   - historical credited orders are never recalculated / downgraded /
 *     reversed (hasCompletedCashbackCredit), incl. Lazada 720/721/722
 *   - TikTok SETTLED belt + true-lock + historical protection unchanged
 *   - Lazada delivered_at = RAW deliveredTime only (never fulfilledTime),
 *     10-day window, reversal of NEW finalized orders returns
 *   - ShopeeFood API / cookie / pagination / commission / cashback untouched
 *   - Step 5 (Shopee/AddLiveTag): APPLY + wallet credit by default (Phase 2,
 *     enabled after the 3-way CSV/API/DB cross-check PASSed 2026-10-08);
 *     --shopee-dry-run keeps it read-only. Pagination must reach data==[] or
 *     abort. Credit goes ONLY through ConversionsImporter::credit() →
 *     WalletService::creditCashback() with idempotency + lifecycle guards.
 *
 * Exit codes: 0 = every step OK; 1 = anything failed (never silent).
 */
class AffiliateSyncAll extends Command
{
    protected $signature = 'affiliate:sync-all
                            {--shopee-dry-run : Run step 5 read-only (no row writes, no wallet credit) — verification mode}
                            {--shopee-apply : Deprecated no-op: applying rows + crediting is now the default}
                            {--shopee-from= : Shopee from date YYYY-MM-DD (default 14 days ago)}
                            {--shopee-to= : Shopee to date YYYY-MM-DD (optional)}
                            {--shopee-only : Run ONLY step 5 (Shopee/AddLiveTag), skips steps 1-4}
                            {--if-shopee-missing : Chỉ chạy khi đã quá 12h mà chưa có đơn Shopee hôm qua (task kiểm tra mỗi giờ)}
                            {--lock-wait=120 : Số giây tối đa chờ lock chống chạy chồng lấn (0 = không chờ)}';

    protected $description = 'Đồng bộ toàn bộ affiliate: TikTok → Lazada (sync + finalize) → ShopeeFood → Shopee/AddLiveTag API. Dành cho Windows Task Scheduler.';

    public function __construct(
        private readonly TikTokOrderSyncService $tikTokService,
        private readonly LazadaOrderSyncService $lazadaService,
        private readonly LazadaFinalizeService $lazadaFinalizer,
        private readonly ShopeeFoodOrderSyncService $shopeeFoodService,
        private readonly WalletService $wallet,
        private readonly ShopeeApiSyncService $shopeeSync,
        private readonly ShopeeMissingOrdersAlert $missingAlert,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $started = now();
        $shopeeOnly = (bool) $this->option('shopee-only');

        // Task kiểm tra mỗi giờ (12h–22h): đã có đơn Shopee hôm qua thì thôi, không gọi API, không lấy lock.
        if ($this->option('if-shopee-missing') && $this->missingAlert->missingDate() === null) {
            $this->info('Đơn Shopee hôm qua đã có (hoặc chưa tới 12h) — không cần đồng bộ lại.');

            return self::SUCCESS;
        }

        $this->box("Affiliate Sync All\nStarted: {$started->format('Y-m-d H:i:s')}");
        Log::info('Affiliate Sync All started', ['started_at' => $started->format('Y-m-d H:i:s')]);

        $lock = Cache::lock(AffiliateSyncLock::KEY, AffiliateSyncLock::SECONDS);
        $lockWaitSeconds = max(0, (int) $this->option('lock-wait'));

        // Bounded wait: nếu một phiên sync khác (admin sync / import CSV / lượt
        // chạy trước) đang giữ lock, CHỜ tối đa $lockWaitSeconds giây để chạy
        // tiếp thay vì bỏ qua cả lượt. Hết thời gian chờ → thất bại rõ ràng
        // (KHÔNG báo thành công khi thực tế chưa đồng bộ). Lock vẫn đảm bảo
        // không có hai phiên ghi đơn/cashback chồng lấn.
        try {
            $lock->block($lockWaitSeconds);
        } catch (LockTimeoutException) {
            $this->error("[BLOCK] Một phiên đồng bộ affiliate khác đang giữ lock > {$lockWaitSeconds}s — bỏ qua lần này (chống chạy chồng lấn).");
            Log::warning('Affiliate Sync All skipped (lock timeout)', [
                'started_at' => $started->format('Y-m-d H:i:s'),
                'lock_wait_seconds' => $lockWaitSeconds,
            ]);

            $this->recordSkippedAttempts($shopeeOnly, 'lock_timeout');

            return self::FAILURE;
        }

        $hasError = false;

        try {
            if (! $shopeeOnly) {
                // [1/5] TikTok Sync — always run; failure never blocks the rest.
                if (! $this->runStep(1, 5, 'TikTok Sync', fn (): bool => $this->syncTikTok())) {
                    $hasError = true;
                }

                // [2/5] Lazada Sync — the gate for Finalize.
                $lazadaSyncOk = $this->runStep(2, 5, 'Lazada Sync', fn (): bool => $this->syncLazada());
                if (! $lazadaSyncOk) {
                    $hasError = true;
                }

                // [3/5] Lazada Finalize — MANDATORY: only when Lazada Sync fully
                // succeeded. Finalize never rolls back a successful sync.
                if ($lazadaSyncOk) {
                    if (! $this->runStep(3, 5, 'Lazada Finalize', fn (): bool => $this->finalizeLazada())) {
                        $hasError = true;
                    }
                } else {
                    $this->warn('[3/5] Lazada Finalize SKIPPED — Lazada Sync was not fully successful.');
                    Log::warning('Affiliate Sync All: Lazada Finalize skipped because Lazada Sync failed', [
                        'started_at' => $started->format('Y-m-d H:i:s'),
                    ]);
                }

                // [4/5] ShopeeFood Sync — always run (independent feed).
                if (! $this->runStep(4, 5, 'ShopeeFood Sync', fn (): bool => $this->syncShopeeFood())) {
                    $hasError = true;
                }
            }

            // [5/5] Shopee/AddLiveTag API Sync — apply + credit unless --shopee-dry-run.
            if (! $this->runStep(5, 5, 'Shopee/AddLiveTag API Sync', fn (): bool => $this->syncShopeeAddLiveTag())) {
                $hasError = true;
            }

            if (! $this->option('shopee-dry-run')) {
                try {
                    if ($this->missingAlert->notifyIfMissing()) {
                        $this->warn('Quá 12h vẫn chưa có đơn Shopee hôm qua — đã gửi cảnh báo cho admin.');
                    }
                } catch (\Throwable $e) {
                    Log::warning('Shopee missing-orders alert failed', ['message' => $this->safeMessage($e)]);
                }
            }
        } finally {
            $lock->release();
        }

        $finished = now();
        $duration = round($started->diffInMilliseconds($finished) / 1000, 3);

        if ($hasError) {
            $this->box("Affiliate Sync All completed WITH ERRORS\nFinished: {$finished->format('Y-m-d H:i:s')}");
            Log::error('Affiliate Sync All completed with errors', [
                'finished_at' => $finished->format('Y-m-d H:i:s'),
                'duration_seconds' => $duration,
            ]);

            return self::FAILURE;
        }

        $this->box("Affiliate Sync All completed\nFinished: {$finished->format('Y-m-d H:i:s')}");
        Log::info('Affiliate Sync All completed', [
            'finished_at' => $finished->format('Y-m-d H:i:s'),
            'duration_seconds' => $duration,
        ]);

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------
    //  Step runner (isolated exception handling + logging)
    // ------------------------------------------------------------------

    /**
     * Print the step header, run the step, report success/failure. Returns
     * FALSE when the step threw OR when the step itself reported errors.
     */
    private function runStep(int $step, int $total, string $label, \Closure $fn): bool
    {
        $this->newLine();
        $this->info("[{$step}/{$total}] {$label}");

        Log::info("{$label} started", [
            'step' => $step,
            'started_at' => now()->format('Y-m-d H:i:s'),
        ]);

        try {
            $ok = $fn();
        } catch (\Throwable $e) {
            $this->error("{$label} FAILED: {$this->safeMessage($e)}");

            Log::error("{$label} failed", [
                'platform' => $label,
                'step' => $step,
                'exception' => get_class($e),
                'message' => $this->safeMessage($e),
                'timestamp' => now()->format('Y-m-d H:i:s'),
            ]);

            return false;
        }

        if (! $ok) {
            Log::warning("{$label} completed with errors", [
                'step' => $step,
                'finished_at' => now()->format('Y-m-d H:i:s'),
            ]);
        } else {
            Log::info("{$label} completed", [
                'step' => $step,
                'finished_at' => now()->format('Y-m-d H:i:s'),
            ]);
        }

        return $ok;
    }

    // ------------------------------------------------------------------
    //  Platform steps (service direct calls)
    // ------------------------------------------------------------------

    private function syncTikTok(): bool
    {
        try {
            // Same production call as affiliate:tiktok-sync --sync: fetch ALL
            // RioHub orders, upsert + idempotent wallet lifecycle.
            $result = $this->tikTokService->run(creditWallet: true);
        } catch (\Throwable $e) {
            AffiliateSyncAttempt::record(
                AffiliateSyncAttempt::TIKTOK,
                AffiliateSyncAttempt::STATE_FAILED,
                'exception',
            );

            throw $e;
        }

        $this->resultSummary('TikTok', [
            ['Orders fetched', (string) $result->ordersFetched],
            ['Items fetched', (string) $result->itemsFetched],
            ['Inserted', (string) $result->inserted],
            ['Updated', (string) $result->updated],
            ['Skipped', (string) $result->skipped],
            ['Wallet credits', (string) $result->cashbackCredited],
            ['Wallet reversals', (string) $result->cashbackReversed],
            ['Protected', (string) $result->protectedSkipped],
            ['Errors', (string) $result->errors],
        ]);

        $this->logResult('TikTok Sync completed', $result->toArray());

        if ($result->errors > 0) {
            AffiliateSyncAttempt::record(
                AffiliateSyncAttempt::TIKTOK,
                AffiliateSyncAttempt::STATE_FAILED,
                'order_errors',
            );
            $this->warn('TikTok Sync completed with errors');

            return false;
        }

        // Success marker for the admin "last sync" display. Independent of
        // whether any row changed (see App\Support\AffiliateSyncStatus).
        AffiliateSyncStatus::record(AffiliateSyncStatus::TIKTOK);
        AffiliateSyncAttempt::record(
            AffiliateSyncAttempt::TIKTOK,
            AffiliateSyncAttempt::STATE_SUCCESS,
            'success',
        );

        $this->info('TikTok Sync completed');

        return true;
    }

    private function syncLazada(): bool
    {
        try {
            // Same production call as the admin Lazada sync: current month,
            // persist rows + idempotent wallet lifecycle (reversal of finalized
            // returned orders). NEVER credits estimates — finalize does that.
            $result = $this->lazadaService->run(
                from: LazadaOrderSyncService::defaultSyncFrom(),
                persist: true,
                creditWallet: true,
            );
        } catch (\Throwable $e) {
            AffiliateSyncAttempt::record(
                AffiliateSyncAttempt::LAZADA,
                AffiliateSyncAttempt::STATE_FAILED,
                'exception',
            );

            throw $e;
        }

        $this->resultSummary('Lazada', [
            ['Months fetched', (string) $result->monthsFetched],
            ['Pages fetched', (string) $result->pagesFetched],
            ['Records fetched', (string) $result->recordsFetched],
            ['Inserted', (string) $result->inserted],
            ['Updated', (string) $result->updated],
            ['Pending', (string) $result->pending],
            ['Completed', (string) $result->completed],
            ['Cancelled', (string) $result->cancelled],
            ['Unknown statuses', (string) $result->unknownStatuses],
            ['Wallet credits', (string) $result->cashbackCredited],
            ['Wallet reversals', (string) $result->cashbackReversed],
            ['Protected', (string) $result->protectedSkipped],
            ['Errors', (string) $result->errors],
        ]);

        $this->logResult('Lazada Sync completed', $result->toArray());

        if ($result->errors > 0) {
            AffiliateSyncAttempt::record(
                AffiliateSyncAttempt::LAZADA,
                AffiliateSyncAttempt::STATE_FAILED,
                'order_errors',
            );
            $this->warn('Lazada Sync completed with errors — finalize sẽ KHÔNG chạy.');

            return false;
        }

        // Success marker — recorded even when records_fetched = 0, so the
        // admin "last sync" time reflects the RUN, not the last row write.
        AffiliateSyncStatus::record(AffiliateSyncStatus::LAZADA);
        AffiliateSyncAttempt::record(
            AffiliateSyncAttempt::LAZADA,
            AffiliateSyncAttempt::STATE_SUCCESS,
            'success',
        );

        $this->info('Lazada Sync completed');

        return true;
    }

    private function finalizeLazada(): bool
    {
        $counts = $this->lazadaFinalizer->run($this->wallet);

        $this->resultSummary('Lazada Finalize', [
            ['Rows checked', (string) $counts['checked']],
            ['Eligible', (string) $counts['eligible']],
            ['Finalized (credited)', (string) $counts['finalized']],
            ['Credited', (string) $counts['credited']],
            ['Skipped', (string) $counts['skipped']],
            ['Historical protected', (string) $counts['historical_protected']],
            ['Reversed (informational)', (string) $counts['reversed']],
            ['Errors', (string) $counts['errors']],
        ]);

        if ($counts['errors'] > 0) {
            Log::error('Lazada Finalize completed with errors', [
                'timestamp' => now()->format('Y-m-d H:i:s'),
                'counts' => $counts,
            ]);
            $this->warn('Lazada Finalize completed with errors');

            return false;
        }

        $this->info('Lazada Finalize completed');

        return true;
    }

    private function syncShopeeFood(): bool
    {
        // Same production call as the admin ShopeeFood sync.
        $result = $this->shopeeFoodService->runAll(persist: true, creditWallet: true);

        $this->resultSummary('ShopeeFood', [
            ['Checkouts fetched', (string) $result->checkoutsFetched],
            ['Orders fetched', (string) $result->ordersFetched],
            ['Items fetched', (string) $result->itemsFetched],
            ['Inserted', (string) $result->inserted],
            ['Updated', (string) $result->updated],
            ['Pending', (string) $result->pending],
            ['Completed', (string) $result->completed],
            ['Cancelled', (string) $result->cancelled],
            ['Wallet credits', (string) $result->cashbackCredited],
            ['Wallet reversals', (string) $result->cashbackReversed],
            ['Errors', (string) $result->errors],
        ]);

        $this->logResult('ShopeeFood Sync completed', $result->toArray());

        if ($result->errors > 0) {
            $this->warn('ShopeeFood Sync completed with errors');

            return false;
        }

        AffiliateSyncStatus::record(AffiliateSyncStatus::SHOPEEFOOD);

        $this->info('ShopeeFood Sync completed');

        return true;
    }

    // ------------------------------------------------------------------
    //  Step 5: Shopee / AddLiveTag conversions API (Phase 1 plan + Phase 2)
    // ------------------------------------------------------------------

    /**
     * Default: fetch → plan → apply rows → credit wallet (Phase 2, enabled).
     * --shopee-dry-run: the whole step stays read-only (verification mode).
     * The pipeline itself lives in ShopeeApiSyncService — the SAME service the
     * admin order-sync screen runs — so the Windows Task and the manual button
     * can never drift apart. Wallet credit runs ONLY through
     * ConversionsImporter::credit() → WalletService::creditCashback()
     * (completed + cashback>0 + user resolved + not credited/locked/finalized/
     * reversed; cancelled never gets a NEW credit; no reversal here — spec §5/§11).
     */
    private function syncShopeeAddLiveTag(): bool
    {
        $dryRun = (bool) $this->option('shopee-dry-run');
        $from = $this->option('shopee-from');
        $to = $this->option('shopee-to');

        $this->info('Shopee/AddLiveTag: from='.($from ?: ShopeeApiSyncService::defaultFrom()).' to='.($to ?: '-').' mode='.($dryRun ? 'DRY-RUN (read-only)' : 'APPLY + CREDIT'));

        $result = $this->shopeeSync->runAll(from: $from, to: $to, dryRun: $dryRun);

        $this->line('  api http: '.($result['api_http_status'] ?? '-')
            .' | business: '.($result['api_business_status'] ?? '-')
            .' | pages: '.($result['api_pages_fetched'] ?? 0)
            .' | records: '.($result['api_records'] ?? 0)
            .' | sync_state: '.($result['sync_state'] ?? '-'));
        if (! empty($result['notice'])) {
            $this->line('  notice: '.$result['notice']);
        }

        if ($result['error'] !== null) {
            $this->error($result['error']);

            if (! $dryRun) {
                AffiliateSyncAttempt::record(
                    AffiliateSyncAttempt::SHOPEE,
                    AffiliateSyncAttempt::STATE_FAILED,
                    'fetch_or_apply_error',
                );
            }

            return false;
        }

        $this->line('  raw items: '.$result['raw_items']);
        $this->line('  normalized: '.$result['normalized']);
        $this->line('  create: '.$result['plan_create']);
        $this->line('  update: '.$result['plan_update']);
        $this->line('  protected: '.$result['plan_protected']);
        $this->line('  user_conflict: '.$result['user_conflict']);
        $this->line('  sub_id_mismatch: '.$result['sub_id_mismatch']);
        $this->line('  overlap groups: '.$result['overlap_groups']);

        if ($dryRun) {
            $this->info('Shopee/AddLiveTag: READ-ONLY (dry-run) — no DB writes, no wallet credit.');
            // Dry-run records NOTHING (no attempt marker, no success marker):
            // verification runs must never look like a completed production sync.

            return true;
        }

        $this->line('  applied created: '.$result['applied_created'].' updated: '.$result['applied_updated']);
        $this->line('  orders written (rows): '.$result['orders_written']);

        $credit = $result['credit'];
        $this->resultSummary('Shopee/AddLiveTag Wallet', [
            ['Checked', (string) $credit['checked']],
            ['Credited (new)', (string) $credit['credited']],
            ['Already credited', (string) $credit['already_credited']],
            ['Protected (skip)', (string) $credit['protected']],
            ['User conflict (skip)', (string) $credit['user_conflict']],
            ['Not completed', (string) $credit['not_completed']],
            ['Zero cashback', (string) $credit['zero_cashback']],
            ['No user', (string) $credit['no_user']],
            ['Errors', (string) $credit['errors']],
        ]);

        if ($credit['errors'] > 0) {
            $this->warn('Shopee/AddLiveTag sync applied but wallet credit completed with errors');
            AffiliateSyncAttempt::record(
                AffiliateSyncAttempt::SHOPEE,
                AffiliateSyncAttempt::STATE_FAILED,
                'credit_errors',
            );

            return false;
        }

        $syncState = (string) ($result['sync_state'] ?? 'success');

        // 0 records is a valid outcome inside the 24h freshness window, but
        // once the feed is already stale (no Shopee order row updated for
        // >24h) an empty API response means the sync did NOT bring any order:
        // report a real failure instead of a fake success (and do not advance
        // the "last successful run" marker).
        if ($syncState === 'success_zero'
            && AffiliateOrderUpdateStatus::evaluate('shopee')['state'] === 'stale') {
            $this->warn('Shopee/AddLiveTag trả về 0 bản ghi trong khi đã quá 24 giờ không có đơn Shopee nào được cập nhật — coi là THẤT BẠI (kiểm tra API key/dữ liệu AddLiveTag).');
            Log::warning('[AddLiveTag] zero records while Shopee feed is stale', [
                'sync_state' => $syncState,
                'from' => $result['from'],
                'to' => $result['to'],
                'api_http_status' => $result['api_http_status'],
                'api_business_status' => $result['api_business_status'],
                'records' => $result['api_records'],
            ]);
            AffiliateSyncAttempt::record(
                AffiliateSyncAttempt::SHOPEE,
                AffiliateSyncAttempt::STATE_FAILED,
                'zero_records_stale',
            );

            return false;
        }

        if ($syncState === 'success_zero') {
            $this->warn('Shopee/AddLiveTag trả về 0 bản ghi trong khoảng này (feed vẫn trong ngưỡng 24h).');
        }

        // Real apply path only — dry-run returned earlier, so verification
        // runs never masquerade as a completed Shopee sync.
        AffiliateSyncStatus::record(AffiliateSyncStatus::SHOPEE);
        AffiliateSyncAttempt::record(
            AffiliateSyncAttempt::SHOPEE,
            AffiliateSyncAttempt::STATE_SUCCESS,
            $syncState,
        );

        $this->info('Shopee/AddLiveTag sync applied + wallet credit pass completed.');

        return true;
    }

    // ------------------------------------------------------------------
    //  Attempt markers (App\Support\AffiliateSyncAttempt)
    // ------------------------------------------------------------------

    /**
     * Lock-timeout = the run never touched any platform. Record `skipped`
     * for the platforms that WERE scheduled this run so the admin monitor can
     * explain the stale "Đơn cập nhật gần nhất" instead of showing silence.
     *
     * @param  string  $reason  short safe code (`lock_timeout`), no secrets
     */
    private function recordSkippedAttempts(bool $shopeeOnly, string $reason): void
    {
        $platforms = $shopeeOnly
            ? [AffiliateSyncAttempt::SHOPEE]
            : [AffiliateSyncAttempt::TIKTOK, AffiliateSyncAttempt::LAZADA, AffiliateSyncAttempt::SHOPEE];

        foreach ($platforms as $platform) {
            AffiliateSyncAttempt::record(
                $platform,
                AffiliateSyncAttempt::STATE_SKIPPED,
                $reason,
            );
        }
    }

    // ------------------------------------------------------------------
    //  Output helpers
    // ------------------------------------------------------------------

    /** Never let the AddLiveTag API key reach console / logs. */
    private function safeMessage(\Throwable $e): string
    {
        $msg = $e->getMessage();
        $key = trim((string) config('services.addlivetag.api_key', ''));

        if ($key !== '' && str_contains($msg, $key)) {
            $msg = str_replace($key, '****', $msg);
        }

        return preg_replace('/([?&]key=)[^&\s]+/i', '$1****', $msg) ?? $msg;
    }

    private function box(string $content): void
    {
        $this->newLine();
        $this->line('========================================');
        foreach (explode("\n", $content) as $line) {
            $this->line($line);
        }
        $this->line('========================================');
        $this->newLine();
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $rows
     */
    private function resultSummary(string $platform, array $rows): void
    {
        $this->table(['Tiêu chí', 'Giá trị'], $rows);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function logResult(string $message, array $payload): void
    {
        Log::info($message, array_merge(['finished_at' => now()->format('Y-m-d H:i:s')], $payload));
    }
}
