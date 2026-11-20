<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\CardPolicyTemplateMatch;
use App\Services\CreditCard\PolicyMccCategoryMapPresenter;
use App\Services\CreditCard\UserCardService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Khối "Ánh xạ MCC → danh mục" trong trang chính sách hoàn tiền — CHỈ ĐỌC.
 * Sửa đi qua route admin (`credit-cards.manage`); `can_manage` chỉ để UI hiện nút sửa.
 */
class MccCategoryMapController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly UserCardService $cards,
        private readonly CardPolicyTemplateMatch $templateMatch,
        private readonly PolicyMccCategoryMapPresenter $presenter,
    ) {}

    /** Ánh xạ theo chính sách đang áp dụng của thẻ (thẻ của chính user). */
    public function forCard(Request $request, string $userCard): JsonResponse
    {
        $card = $this->cards->findOwned((int) $userCard, (int) $request->user()->id);

        $this->authorize('view', $card);

        // Thẻ không được áp (đã chỉnh mà chưa được bật riêng, hoặc bị tắt) vẫn xem được bảng của
        // mẫu để tham khảo, kèm cờ `applies = false`: hệ thống KHÔNG tự đổi danh mục theo MCC.
        $match = $this->templateMatch->classify($card);
        $template = in_array($match['status'], [CardPolicyTemplateMatch::DEFAULT, CardPolicyTemplateMatch::CUSTOMIZED], true)
            ? PolicyTemplate::query()->find($match['template_id'])
            : null;

        return response()->json([
            'data' => $template === null ? null : $this->presenter->present($template, $this->canManage($request))
                // Cùng hàm quyết định với lúc lưu giao dịch (tính cả quyết định riêng của thẻ).
                + ['applies' => $this->templateMatch->mappingTemplateIdFor($card) !== null],
        ]);
    }

    /** Ánh xạ của một mẫu chính sách HỆ THỐNG (mẫu của user khác ⇒ 404). */
    public function forTemplate(Request $request, string $template): JsonResponse
    {
        $model = PolicyTemplate::query()->system()->findOrFail((int) $template);

        return response()->json(['data' => $this->presenter->present($model, $this->canManage($request))]);
    }

    private function canManage(Request $request): bool
    {
        return (bool) $request->user()?->can('credit-cards.manage');
    }
}
