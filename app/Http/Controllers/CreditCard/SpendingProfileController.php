<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Models\CreditCard\Report;
use App\Models\CreditCard\SpendingProfile;
use App\Services\CreditCard\CreditCardReportService;
use App\Services\CreditCard\SpendingProfileService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Bộ chi tiêu theo danh mục đã đặt tên.
 *
 *   - Trang báo cáo "Chi tiêu theo danh mục": lưu số của kỳ đang xem thành bộ có tên.
 *   - Tab "Tối ưu bộ thẻ": tải bộ đã lưu / tải thẳng từ báo cáo, sửa rồi lưu lại.
 *
 * Mọi bộ chỉ thuộc chủ sở hữu: id của người khác trả 404 (không lộ là có tồn tại).
 */
class SpendingProfileController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SpendingProfileService $profiles,
        private readonly CreditCardReportService $reports,
    ) {}

    /** POST /thetindung/bao-cao/{report}/luu-chi-tieu */
    public function storeFromReport(Request $request, Report $report): RedirectResponse
    {
        $this->authorize('view', $report);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'period' => ['nullable', 'string', 'max:20'],
        ], [], ['name' => 'tên bộ chi tiêu']);

        $periodKey = $this->periodKey($report, $validated['period'] ?? null);
        $amounts = $this->profiles->amountsFromReport($report, $periodKey);

        $back = redirect()->route('credit-cards.reports.show', ['report' => $report->id, 'period' => $periodKey]);

        if ($amounts === []) {
            return $back->with('error', 'Kỳ này chưa có chi tiêu theo danh mục nào để lưu.');
        }

        $profile = $this->profiles->create(
            (int) $request->user()->id,
            (string) $validated['name'],
            $amounts,
            (int) $report->id,
            $periodKey,
        );

        return $back->with('spending_profile_saved', ['id' => $profile->id, 'name' => $profile->name]);
    }

    /** GET /thetindung/api/chi-tieu-da-luu */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->profiles->forUser((int) $request->user()->id)
                ->map(fn (SpendingProfile $p) => $this->profiles->toArray($p))
                ->values(),
        ]);
    }

    /** POST /thetindung/api/chi-tieu-da-luu */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePayload($request, true);

        $amounts = $this->profiles->sanitize((int) $request->user()->id, $validated['amounts']);

        if ($amounts === []) {
            return $this->emptyAmountsError();
        }

        $profile = $this->profiles->create((int) $request->user()->id, (string) $validated['name'], $amounts);

        return response()->json(['data' => $this->profiles->toArray($profile)], 201);
    }

    /** PATCH /thetindung/api/chi-tieu-da-luu/{profile} */
    public function update(Request $request, int $profile): JsonResponse
    {
        $model = $this->owned($request, $profile);
        $validated = $this->validatePayload($request, false);

        if ($this->profiles->sanitize((int) $model->user_id, $validated['amounts']) === []) {
            return $this->emptyAmountsError();
        }

        $this->profiles->update($model, $validated['name'] ?? null, $validated['amounts']);

        return response()->json(['data' => $this->profiles->toArray($model)]);
    }

    /** DELETE /thetindung/api/chi-tieu-da-luu/{profile} */
    public function destroy(Request $request, int $profile): JsonResponse
    {
        $this->owned($request, $profile)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** GET /thetindung/api/bao-cao/{report}/chi-tieu?period= — số theo danh mục để điền vào tab Tối ưu. */
    public function fromReport(Request $request, Report $report): JsonResponse
    {
        $this->authorize('view', $report);

        $periodKey = $this->periodKey($report, $request->query('period') === null ? null : (string) $request->query('period'));
        $amounts = $this->profiles->amountsFromReport($report, $periodKey);

        return response()->json([
            'data' => [
                'report_id' => (int) $report->id,
                'name' => (string) $report->name,
                'period' => $periodKey,
                'amounts' => (object) $amounts,
                'total' => (int) array_sum($amounts),
            ],
        ]);
    }

    private function owned(Request $request, int $id): SpendingProfile
    {
        return SpendingProfile::query()
            ->ownedBy((int) $request->user()->id)
            ->findOrFail($id);
    }

    private function periodKey(Report $report, ?string $period): string
    {
        return $this->reports->normalizePeriodKey($period, $report->cards()->get());
    }

    /**
     * @return array{name?: string, amounts: array<int|string, int>}
     */
    private function validatePayload(Request $request, bool $nameRequired): array
    {
        return $request->validate([
            'name' => [$nameRequired ? 'required' : 'sometimes', 'string', 'max:150'],
            'amounts' => ['required', 'array'],
            'amounts.*' => ['integer', 'min:0', 'max:1000000000000'],
        ], [], ['name' => 'tên bộ chi tiêu']);
    }

    private function emptyAmountsError(): JsonResponse
    {
        return response()->json([
            'message' => 'Bộ chi tiêu phải có ít nhất một danh mục có số tiền.',
            'errors' => ['amounts' => ['Bộ chi tiêu phải có ít nhất một danh mục có số tiền.']],
        ], 422);
    }
}
