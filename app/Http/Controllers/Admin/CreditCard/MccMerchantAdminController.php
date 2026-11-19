<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreditCard\SaveMccMerchantRequest;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\MccMerchant;
use App\Services\CreditCard\MccMerchantService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Quản trị → Merchant ↔ MCC": xem/sửa bảng cửa hàng ↔ MCC kèm ghi chú (trường hợp nào ra mã đó).
 * Sửa/thêm ⇒ đánh dấu `edited_by_admin` để đồng bộ RCGV không ghi đè. Xoá là xoá mềm
 * (đồng bộ RCGV không thêm lại), có khôi phục.
 */
class MccMerchantAdminController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $source = (string) $request->query('source', '');
        $view = in_array($request->query('view'), ['trashed', 'pending'], true) ? $request->query('view') : 'active';
        // Bấm tiêu đề cột để sắp xếp: name | mcc, bấm lại để đảo chiều.
        $sort = $request->query('sort') === 'mcc' ? 'mcc' : 'name';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $perPage = in_array((int) $request->query('per_page'), [20, 50, 100], true) ? (int) $request->query('per_page') : 20;

        $rows = MccMerchant::query()
            ->when($view === 'trashed', fn (Builder $b) => $b->onlyTrashed())
            ->when($view === 'pending', fn (Builder $b) => $b->where(fn ($w) => $w->whereNotNull('pending_note')
                ->orWhere('review_status', MccMerchant::REVIEW_PENDING_NEW)))
            ->when($q !== '', function (Builder $b) use ($q) {
                // Gõ 4 chữ số ⇒ lọc theo MCC (tra ngược); còn lại tìm theo tên, bỏ dấu.
                ctype_digit($q) && strlen($q) === 4
                    ? $b->where('mcc', $q)
                    : $b->where('name_key', 'like', '%'.MccMerchantService::key($q).'%');
            })
            ->when($source === 'note', fn (Builder $b) => $b->whereNotNull('note')->where('note', '!=', ''))
            ->when($source === 'no-note', fn (Builder $b) => $b->where(fn ($w) => $w->whereNull('note')->orWhere('note', '')))
            ->when(in_array($source, [MccMerchant::SOURCE_ADMIN, MccMerchant::SOURCE_RCGV_FAQ, MccMerchant::SOURCE_RCGV_PAGE], true),
                fn (Builder $b) => $b->where('source', $source))
            ->when($sort === 'mcc', fn (Builder $b) => $b->orderBy('mcc', $dir)->orderBy('name_key'))
            ->when($sort === 'name', fn (Builder $b) => $b->orderBy('name_key', $dir)->orderBy('mcc'))
            ->paginate($perPage)
            ->withQueryString();

        // "Mới 7 ngày": số thật (cặp tạo trong 7 ngày; cửa hàng lần đầu xuất hiện trong 7 ngày).
        $since = now()->subDays(7);
        $newMerchants = MccMerchant::query()->where('created_at', '>=', $since)
            ->whereNotIn('name_key', MccMerchant::withTrashed()->where('created_at', '<', $since)->select('name_key'))
            ->distinct()->count('name_key');

        return view('admin.mcc-merchants.index', [
            'rows' => $rows,
            'descriptions' => MccCode::query()->whereIn('mcc', $rows->pluck('mcc')->unique())->pluck('description_vi', 'mcc'),
            'filters' => ['q' => $q, 'source' => $source, 'view' => $view, 'sort' => $sort, 'dir' => $dir, 'per_page' => $perPage],
            'stats' => [
                'new_pairs' => MccMerchant::query()->where('created_at', '>=', $since)->count(),
                'new_merchants' => $newMerchants,
                'active' => MccMerchant::query()->count(),
                'pending' => app(MccMerchantService::class)->pendingCount(),
                'total' => MccMerchant::query()->count(),
                'merchants' => MccMerchant::query()->distinct()->count('name_key'),
                'with_note' => MccMerchant::query()->whereNotNull('note')->where('note', '!=', '')->count(),
                'trashed' => MccMerchant::onlyTrashed()->count(),
            ],
        ]);
    }

    public function store(SaveMccMerchantRequest $request): RedirectResponse
    {
        $row = MccMerchant::create($request->payload() + [
            'source' => MccMerchant::SOURCE_ADMIN,
            'edited_by_admin' => true,
        ]);

        return back()->with('status', "Đã thêm {$row->name} – {$row->mcc}.");
    }

    /**
     * Lưu một cặp. Gọi từ bảng bằng fetch (Accept: application/json) ⇒ trả JSON để cập nhật
     * đúng dòng đó, không tải lại trang; lỗi kiểm tra trả 422 JSON (FormRequest tự xử lý).
     */
    public function update(SaveMccMerchantRequest $request, MccMerchant $mccMerchant): RedirectResponse|JsonResponse
    {
        $mccMerchant->update($request->payload() + ['edited_by_admin' => true]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "Đã lưu {$mccMerchant->name} – {$mccMerchant->mcc}.",
                'row' => [
                    'id' => $mccMerchant->id,
                    'name' => $mccMerchant->name,
                    'mcc' => $mccMerchant->mcc,
                    'note' => $mccMerchant->note,
                    'description' => MccCode::query()->where('mcc', $mccMerchant->mcc)->value('description_vi'),
                    'edited_by_admin' => true,
                ],
            ]);
        }

        return back()->with('status', "Đã lưu {$mccMerchant->name} – {$mccMerchant->mcc}.");
    }

    public function destroy(MccMerchant $mccMerchant): RedirectResponse
    {
        $mccMerchant->update(['edited_by_admin' => true]);
        $mccMerchant->delete();

        return back()->with('status', "Đã xoá {$mccMerchant->name} – {$mccMerchant->mcc} (đồng bộ RCGV sẽ không thêm lại; có thể khôi phục).");
    }

    /** Duyệt / bỏ qua đề xuất từ RCGV (ghi chú mới, hoặc mã mới cho cửa hàng admin quản lý). */
    public function review(Request $request, MccMerchant $mccMerchant, MccMerchantService $service): RedirectResponse
    {
        $action = $request->validate(['action' => ['required', 'in:approve,reject']])['action'];
        $label = "{$mccMerchant->name} – {$mccMerchant->mcc}";

        $action === 'approve' ? $service->approve($mccMerchant) : $service->reject($mccMerchant);

        return back()->with('status', ($action === 'approve' ? 'Đã duyệt đề xuất RCGV cho ' : 'Đã bỏ qua đề xuất RCGV cho ').$label.'.');
    }

    public function restore(int $id): RedirectResponse
    {
        $row = MccMerchant::onlyTrashed()->findOrFail($id);
        $row->restore();

        return back()->with('status', "Đã khôi phục {$row->name} – {$row->mcc}.");
    }
}
