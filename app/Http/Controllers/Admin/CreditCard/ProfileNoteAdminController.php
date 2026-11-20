<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\CardProductSpecsEditor;
use App\Services\CreditCard\ProfileGapService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Quản trị "Lưu ý hồ sơ": mỗi mẫu thẻ hệ thống một mục — thông tin còn thiếu (tự kiểm tra
 * + câu trong ghi chú hồ sơ) và ô ghi chú `profile_todo` admin tự sửa.
 * Xem: `credit-cards.view`; sửa ghi chú: `credit-cards.manage` (khai báo ở routes).
 */
class ProfileNoteAdminController extends Controller
{
    public function index(Request $request, ProfileGapService $gaps, CardProductSpecsEditor $editor): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'all' => ['nullable', 'boolean'],
        ]);

        $search = trim((string) ($validated['q'] ?? ''));
        $showAll = (bool) ($validated['all'] ?? false);
        $rows = collect($gaps->rows());

        $summary = [
            'templates' => $rows->count(),
            'missing' => $rows->filter(fn (array $r): bool => $this->hasMissing($r))->count(),
            'todos' => $rows->filter(fn (array $r): bool => trim((string) $r['todo']) !== '')->count(),
        ];

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = $rows->filter(fn (array $r): bool => str_contains(mb_strtolower(
                $r['template']->name.' '.($r['template']->applicableBank?->short_name ?? '').' '.($r['template']->applicableBank?->name ?? '').' '.$r['template']->slug
            ), $needle));
        }

        if (! $showAll) {
            $rows = $rows->filter(fn (array $r): bool => $this->hasMissing($r));
        }

        $rows = $rows->values();

        return view('admin.credit-card-profile-notes.index', [
            'rows' => $rows,
            'targets' => $editor->targets($rows->pluck('template')),
            'summary' => $summary,
            'search' => $search,
            'showAll' => $showAll,
            'canManage' => $request->user()->can('credit-cards.manage'),
        ]);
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
            ->to(route('admin.credit-card.profile-notes.index', array_filter([
                'q' => $request->input('q') ?: null,
                'all' => $request->boolean('all') ? 1 : null,
            ])).'#template-'.$template->id)
            ->with('status', 'Đã lưu lưu ý hồ sơ "'.$template->name.'".');
    }

    /**
     * Lưu thông số thẻ (phí, phí ngoại tệ, phòng chờ, khuyến mãi, mở online/sang ngang, tình
     * trạng phát hành, nguồn) — xem {@see CardProductSpecsEditor} về nơi ghi.
     */
    public function updateSpecs(Request $request, PolicyTemplate $template, CardProductSpecsEditor $editor): RedirectResponse
    {
        abort_unless($template->isSystemScope(), 404);

        $validated = $request->validate(CardProductSpecsEditor::rules(), [
            'info_source_url.url' => 'Link nguồn phải là địa chỉ http(s) hợp lệ.',
            'info_checked_at.before_or_equal' => 'Ngày tra không được ở tương lai.',
            'foreign_fee_percent.max' => 'Phí ngoại tệ tối đa 100%.',
        ]);

        $mode = $editor->save($template, $validated);
        abort_if($mode === CardProductSpecsEditor::MODE_NONE, 422, 'Mẫu thẻ chưa có hồ sơ MCC.');

        return redirect()
            ->to(route('admin.credit-card.profile-notes.index', array_filter([
                'q' => $request->input('q') ?: null,
                'all' => $request->boolean('all') ? 1 : null,
            ])).'#template-'.$template->id)
            ->with('status', 'Đã lưu thông số thẻ "'.$template->name.'"'.($mode === CardProductSpecsEditor::MODE_TIER ? ' (ô riêng của hạng thẻ).' : '.'));
    }

    /** @param array{gaps: array<int, string>, hints: array<int, string>, todo: string|null} $row */
    private function hasMissing(array $row): bool
    {
        return $row['gaps'] !== [] || $row['hints'] !== [] || trim((string) $row['todo']) !== '';
    }
}
