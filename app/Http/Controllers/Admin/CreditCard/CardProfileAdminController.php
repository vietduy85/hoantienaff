<?php

namespace App\Http\Controllers\Admin\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileDocument;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyVersion;
use App\Services\CreditCard\CardProductSpecsEditor;
use App\Services\CreditCard\CardProfileAuditService;
use App\Services\CreditCard\PolicyMccProfileService;
use App\Services\CreditCard\ProfileGapService;
use App\Support\ViDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Trang quản trị "Hồ sơ thẻ" (22/11/2026) — gộp "Quản lý MCC" và "Lưu ý hồ sơ".
 *
 * Mỗi mẫu thẻ hệ thống một dòng: trạng thái (Lệch / Nguồn cũ / Còn thiếu / Đủ / Chưa có hồ sơ),
 * luật đang áp, tài liệu đang áp dụng, thẻ người dùng khớp mẫu. Chi tiết 4 tab: Tổng quan (thông số
 * + còn thiếu + lưu ý), Hoàn tiền (luật ↔ thể lệ), MCC, Tài liệu (loại, ngày ban hành, hiệu lực,
 * trạng thái, căn cứ cho phiên bản luật nào).
 *
 * Xem: `credit-cards.view`; ghi tài liệu: `credit-cards.manage` (khai báo ở routes). Sửa thông số
 * và lưu ý vẫn dùng route cũ của ProfileNoteAdminController; sửa dòng MCC dùng form Quản lý MCC.
 */
class CardProfileAdminController extends Controller
{
    private const STATUS_ORDER = ['lech' => 0, 'xem' => 1, 'cu' => 2, 'thieu' => 3, 'none' => 4, 'du' => 5];

    private const TABS = ['overview', 'cashback', 'mcc', 'docs'];

    /** Ô ngày của tài liệu — nhập dd/mm/yyyy. */
    private const DATE_FIELDS = ['issued_at', 'effective_from', 'effective_to', 'checked_at'];

    public function index(Request $request, ProfileGapService $gaps, CardProfileAuditService $audit): View
    {
        $gapRows = collect($gaps->rows())->keyBy(fn (array $r): int => (int) $r['template']->id);
        $templates = $gapRows->pluck('template');
        $audits = $audit->forTemplates($templates);

        $rows = $templates->map(fn (PolicyTemplate $t): array => $this->listRow($t, $gapRows[(int) $t->id], $audits[(int) $t->id]))
            ->sortBy(fn (array $r): string => self::STATUS_ORDER[$r['status']].'|'.mb_strtolower($r['name']))
            ->values();

        $counts = ['all' => $rows->count()] + collect(array_keys(self::STATUS_ORDER))
            ->mapWithKeys(fn (string $s): array => [$s => $rows->where('status', $s)->count()])->all();

        return view('admin.card-profiles.index', [
            'rows' => $rows,
            'counts' => $counts,
            'banks' => $rows->pluck('bank')->filter()->unique()->sort()->values(),
            'initialSearch' => trim((string) $request->query('q', '')),
            'initialStatus' => in_array($request->query('status'), array_keys(self::STATUS_ORDER), true) ? $request->query('status') : 'all',
            'initialSort' => in_array($request->query('sort'), ['need', 'oldest', 'newest', 'name'], true) ? $request->query('sort') : 'need',
        ]);
    }

    public function show(Request $request, PolicyTemplate $template, ProfileGapService $gaps, CardProfileAuditService $audit, CardProductSpecsEditor $editor): View
    {
        abort_unless($template->isSystemScope(), 404);
        $template->loadMissing('applicableBank:id,name,short_name');

        $gapRow = collect($gaps->rows())->first(fn (array $r): bool => (int) $r['template']->id === (int) $template->id);
        $data = $audit->forTemplates(collect([$template]))[(int) $template->id];
        $profile = $data['profile'];
        $profile?->load(['includedRows.codes.mccCode', 'excludedRows.codes.mccCode']);

        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'overview';

        return view('admin.card-profiles.show', [
            'template' => $template,
            'row' => $this->listRow($template, $gapRow, $data),
            'gapRow' => $gapRow,
            'audit' => $data,
            'profile' => $profile,
            'target' => $editor->targets(collect([$template]))[$template->id] ?? ['mode' => 'none', 'values' => [], 'common' => []],
            'blueprints' => PolicyVersion::query()->where('template_id', $template->id)->whereNull('user_card_id')->orderByDesc('version_no')->get(),
            'tab' => $tab,
            'canManage' => $request->user()->can('credit-cards.manage'),
        ]);
    }

    /**
     * Tải tài liệu mới kèm thông tin nguồn; tuỳ chọn thay bản đang áp dụng cùng loại và gắn làm căn
     * cứ cho phiên bản luật hiện tại.
     */
    public function storeDocument(Request $request, PolicyTemplate $template, PolicyMccProfileService $profiles): RedirectResponse
    {
        abort_unless($template->isSystemScope(), 404);
        $profile = $this->profileOf($template);
        abort_if($profile === null, 422, 'Mẫu thẻ chưa có hồ sơ MCC — tạo hồ sơ trước.');

        ViDateInput::normalize($request, self::DATE_FIELDS);
        $validated = $request->validate([
            'document' => ['required', 'file', 'mimes:pdf,xlsx,xls,png,jpg,jpeg,webp', 'max:10240'],
            'replace_active' => ['nullable', 'boolean'],
            'link_current' => ['nullable', 'boolean'],
        ] + $this->metaRules(), $this->messages());

        DB::connection('creditcard')->transaction(function () use ($validated, $request, $profile, $profiles, $template): void {
            $document = $profiles->storeDocuments($profile, [$request->file('document')], (int) $request->user()->id)[0];
            $replace = $request->boolean('replace_active');
            $status = ($validated['doc_status'] ?? null) ?: ($replace ? PolicyMccProfileDocument::STATUS_ACTIVE : null);
            $this->applyMeta($document, ['doc_status' => $status] + $validated, $replace);

            if ($request->boolean('link_current') && ($blueprint = $template->defaultBlueprint()) !== null) {
                $blueprint->forceFill(['source_document_id' => $document->id])->save();
            }
        });

        return redirect()->route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs'])
            ->with('status', 'Đã tải lên tài liệu.');
    }

    /**
     * Sửa tài liệu: tên hiển thị, thay file (tuỳ chọn), thông tin nguồn, căn cứ cho phiên bản luật.
     */
    public function updateDocument(Request $request, PolicyTemplate $template, PolicyMccProfileDocument $document, PolicyMccProfileService $profiles): RedirectResponse
    {
        $this->assertOwnDocument($template, $document);

        ViDateInput::normalize($request, self::DATE_FIELDS);
        $validated = $request->validate($this->metaRules() + [
            'original_name' => ['sometimes', 'required', 'string', 'max:255'],
            'document' => ['nullable', 'file', 'mimes:pdf,xlsx,xls,png,jpg,jpeg,webp', 'max:10240'],
            'basis_for' => ['nullable', 'integer'],
            'replace_active' => ['nullable', 'boolean'],
        ], $this->messages());

        DB::connection('creditcard')->transaction(function () use ($validated, $document, $template, $request, $profiles): void {
            $oldName = $document->original_name;
            $name = trim((string) ($validated['original_name'] ?? $oldName));
            if (($file = $request->file('document')) !== null) {
                $profiles->replaceDocumentFile($document, $file);
                // Không đổi tên trong ô ⇒ lấy tên file mới.
                $name = $name === $oldName ? $file->getClientOriginalName() : $name;
            }
            $document->forceFill(['original_name' => $name !== '' ? $name : $oldName])->save();

            $this->applyMeta($document, $validated, $request->boolean('replace_active'));

            $blueprintIds = PolicyVersion::query()->where('template_id', $template->id)->whereNull('user_card_id')->pluck('id')->map(fn ($i): int => (int) $i)->all();
            // Bỏ gắn cũ của tài liệu này trong mẫu, rồi gắn phiên bản được chọn (nếu có).
            PolicyVersion::query()->whereIn('id', $blueprintIds)->where('source_document_id', $document->id)->update(['source_document_id' => null]);
            $basis = (int) ($validated['basis_for'] ?? 0);
            if ($basis > 0 && in_array($basis, $blueprintIds, true)) {
                PolicyVersion::query()->whereKey($basis)->update(['source_document_id' => $document->id]);
            }
        });

        return redirect()->route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs'])
            ->with('status', 'Đã lưu thông tin tài liệu "'.$document->original_name.'".');
    }

    /** Xoá tài liệu (dòng + file). Phiên bản luật đang ghi căn cứ vào tài liệu sẽ được bỏ gắn. */
    public function destroyDocument(PolicyTemplate $template, PolicyMccProfileDocument $document, PolicyMccProfileService $profiles): RedirectResponse
    {
        $this->assertOwnDocument($template, $document);
        $name = $document->original_name;
        $profiles->deleteDocument($document);

        return redirect()->route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs'])
            ->with('status', 'Đã xoá tài liệu "'.$name.'".');
    }

    private function assertOwnDocument(PolicyTemplate $template, PolicyMccProfileDocument $document): void
    {
        abort_unless($template->isSystemScope(), 404);
        $profile = $this->profileOf($template);
        abort_unless($profile !== null && (int) $document->policy_mcc_profile_id === (int) $profile->id, 404);
    }

    /** @return array<string, array<int, mixed>> */
    private function metaRules(): array
    {
        return [
            'doc_type' => ['nullable', Rule::in(array_keys(PolicyMccProfileDocument::TYPES))],
            'doc_status' => ['nullable', Rule::in(array_keys(PolicyMccProfileDocument::STATUSES))],
            'issued_at' => ['nullable', 'date', 'before_or_equal:today'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'source_url' => ['nullable', 'url:http,https', 'max:500'],
            'checked_at' => ['nullable', 'date', 'before_or_equal:today'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'document.mimes' => 'Tài liệu chỉ nhận PDF, Excel hoặc ảnh chụp (PNG, JPG, WEBP).',
            'document.max' => 'Tài liệu không được vượt quá 10 MB.',
            'original_name.required' => 'Tên tài liệu không được để trống.',
            'issued_at.before_or_equal' => 'Ngày ban hành không được ở tương lai.',
            'effective_to.after_or_equal' => 'Ngày hết hiệu lực phải sau ngày bắt đầu hiệu lực.',
            'source_url.url' => 'Link gốc phải là địa chỉ http(s) hợp lệ.',
            'checked_at.before_or_equal' => 'Ngày tra không được ở tương lai.',
            'issued_at.date' => 'Ngày ban hành phải theo dạng dd/mm/yyyy.',
            'effective_from.date' => 'Ngày hiệu lực phải theo dạng dd/mm/yyyy.',
            'effective_to.date' => 'Ngày hết hiệu lực phải theo dạng dd/mm/yyyy.',
            'checked_at.date' => 'Ngày tra phải theo dạng dd/mm/yyyy.',
        ];
    }

    /**
     * Một mẫu có thể có MỘT hoặc NHIỀU tài liệu đang áp dụng. Chỉ khi quản trị tick "thay thế"
     * thì các bản đang áp dụng CÙNG LOẠI mới chuyển sang "đã thay thế".
     *
     * @param  array<string, mixed>  $data
     */
    private function applyMeta(PolicyMccProfileDocument $document, array $data, bool $replaceSameType = false): void
    {
        $fields = ['doc_type', 'doc_status', 'issued_at', 'effective_from', 'effective_to', 'source_url', 'checked_at'];
        $document->forceFill(collect($fields)->mapWithKeys(fn (string $f): array => [$f => ($data[$f] ?? null) ?: null])->all())->save();

        if ($replaceSameType && $document->doc_status === PolicyMccProfileDocument::STATUS_ACTIVE) {
            PolicyMccProfileDocument::query()
                ->where('policy_mcc_profile_id', $document->policy_mcc_profile_id)
                ->whereKeyNot($document->id)
                ->where('doc_status', PolicyMccProfileDocument::STATUS_ACTIVE)
                ->where(fn ($q) => $document->doc_type === null ? $q->whereNull('doc_type') : $q->where('doc_type', $document->doc_type))
                ->update(['doc_status' => PolicyMccProfileDocument::STATUS_SUPERSEDED]);
        }
    }

    private function profileOf(PolicyTemplate $template): ?PolicyMccProfile
    {
        return PolicyMccProfile::query()->with('templateLinks:id,policy_mcc_profile_id,policy_template_id')->get()
            ->first(fn (PolicyMccProfile $p): bool => in_array((int) $template->id, $p->allTemplateIds(), true));
    }

    /**
     * @param  array<string, mixed>  $gap
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>
     */
    private function listRow(PolicyTemplate $template, array $gap, array $audit): array
    {
        $date = fn ($d): ?string => $d?->format('d/m/Y');
        $profile = $audit['profile'];
        $gaps = array_values(array_filter($gap['gaps'], fn (string $g): bool => ! str_starts_with($g, 'Chưa có hồ sơ MCC')));
        $mismatch = collect($audit['compare'])->where('result', CardProfileAuditService::MISMATCH);
        $review = collect($audit['compare'])->where('result', CardProfileAuditService::REVIEW);

        if ($profile === null) {
            [$status, $label, $reason] = ['none', 'Chưa có hồ sơ', 'Chưa có hồ sơ MCC, phí và tài liệu.'];
        } elseif ($mismatch->isNotEmpty()) {
            [$status, $label] = ['lech', 'Lệch '.$mismatch->count().' dòng'];
            $reason = $mismatch->take(2)->map(fn (array $c): string => $c['category'].': '.$c['note'])->implode(' ');
        } elseif ($review->isNotEmpty()) {
            // Luật và hồ sơ không phủ nhau ở danh mục hoàn trên 2% (một bên có, bên kia không).
            [$status, $label] = ['xem', 'Cần xem '.$review->count()];
            $reason = $review->take(2)->map(fn (array $c): string => $c['category'].': '.$c['note'])->implode(' ');
        } elseif ($audit['stale_source']) {
            $expired = $audit['active_documents']->first(fn ($d): bool => $d->effective_to !== null && $d->effective_to->isPast());
            [$status, $label, $reason] = ['cu', 'Nguồn cũ', $expired
                ? '"'.$expired->original_name.'" đang áp dụng nhưng hết hiệu lực '.$date($expired->effective_to).'.'
                : 'Chỉ còn tài liệu đã thay thế, chưa có bản đang áp dụng.'];
        } elseif ($gaps !== []) {
            [$status, $label, $reason] = ['thieu', 'Còn thiếu '.count($gaps), implode(', ', $gaps).'.'];
        } else {
            [$status, $label, $reason] = ['du', 'Đủ', 'Đủ thông tin, luật khớp hồ sơ.'];
        }

        $blueprint = $audit['blueprint'];
        // Cột tài liệu + ngày ban hành theo THỂ LỆ HOÀN TIỀN đang áp dụng (một hoặc nhiều). Tài liệu
        // khác đang áp dụng (biểu phí, danh sách MCC, khuyến mãi) gói vào dòng "Kèm".
        // Chưa có thể lệ hoàn tiền nào đang áp dụng ⇒ hiện tài liệu mới nhất kèm ghi chú trạng thái.
        $actives = $audit['active_documents'];
        $terms = $actives->where('doc_type', 'terms')->values();
        $shown = $terms->isNotEmpty() ? $terms : $audit['documents']->take(1);
        $docs = $shown->map(fn (PolicyMccProfileDocument $d): array => [
            'name' => $d->original_name,
            'type' => $d->doc_type ? $d->typeLabel() : null,
            'note' => implode(' · ', array_filter([
                $d->doc_status === null ? 'chưa phân loại' : ($d->doc_status !== PolicyMccProfileDocument::STATUS_ACTIVE ? mb_strtolower($d->statusLabel()) : null),
                $d->effective_to ? 'đến '.$date($d->effective_to) : null,
            ])),
            // Văn bản ngân hàng thường không ghi ngày ban hành ⇒ hiện ngày hiệu lực (ghi rõ là "hiệu lực").
            'issued' => $date($d->issued_at),
            'effective' => $date($d->effective_from),
        ])->values()->all();
        $extras = $actives->where('doc_type', '!==', 'terms')->map(fn (PolicyMccProfileDocument $d): string => $d->typeLabel())->countBy()
            ->map(fn (int $n, string $label): string => $n > 1 ? $label.' ('.$n.')' : $label)->values()->implode(', ');
        // Sắp "ban hành lâu nhất": ngày ban hành (hoặc hiệu lực nếu văn bản không ghi) CŨ NHẤT của thể lệ hoàn tiền.
        $issuedMin = $terms->map(fn (PolicyMccProfileDocument $d) => $d->issued_at ?? $d->effective_from)->filter()->min();
        $bank = $template->applicableBank?->short_name;

        return [
            'id' => (int) $template->id,
            'name' => $template->name,
            'bank' => $bank,
            'hidden' => ! $template->is_active,
            'status' => $status,
            'label' => $label,
            'reason' => $reason,
            'version' => $blueprint ? 'Phiên bản '.$blueprint->version_no : '—',
            'version_note' => $blueprint ? implode(' · ', array_filter([
                $template->cashback_cycle === PolicyTemplate::CYCLE_CALENDAR_MONTH ? 'tháng dương lịch' : 'kỳ sao kê',
                $blueprint->effective_from ? 'từ '.$date($blueprint->effective_from) : null,
            ])) : '',
            'docs' => $docs,
            'doc_extras' => $extras,
            'doc' => $docs[0]['name'] ?? '—',
            'has_active_docs' => $audit['active_documents']->isNotEmpty(),
            'issued_min' => $issuedMin?->format('Y-m-d'),
            'cards_total' => $audit['cards_total'],
            'cards_match' => $audit['cards_match'],
            'gaps' => $gaps,
            'search' => mb_strtolower(implode(' ', array_filter([$template->name, $bank, $template->applicableBank?->name, $template->slug, ...$audit['documents']->pluck('original_name')->all()]))),
        ];
    }
}
