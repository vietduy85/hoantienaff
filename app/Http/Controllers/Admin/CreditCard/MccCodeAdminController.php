<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreditCard\SaveMccCodeRequest;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Quản trị → Mã MCC & danh mục": bảng mã MCC tham chiếu + danh mục mặc định của
 * từng mã (dùng cho "Gợi ý thẻ theo MCC"). KHÁC "Quản lý MCC" (hồ sơ MCC theo chính
 * sách). Không có xoá: mã đang được hồ sơ MCC / mapping tham chiếu.
 */
class MccCodeAdminController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $category = (string) $request->query('category', '');

        $codes = MccCode::query()
            ->with('defaultCategory:id,name')
            ->when($q !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->where('mcc', 'like', $q.'%')
                ->orWhere('description_vi', 'like', '%'.$q.'%')
                ->orWhere('description_en', 'like', '%'.$q.'%')
                ->orWhere('keywords', 'like', '%'.$q.'%')))
            ->when($category === 'none', fn (Builder $query) => $query->whereNull('default_category_id'))
            ->when(ctype_digit($category), fn (Builder $query) => $query->where('default_category_id', (int) $category))
            ->orderBy('mcc')
            ->paginate(50)
            ->withQueryString();

        return view('admin.mcc-codes.index', [
            'codes' => $codes,
            'categories' => Category::query()
                ->where('scope', Category::SCOPE_SYSTEM)
                ->orderBy('sort_order')
                ->get(['id', 'name']),
            'filters' => ['q' => $q, 'category' => $category],
            'stats' => [
                'total' => MccCode::query()->count(),
                'unmapped' => MccCode::query()->whereNull('default_category_id')->count(),
            ],
        ]);
    }

    public function store(SaveMccCodeRequest $request): RedirectResponse
    {
        $code = MccCode::create($request->validated() + [
            'source' => 'admin',
            'verification_status' => MccCode::STATUS_UNVERIFIED,
        ]);

        return back()->with('status', "Đã thêm MCC {$code->mcc}.");
    }

    public function update(SaveMccCodeRequest $request, MccCode $mccCode): RedirectResponse
    {
        $mccCode->update($request->validated());

        return back()->with('status', "Đã lưu MCC {$mccCode->mcc}.");
    }
}
