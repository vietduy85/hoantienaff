<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\Category;
use App\Services\CreditCard\CategoryKeywordService;
use App\Services\CreditCard\CategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Cấu hình từ khóa → danh mục (gợi ý cho AI khi đọc ảnh/giọng nói).
 *
 * Mọi thao tác chỉ chạm dữ liệu của `auth()->id()` — không nhận user id từ request.
 * Mỗi thao tác trả lại toàn bộ trạng thái mới để giao diện vẽ lại từ một nguồn.
 */
class CategoryKeywordController extends Controller
{
    public function __construct(
        private readonly CategoryKeywordService $keywords,
        private readonly CategoryService $categories,
    ) {}

    public function page(Request $request): View
    {
        $userId = (int) $request->user()->id;

        return view('credit-card.category-keywords', [
            'state' => $this->keywords->state($userId),
            'categoryOptions' => $this->categories->selectableFor($userId)
                ->map(fn (Category $c): array => ['id' => (int) $c->id, 'name' => (string) $c->name])
                ->values()->all(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->state($request);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'keyword' => ['required', 'string', 'max:100'],
            'category_id' => ['required', 'integer'],
        ], [
            'keyword.required' => 'Vui lòng nhập từ khóa.',
            'category_id.required' => 'Vui lòng chọn danh mục.',
        ]);

        try {
            $this->keywords->save((int) $request->user()->id, $data['keyword'], (int) $data['category_id']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->state($request);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['keyword' => ['required', 'string', 'max:100']]);

        $this->keywords->remove((int) $request->user()->id, $data['keyword']);

        return $this->state($request);
    }

    public function restore(Request $request): JsonResponse
    {
        $data = $request->validate(['keyword' => ['required', 'string', 'max:100']]);

        $this->keywords->restore((int) $request->user()->id, $data['keyword']);

        return $this->state($request);
    }

    public function reset(Request $request): JsonResponse
    {
        $this->keywords->reset((int) $request->user()->id);

        return $this->state($request);
    }

    private function state(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->keywords->state((int) $request->user()->id)]);
    }
}
