<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Services\CreditCard\Ai\GeminiDailyUsage;
use App\Services\CreditCard\CashBookService;
use App\Services\CreditCard\CreditCardUserSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Sổ thu chi (khoản thu/chi không qua thẻ). Mọi thao tác chỉ chạm dữ liệu của
 * `auth()->id()` — không nhận user id từ request. Trang chỉ mở khi người dùng đã bật
 * công tắc trong Cài đặt; API trả lại trạng thái của tháng đang xem để giao diện vẽ lại.
 */
class CashBookController extends Controller
{
    public function __construct(
        private readonly CashBookService $book,
        private readonly CreditCardUserSettingService $settings,
    ) {}

    public function page(Request $request): View|RedirectResponse
    {
        $userId = (int) $request->user()->id;

        if (! $this->settings->cashBookEnabledFor($userId)) {
            return redirect()->route('credit-cards.cash-book.settings')
                ->with('status', 'Bật "Sổ thu chi" bên dưới để dùng tính năng này.');
        }

        return view('credit-card.cash-book', [
            'state' => $this->book->month($userId, $request->query('thang')),
            'categories' => $this->book->categories(),
            'aiEnabled' => filled(config('services.gemini.api_key')),
            'aiDaily' => app(GeminiDailyUsage::class)->state($userId),
        ]);
    }

    /** Trang Cài đặt → Sổ thu chi: công tắc bật/tắt tab. */
    public function settingsPage(Request $request): View
    {
        return view('credit-card.cash-book-settings', [
            'cashBookEnabled' => $this->settings->cashBookEnabledFor((int) $request->user()->id),
        ]);
    }

    public function month(Request $request): JsonResponse
    {
        return $this->state($request, $request->query('month'));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->write($request, fn (int $userId, array $data) => $this->book->create($userId, $data));
    }

    public function update(Request $request, int $entry): JsonResponse
    {
        return $this->write($request, fn (int $userId, array $data) => $this->book->update($userId, $entry, $data));
    }

    public function destroy(Request $request, int $entry): JsonResponse
    {
        try {
            $this->book->delete((int) $request->user()->id, $entry);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return $this->state($request, $request->input('month'));
    }

    public function toggle(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return response()->json(['data' => [
            'cash_book_enabled' => $this->settings->updateCashBookEnabled((int) $request->user()->id, (bool) $data['enabled']),
        ]]);
    }

    private function write(Request $request, callable $action): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string'],
            'amount' => ['required'],
            'entry_date' => ['required', 'string'],
            'category_id' => ['nullable'],
            'merchant' => ['nullable', 'string', 'max:300'],
            'note' => ['nullable', 'string', 'max:1000'],
            'month' => ['nullable', 'string', 'max:7'],
        ], [
            'type.required' => 'Vui lòng chọn thu hoặc chi.',
            'amount.required' => 'Vui lòng nhập số tiền.',
            'entry_date.required' => 'Vui lòng chọn ngày.',
        ]);

        try {
            $action((int) $request->user()->id, $data);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->state($request, $data['month'] ?? null);
    }

    private function state(Request $request, ?string $month): JsonResponse
    {
        return response()->json(['data' => $this->book->month((int) $request->user()->id, $month)]);
    }
}
