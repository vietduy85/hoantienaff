<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\CardOpeningInfoService;
use App\Services\CreditCard\CardProductSpecsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Quản trị thông tin mở thẻ: một thông tin Sale chung (SĐT, Zalo) + link "Mở thẻ online"
 * và công tắc bật/tắt cho từng mẫu thẻ hệ thống. Xem: `credit-cards.view`; sửa:
 * `credit-cards.manage` (khai báo ở routes). Xem {@see CardOpeningInfoService}.
 */
class CardOpeningInfoAdminController extends Controller
{
    public function index(Request $request, CardOpeningInfoService $info, CardProductSpecsService $specs): View
    {
        $templates = PolicyTemplate::query()->system()
            ->with('applicableBank:id,name,short_name')
            ->orderByDesc('is_active')->orderBy('name')->orderBy('id')
            ->get();

        $specRows = $specs->forTemplates($templates->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $links = $info->links();

        $rows = $templates->map(fn (PolicyTemplate $t): array => [
            'id' => (int) $t->id,
            'name' => (string) $t->name,
            'bank' => (string) ($t->applicableBank?->short_name ?: $t->applicableBank?->name ?: ''),
            'active' => (bool) $t->is_active,
            'online_spec' => $specRows[(int) $t->id]['online_application'] ?? null,
            'url' => $links[(int) $t->id]['url'] ?? '',
            'enabled' => $links[(int) $t->id]['enabled'] ?? false,
        ])->values();

        return view('admin.credit-card-open-info.index', [
            'rows' => $rows,
            'sale' => $info->sale(),
            'visibility' => (string) config('credit_card.open_card_buttons', 'admin'),
            'canManage' => $request->user()->can('credit-cards.manage'),
        ]);
    }

    public function updateSale(Request $request, CardOpeningInfoService $info): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:'.CardOpeningInfoService::PHONE_REGEX],
            'zalo' => ['nullable', 'string', 'max:200', 'regex:'.CardOpeningInfoService::ZALO_REGEX],
        ], [
            'phone.regex' => 'Số điện thoại chỉ gồm chữ số (có thể có +, dấu cách, dấu chấm), 8–20 ký tự.',
            'zalo.regex' => 'Zalo nhập số điện thoại Zalo hoặc link dạng https://zalo.me/…',
        ]);

        $info->saveSale($validated);

        return redirect()->route('admin.credit-card.open-info.index')->with('status', 'Đã lưu thông tin Sale.');
    }

    public function updateLinks(Request $request, CardOpeningInfoService $info): RedirectResponse
    {
        $validated = $request->validate([
            'links' => ['required', 'array'],
            'links.*.url' => ['nullable', 'string', 'max:500', 'url:http,https', 'required_if:links.*.enabled,1'],
            'links.*.enabled' => ['nullable', 'in:0,1'],
        ], [
            'links.*.url.url' => 'Link mở thẻ phải là địa chỉ http(s) hợp lệ.',
            'links.*.url.required_if' => 'Bật "Mở thẻ online" thì phải nhập link.',
        ]);

        $info->saveLinks($validated['links']);

        return redirect()->route('admin.credit-card.open-info.index')->with('status', 'Đã lưu link mở thẻ online.');
    }
}
