<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\CardProductSpecsEditor;
use App\Support\ViDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Lưu ý hồ sơ" — trang danh sách đã gộp vào "Hồ sơ thẻ" (CardProfileAdminController, 22/11/2026).
 * Còn giữ 2 thao tác ghi dùng chung từ tab Tổng quan: lưu ô `profile_todo` và lưu thông số thẻ.
 * Sửa: `credit-cards.manage` (khai báo ở routes).
 */
class ProfileNoteAdminController extends Controller
{
    /** Trang cũ đã gộp vào "Hồ sơ thẻ" (22/11/2026) — giữ đường dẫn, chuyển hướng. */
    public function index(Request $request): RedirectResponse
    {
        return redirect()->route('admin.credit-card.profiles.index', array_filter([
            'q' => trim((string) $request->query('q', '')) ?: null,
        ]));
    }

    public function update(Request $request, PolicyTemplate $template): RedirectResponse
    {
        abort_unless($template->isSystemScope(), 404);

        $validated = $request->validate([
            'profile_todo' => ['nullable', 'string', 'max:5000'],
        ]);

        $todo = trim(str_replace("\r\n", "\n", (string) ($validated['profile_todo'] ?? '')));
        $template->forceFill(['profile_todo' => $todo === '' ? null : $todo])->save();

        return redirect()
            ->route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'overview'])
            ->with('status', 'Đã lưu lưu ý hồ sơ "'.$template->name.'".');
    }

    /**
     * Lưu thông số thẻ (phí, phí ngoại tệ, phòng chờ, khuyến mãi, mở online/sang ngang, tình
     * trạng phát hành, nguồn) — xem {@see CardProductSpecsEditor} về nơi ghi.
     */
    public function updateSpecs(Request $request, PolicyTemplate $template, CardProductSpecsEditor $editor): RedirectResponse
    {
        abort_unless($template->isSystemScope(), 404);

        ViDateInput::normalize($request, ['welcome_offer_until', 'info_checked_at']);
        $validated = $request->validate(CardProductSpecsEditor::rules(), [
            'info_source_url.url' => 'Link nguồn phải là địa chỉ http(s) hợp lệ.',
            'info_checked_at.before_or_equal' => 'Ngày tra không được ở tương lai.',
            'info_checked_at.date' => 'Ngày tra cứu phải theo dạng dd/mm/yyyy.',
            'welcome_offer_until.date' => 'Ngày hết hạn khuyến mãi phải theo dạng dd/mm/yyyy.',
            'foreign_fee_percent.max' => 'Phí ngoại tệ tối đa 100%.',
        ]);

        $mode = $editor->save($template, $validated);
        abort_if($mode === CardProductSpecsEditor::MODE_NONE, 422, 'Mẫu thẻ chưa có hồ sơ MCC.');

        return redirect()
            ->route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'overview'])
            ->with('status', 'Đã lưu thông số thẻ "'.$template->name.'"'.($mode === CardProductSpecsEditor::MODE_TIER ? ' (ô riêng của hạng thẻ).' : '.'));
    }
}
