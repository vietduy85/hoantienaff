<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\RcgvPage;
use App\Services\CreditCard\MccMerchantService;
use App\Services\CreditCard\Rcgv\RcgvReportService;
use App\Services\CreditCard\Rcgv\RcgvRunControl;
use App\Services\CreditCard\Rcgv\RcgvSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * "Quản trị → Đồng bộ dữ liệu RCGV": quét thủ công rcgv.vn vào bảng staging, xem đối
 * chiếu, rồi áp MCC (chỉ thêm/bổ sung). Dữ liệu thẻ chỉ để tham khảo, không tự áp.
 */
class RcgvSyncController extends Controller
{
    public function index(Request $request): View
    {
        $kind = in_array($request->query('kind'), [RcgvPage::KIND_CARD, RcgvPage::KIND_MCC], true)
            ? $request->query('kind') : RcgvPage::KIND_MCC;
        $status = (string) $request->query('status', '');
        $q = trim((string) $request->query('q', ''));

        $pages = RcgvPage::query()
            ->where('kind', $kind)
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('title', 'like', '%'.$q.'%')
                ->orWhere('mcc', 'like', $q.'%')))
            ->orderByRaw("CASE status WHEN 'changed' THEN 0 WHEN 'new' THEN 1 WHEN 'error' THEN 2 WHEN 'pending' THEN 3 WHEN 'unchanged' THEN 4 WHEN 'applied' THEN 5 ELSE 6 END")
            ->orderBy('id')
            ->paginate(40)
            ->withQueryString();

        // Với MCC: nạp sẵn bản ghi hiện có để hiện cột đối chiếu (tránh N+1).
        $existing = $kind === RcgvPage::KIND_MCC
            ? MccCode::query()->whereIn('mcc', $pages->pluck('mcc')->filter())->get()->keyBy('mcc')
            : collect();

        $counts = RcgvPage::query()
            ->selectRaw('kind, status, COUNT(*) AS total')
            ->groupBy('kind', 'status')->get()
            ->groupBy('kind')
            ->map(fn ($rows) => $rows->pluck('total', 'status'));

        return view('admin.rcgv-sync.index', [
            'run' => app(RcgvRunControl::class)->state(),
            'pages' => $pages,
            'existing' => $existing,
            'counts' => $counts,
            'filters' => ['kind' => $kind, 'status' => $status, 'q' => $q],
        ]);
    }

    /** Khởi chạy quét nền (lấy sitemap → MCC trước → bài thẻ); xong sẽ báo admin qua Web Push. */
    public function start(RcgvRunControl $control): RedirectResponse
    {
        try {
            $control->start();
        } catch (Throwable $e) {
            return back()->withErrors(['rcgv' => $e->getMessage()]);
        }

        return back()->with('status', 'Đã chạy nền: quét MCC trước rồi tới bài thẻ. Bạn có thể đóng trang, hệ thống sẽ báo khi xong.');
    }

    public function stop(RcgvRunControl $control): RedirectResponse
    {
        $control->requestStop();

        return back()->with('status', 'Đã yêu cầu dừng; sẽ dừng sau lô trang hiện tại.');
    }

    /** Trạng thái cho giao diện tự làm mới. */
    public function status(RcgvRunControl $control): JsonResponse
    {
        return response()->json($control->state() + [
            'pending_mcc' => RcgvPage::query()->where('kind', RcgvPage::KIND_MCC)->where('status', RcgvPage::STATUS_PENDING)->count(),
            'pending_card' => RcgvPage::query()->where('kind', RcgvPage::KIND_CARD)->where('status', RcgvPage::STATUS_PENDING)->count(),
        ]);
    }

    public function rescan(RcgvSyncService $service, RcgvRunControl $control): RedirectResponse
    {
        if ($control->isRunning()) {
            return back()->withErrors(['rcgv' => 'Đang quét nền, hãy đợi xong hoặc dừng trước khi quét lại.']);
        }

        $n = $service->queueRescan();

        return back()->with('status', "Đã đưa {$n} trang vào hàng đợi quét lại. Bấm \"Chạy nền\" để quét.");
    }

    public function applyMcc(Request $request, RcgvSyncService $service): RedirectResponse
    {
        $ids = array_filter(array_map('intval', (array) $request->input('ids', [])));
        if ($ids === []) {
            return back()->withErrors(['rcgv' => 'Chưa chọn trang MCC nào.']);
        }

        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $pages = RcgvPage::query()->whereIn('id', $ids)->where('kind', RcgvPage::KIND_MCC)
            ->whereIn('status', [RcgvPage::STATUS_NEW, RcgvPage::STATUS_CHANGED, RcgvPage::STATUS_UNCHANGED])
            ->get();

        foreach ($pages as $page) {
            $stats[$service->applyMcc($page)]++;
        }

        return back()->with('status', "Đã áp MCC: thêm mới {$stats['created']}, bổ sung {$stats['updated']}, không đổi {$stats['unchanged']}.");
    }

    /** Nạp merchant từ các trang MCC đã quét vào bảng merchant ↔ MCC (chỉ thêm). */
    public function syncMerchants(MccMerchantService $merchants, RcgvSyncService $sync): RedirectResponse
    {
        // Đọc lại mục hỏi đáp thương hiệu (1 request); lỗi mạng thì vẫn nạp từ dữ liệu đã có.
        $faqNote = '';
        try {
            $faqNote = ' Hỏi đáp thương hiệu: '.$sync->fetchMerchantFaq().' câu.';
        } catch (Throwable $e) {
            $faqNote = ' (Không đọc được trang Check MCC: '.mb_substr($e->getMessage(), 0, 80).')';
        }

        $s = $merchants->syncFromRcgv();

        $pending = $s['pending'] > 0
            ? " ⚠️ {$s['pending']} thay đổi liên quan tới cặp admin thêm/sửa đang CHỜ DUYỆT ở trang Merchant ↔ MCC."
            : '';

        return back()->with('status', "Bảng merchant ↔ MCC: thêm {$s['created']}, bổ sung ghi chú {$s['noted']}, cập nhật {$s['updated']}, giữ nguyên {$s['skipped_admin']} dòng admin đã sửa/xoá.".$pending.$faqNote);
    }

    public function report(RcgvReportService $report): View
    {
        return view('admin.rcgv-sync.report', ['report' => $report->build()]);
    }

    public function ignore(Request $request): RedirectResponse
    {
        $ids = array_filter(array_map('intval', (array) $request->input('ids', [])));
        $n = RcgvPage::query()->whereIn('id', $ids)
            ->where('status', '!=', RcgvPage::STATUS_APPLIED)
            ->update(['status' => RcgvPage::STATUS_IGNORED]);

        return back()->with('status', "Đã bỏ qua {$n} trang.");
    }
}
