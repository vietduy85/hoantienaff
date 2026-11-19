<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\MccMerchant;
use App\Models\CreditCard\RcgvPage;
use App\Services\CreditCard\Rcgv\RcgvMerchantFaqParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bảng merchant ↔ MCC: nạp từ RCGV (trang MCC + hỏi đáp thương hiệu), admin chỉnh sửa,
 * user tra hai chiều (tên ⇒ các MCC kèm ghi chú; MCC ⇒ các cửa hàng kèm ghi chú).
 */
class MccMerchantService
{
    /** Khoá so khớp: bỏ dấu, chữ thường, chỉ giữ chữ + số ("Grab Food" = "GrabFood"). */
    public static function key(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($name)));
    }

    /**
     * Nạp/cập nhật từ dữ liệu RCGV đã quét. Idempotent:
     *  - dòng admin đã xoá ⇒ không thêm lại;
     *  - dòng admin thêm/sửa ⇒ KHÔNG ghi đè; RCGV đổi ghi chú ⇒ đề xuất chờ duyệt;
     *  - mã mới cho cửa hàng admin đang quản lý ⇒ thêm ở trạng thái chờ duyệt (ẩn với user);
     *  - dòng RCGV thường ⇒ cập nhật ghi chú theo RCGV.
     *
     * @return array{created: int, noted: int, updated: int, pending: int, skipped_admin: int, pages: int, faq: int}
     */
    public function syncFromRcgv(): array
    {
        $stats = ['created' => 0, 'noted' => 0, 'updated' => 0, 'pending' => 0, 'skipped_admin' => 0, 'pages' => 0, 'faq' => 0];

        return DB::connection('creditcard')->transaction(function () use (&$stats) {
            $this->normalizeKeys();

            // 1) Hỏi đáp thương hiệu (có ghi chú theo trường hợp) — ưu tiên trước.
            $faq = RcgvPage::query()->where('kind', RcgvPage::KIND_MCC_FAQ)->whereNotNull('parsed')->first();
            if ($faq !== null) {
                foreach (RcgvMerchantFaqParser::mappings((array) ($faq->parsed['entries'] ?? [])) as $row) {
                    $stats['faq']++;
                    $this->upsert($row['name'], $row['mcc'], $row['note'], MccMerchant::SOURCE_RCGV_FAQ, $faq->url, $stats);
                }
            }

            // 2) Danh sách merchant trên từng trang MCC.
            $pages = RcgvPage::query()
                ->where('kind', RcgvPage::KIND_MCC)
                ->whereIn('status', [RcgvPage::STATUS_NEW, RcgvPage::STATUS_CHANGED, RcgvPage::STATUS_UNCHANGED, RcgvPage::STATUS_APPLIED])
                ->whereNotNull('mcc')
                ->get();

            foreach ($pages as $page) {
                $names = (array) ($page->parsed['merchants'] ?? []);
                if ($names === []) {
                    continue;
                }
                $stats['pages']++;
                foreach ($names as $name) {
                    $this->upsert((string) $name, (string) $page->mcc, null, MccMerchant::SOURCE_RCGV_PAGE, $page->url, $stats);
                }
            }

            return $stats;
        });
    }

    /**
     * Một cặp RCGV đưa về. Dòng admin thêm/sửa KHÔNG bao giờ bị ghi đè: thay đổi liên quan
     * thành đề xuất chờ duyệt (`pending_note` / `review_status = pending_new`).
     *
     * @param  array<string, int>  $stats
     */
    private function upsert(string $name, string $mcc, ?string $note, string $source, ?string $url, array &$stats): void
    {
        $name = mb_substr(trim($name), 0, 150);
        $key = self::key($name);
        if (mb_strlen($key) < 2 || ! preg_match('/^\d{4}$/', $mcc)) {
            return;
        }

        $row = MccMerchant::withTrashed()->where('name_key', $key)->where('mcc', $mcc)->first();

        if ($row === null) {
            // Cửa hàng đang do admin quản lý (có dòng admin thêm/sửa) ⇒ mã mới phải chờ duyệt, ẩn với user.
            $managed = MccMerchant::query()->where('name_key', $key)->where('edited_by_admin', true)->exists();
            MccMerchant::create([
                'name' => $name, 'name_key' => $key, 'mcc' => $mcc, 'note' => $note, 'rcgv_note' => $note,
                'source' => $source, 'source_url' => $url,
                'review_status' => $managed ? MccMerchant::REVIEW_PENDING_NEW : null,
                'pending_at' => $managed ? now() : null,
            ]);
            $stats[$managed ? 'pending' : 'created']++;

            return;
        }

        // Đang chờ duyệt thêm mới: chỉ cập nhật nội dung đề xuất.
        if ($row->review_status === MccMerchant::REVIEW_PENDING_NEW) {
            if ($note !== null && $note !== $row->rcgv_note) {
                $row->update(['note' => $note, 'rcgv_note' => $note, 'pending_at' => now()]);
            }

            return;
        }

        // Admin đã xoá ⇒ tôn trọng, không thêm lại.
        if ($row->trashed()) {
            $stats['skipped_admin']++;

            return;
        }

        // Dòng admin thêm/sửa: RCGV có ghi chú KHÁC lần trước ⇒ đề xuất chờ duyệt, không ghi đè.
        if ($row->edited_by_admin) {
            $isNew = $note !== null && trim($note) !== ''
                && $note !== $row->rcgv_note && $note !== $row->note && $note !== $row->pending_note;
            if ($isNew) {
                $row->update(['pending_note' => $note, 'pending_at' => now()]);
                $stats['pending']++;
            } else {
                $stats['skipped_admin']++;
            }

            return;
        }

        // Dòng RCGV thường: cập nhật theo RCGV.
        if ($note !== null && $note !== $row->note) {
            $hadNote = trim((string) $row->note) !== '';
            $row->update(['note' => $note, 'rcgv_note' => $note, 'source' => $source, 'source_url' => $url]);
            $stats[$hadNote ? 'updated' : 'noted']++;
        }
    }

    /** Admin duyệt đề xuất RCGV của một dòng. */
    public function approve(MccMerchant $row): void
    {
        if ($row->review_status === MccMerchant::REVIEW_PENDING_NEW) {
            // Đã duyệt ⇒ dòng này cũng thuộc quyền admin (đồng bộ sau chỉ đề xuất).
            $row->update(['review_status' => null, 'pending_at' => null, 'edited_by_admin' => true]);

            return;
        }
        if ($row->pending_note !== null) {
            $row->update(['note' => $row->pending_note, 'rcgv_note' => $row->pending_note, 'pending_note' => null, 'pending_at' => null]);
        }
    }

    /** Admin bỏ qua đề xuất: không đề xuất lại đúng nội dung đó. */
    public function reject(MccMerchant $row): void
    {
        if ($row->review_status === MccMerchant::REVIEW_PENDING_NEW) {
            $row->update(['review_status' => null, 'pending_at' => null, 'edited_by_admin' => true]);
            $row->delete();

            return;
        }
        if ($row->pending_note !== null) {
            $row->update(['rcgv_note' => $row->pending_note, 'pending_note' => null, 'pending_at' => null]);
        }
    }

    public function pendingCount(): int
    {
        return MccMerchant::query()
            ->where(fn ($q) => $q->whereNotNull('pending_note')->orWhere('review_status', MccMerchant::REVIEW_PENDING_NEW))
            ->count();
    }

    /** Chuẩn hoá khoá cũ (bản đầu lưu khoá có khoảng trắng); trùng sau chuẩn hoá ⇒ giữ dòng cũ nhất. */
    private function normalizeKeys(): void
    {
        foreach (MccMerchant::withTrashed()->orderBy('id')->get() as $row) {
            $key = self::key($row->name);
            if ($row->name_key === $key) {
                continue;
            }
            $dupe = MccMerchant::withTrashed()->where('name_key', $key)->where('mcc', $row->mcc)->where('id', '!=', $row->id)->exists();
            if ($dupe && ! $row->edited_by_admin) {
                $row->forceDelete();
            } elseif (! $dupe) {
                $row->update(['name_key' => $key]);
            }
        }
    }

    /**
     * Tìm theo tên cửa hàng (bỏ dấu, bỏ khoảng trắng, chứa chuỗi). Gom theo tên.
     *
     * @return list<array{name: string, mccs: list<array{mcc: string, description: string|null, note: string|null}>}>
     */
    public function search(string $query, int $limit = 10): array
    {
        $key = self::key($query);
        if (mb_strlen($key) < 2) {
            return [];
        }

        $rows = MccMerchant::query()
            ->whereNull('review_status') // cặp chờ duyệt chưa hiện cho user
            ->where('name_key', 'like', '%'.$key.'%')
            ->orderByRaw('CASE WHEN name_key = ? THEN 0 WHEN name_key LIKE ? THEN 1 ELSE 2 END', [$key, $key.'%'])
            ->orderBy('name')
            ->limit(200)
            ->get(['name', 'name_key', 'mcc', 'note']);

        $descriptions = MccCode::query()->whereIn('mcc', $rows->pluck('mcc')->unique())->pluck('description_vi', 'mcc');

        return $rows->groupBy('name_key')
            ->take($limit)
            ->map(fn ($group) => [
                'name' => (string) $group->first()->name,
                'mccs' => $group->unique('mcc')->map(fn ($r) => [
                    'mcc' => (string) $r->mcc,
                    'description' => $descriptions[$r->mcc] ?? null,
                    'note' => $r->note,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /** @return list<array{name: string, note: string|null}> cửa hàng thường gặp của một MCC */
    public function forMcc(string $mcc, int $limit = 50): array
    {
        return MccMerchant::query()->where('mcc', $mcc)->whereNull('review_status')
            // Dòng có ghi chú (biết rõ trường hợp) lên trước.
            ->orderByRaw('CASE WHEN note IS NULL OR note = \'\' THEN 1 ELSE 0 END')
            ->orderBy('name')
            ->limit($limit)
            ->get(['name', 'note'])
            ->map(fn ($r) => ['name' => (string) $r->name, 'note' => $r->note])
            ->all();
    }
}
