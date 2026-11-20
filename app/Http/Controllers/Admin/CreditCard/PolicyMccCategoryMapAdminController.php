<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyMccCategoryMapPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Sửa "Ánh xạ MCC → danh mục" của mẫu chính sách hoàn tiền (chỉ `credit-cards.manage`).
 *
 * Bảng này quyết định danh mục của giao dịch khi user nhập MCC (MccCategoryResolver). Khối
 * hiển thị nằm NGAY trong trang chính sách hoàn tiền (user xem, Admin sửa) — các action dưới
 * đây trả JSON là dữ liệu khối sau khi sửa, để trang vẽ lại không cần tải lại.
 */
class PolicyMccCategoryMapAdminController extends Controller
{
    public function __construct(
        private readonly PolicyMccCategoryMapBuilder $builder,
        private readonly PolicyMccCategoryMapPresenter $presenter,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $template = PolicyTemplate::query()->system()->findOrFail($request->integer('policy_template_id'));
        $allowed = $this->presenter->categoryOptions($template)->pluck('id')->all();

        $data = $request->validate([
            'mcc' => ['required', 'regex:/^\d{4}$/'],
            'category_id' => ['required', 'integer', Rule::in($allowed)],
            'note' => ['nullable', 'string', 'max:500'],
            'is_primary' => ['sometimes', 'boolean'],
        ], [
            'mcc.required' => 'Nhập mã MCC.',
            'mcc.regex' => 'Mã MCC gồm đúng 4 chữ số.',
            'category_id.required' => 'Chọn danh mục.',
            'category_id.in' => 'Danh mục không thuộc chính sách này.',
        ]);

        DB::connection('creditcard')->transaction(function () use ($data, $request, $template): void {
            $siblings = PolicyMccCategoryMap::query()
                ->where('policy_template_id', $template->id)->where('mcc', $data['mcc']);
            $primary = $request->boolean('is_primary') || ! (clone $siblings)->where('is_primary', true)->exists();

            if ($primary) {
                (clone $siblings)->update(['is_primary' => false]);
            }

            // Dòng admin (kể cả sửa dòng sinh từ hồ sơ) ⇒ "Sinh lại từ hồ sơ" không xoá.
            PolicyMccCategoryMap::query()->updateOrCreate(
                ['policy_template_id' => $template->id, 'mcc' => $data['mcc'], 'category_id' => $data['category_id']],
                ['source' => PolicyMccCategoryMap::SOURCE_ADMIN, 'is_primary' => $primary, 'note' => $data['note'] ?? null],
            );
        });

        return $this->respond($template, 'Đã lưu ánh xạ MCC '.$data['mcc'].'.');
    }

    /**
     * Lưu nguyên danh sách MCC của MỘT danh mục (nút "Sửa" của từng danh mục): dòng không còn
     * trong danh sách ⇒ xoá, dòng mới ⇒ thêm, dòng đổi mã/ghi chú/danh mục chính ⇒ cập nhật và
     * ghi là dòng admin (để "Sinh lại từ hồ sơ" không ghi đè). Dòng không đổi giữ nguyên nguồn.
     */
    public function syncCategory(Request $request, PolicyTemplate $template, int $category): JsonResponse
    {
        abort_unless($template->isSystemScope(), 404);

        if (! $this->presenter->categoryOptions($template)->pluck('id')->contains($category)) {
            abort(422, 'Danh mục không thuộc chính sách này.');
        }

        $data = $request->validate([
            'rows' => ['present', 'array', 'max:500'],
            'rows.*.id' => ['nullable', 'integer'],
            'rows.*.mcc' => ['required', 'regex:/^\d{4}$/', 'distinct'],
            'rows.*.note' => ['nullable', 'string', 'max:500'],
            'rows.*.is_primary' => ['sometimes', 'boolean'],
        ], [
            'rows.*.mcc.required' => 'Nhập mã MCC cho mọi dòng.',
            'rows.*.mcc.regex' => 'Mã MCC gồm đúng 4 chữ số (:input).',
            'rows.*.mcc.distinct' => 'MCC :input bị nhập trùng.',
        ]);

        $saved = 0;

        DB::connection('creditcard')->transaction(function () use ($data, $template, $category, &$saved): void {
            $existing = PolicyMccCategoryMap::query()
                ->where('policy_template_id', $template->id)->where('category_id', $category)
                ->lockForUpdate()->get()->keyBy('id');
            $keepIds = collect($data['rows'])->pluck('id')->filter()->map(fn ($id): int => (int) $id);
            $touched = $existing->pluck('mcc')->all();

            // Xoá trước ⇒ đổi mã sang một mã vừa bỏ ở dòng khác không vướng khoá unique.
            PolicyMccCategoryMap::query()->whereIn('id', $existing->keys()->diff($keepIds))->delete();

            foreach ($data['rows'] as $row) {
                $mcc = (string) $row['mcc'];
                $note = isset($row['note']) && trim((string) $row['note']) !== '' ? trim((string) $row['note']) : null;
                $wantPrimary = (bool) ($row['is_primary'] ?? false);
                $touched[] = $mcc;
                $model = isset($row['id']) ? $existing->get((int) $row['id']) : null;

                if ($model !== null) {
                    if ($model->mcc !== $mcc || $model->note !== $note || $model->is_primary !== $wantPrimary) {
                        $model->fill(['mcc' => $mcc, 'note' => $note, 'is_primary' => $wantPrimary, 'source' => PolicyMccCategoryMap::SOURCE_ADMIN])->save();
                        $saved++;
                    }

                    continue;
                }

                PolicyMccCategoryMap::query()->create([
                    'policy_template_id' => $template->id, 'mcc' => $mcc, 'category_id' => $category,
                    'is_primary' => $wantPrimary, 'source' => PolicyMccCategoryMap::SOURCE_ADMIN, 'note' => $note,
                ]);
                $saved++;
            }

            $this->normalizePrimary($template->id, array_unique($touched), $category);
        });

        return $this->respond($template, 'Đã lưu danh mục: '.count($data['rows']).' MCC'.($saved > 0 ? ' ('.$saved.' dòng thay đổi).' : ', không có thay đổi.'));
    }

    /**
     * Mỗi MCC đúng MỘT danh mục chính: danh mục vừa sửa đánh dấu chính ⇒ bỏ đánh dấu ở danh
     * mục khác; không còn dòng chính nào ⇒ chọn dòng cũ nhất.
     *
     * @param  array<int, string>  $mccs
     */
    private function normalizePrimary(int $templateId, array $mccs, int $preferCategory): void
    {
        foreach ($mccs as $mcc) {
            $rows = PolicyMccCategoryMap::query()->where('policy_template_id', $templateId)->where('mcc', $mcc)->orderBy('id')->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $primary = $rows->first(fn (PolicyMccCategoryMap $r): bool => $r->is_primary && (int) $r->category_id === $preferCategory)
                ?? $rows->firstWhere('is_primary', true)
                ?? $rows->first();

            foreach ($rows as $row) {
                $should = $row->id === $primary->id;

                if ($row->is_primary !== $should) {
                    $row->forceFill(['is_primary' => $should])->save();
                }
            }
        }
    }

    public function destroy(PolicyMccCategoryMap $map): JsonResponse
    {
        $templateId = $map->policy_template_id;
        $mcc = $map->mcc;

        DB::connection('creditcard')->transaction(function () use ($map, $templateId, $mcc): void {
            $wasPrimary = $map->is_primary;
            $map->delete();

            // Còn dòng khác cùng MCC ⇒ chọn lại một dòng chính.
            if ($wasPrimary) {
                PolicyMccCategoryMap::query()->where('policy_template_id', $templateId)->where('mcc', $mcc)
                    ->orderBy('id')->first()?->update(['is_primary' => true]);
            }
        });

        return $this->respond(PolicyTemplate::query()->findOrFail($templateId), 'Đã xoá ánh xạ MCC '.$mcc.'.');
    }

    public function rebuild(PolicyTemplate $template): JsonResponse
    {
        $result = $this->builder->build($template, write: true);
        $mccs = collect($result['maps'])->pluck('mcc')->unique()->count();

        return $this->respond($template, 'Đã sinh lại từ hồ sơ MCC: '.$mccs.' mã MCC. Dòng admin thêm tay được giữ nguyên.');
    }

    private function respond(PolicyTemplate $template, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'data' => $this->presenter->present($template, true),
        ]);
    }
}
