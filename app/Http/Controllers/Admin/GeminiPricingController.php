<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeminiSettlement;
use App\Models\GeminiUsageLog;
use App\Services\CreditCard\Ai\GeminiPricing;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Admin: bảng giá Gemini + hệ số tính phí khách + thống kê chi phí thực tế.
 *
 * Đổi giá chỉ áp dụng cho các lượt SAU đó — mỗi dòng nhật ký đã chốt số tiền
 * lúc gọi. Chưa trừ xu/ví của ai: `charge_vnd` mới chỉ là số sẽ tính khách.
 */
class GeminiPricingController extends Controller
{
    public function __construct(private readonly GeminiPricing $pricing) {}

    public function index(Request $request): View
    {
        $days = in_array((int) $request->query('days'), [7, 30, 90], true) ? (int) $request->query('days') : 30;
        $tz = config('app.timezone');
        $from = CarbonImmutable::now($tz)->startOfDay()->subDays($days - 1);
        $to = CarbonImmutable::now($tz)->startOfDay()->addDay();

        $window = fn () => GeminiUsageLog::query()->where('created_at', '>=', $from)->where('created_at', '<', $to);

        $sums = 'COUNT(*) AS calls, SUM(rows_count) AS rows_total, '
            .'SUM(text_tokens + image_tokens + audio_tokens) AS tokens_in, SUM(output_tokens) AS tokens_out, '
            .'SUM(cost_vnd) AS cost_vnd, SUM(charge_vnd) AS charge_vnd';

        return view('admin.gemini-pricing.index', [
            'settings' => $this->pricing->settings(),
            'fields' => GeminiPricing::FIELDS,
            'days' => $days,
            // Toàn thời gian: đã trừ vào ví vs còn chờ quyết toán tuần (gồm tuần này + ví chưa đủ).
            'collected' => (string) GeminiSettlement::query()->sum('amount'),
            'uncollected' => (string) GeminiUsageLog::query()->whereNull('settlement_id')->sum('charge_vnd'),
            'total' => $window()->selectRaw($sums)->first(),
            'byKind' => $window()->selectRaw('kind, '.$sums)->groupBy('kind')->get(),
            'byDay' => $window()->selectRaw('DATE(created_at) AS day, '.$sums)->groupBy('day')->orderByDesc('day')->limit(31)->get(),
            'topUsers' => $window()->selectRaw('user_id, '.$sums)->groupBy('user_id')->orderByDesc('charge_vnd')->limit(10)->get()
                ->each(fn ($row) => $row->user_name = DB::table('users')->where('id', $row->user_id)->value('name')),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        // Người dùng Việt hay gõ dấu phẩy thập phân ("1,1"): đổi sang dấu chấm trước khi kiểm.
        $request->merge(collect(array_keys(GeminiPricing::FIELDS))
            ->mapWithKeys(fn (string $key): array => [$key => str_replace(',', '.', trim((string) $request->input($key)))])
            ->all());

        $rule = ['required', 'regex:/^\d{1,9}(\.\d{1,6})?$/'];

        $validated = $request->validate([
            'text_in' => [...$rule, 'numeric', 'max:1000'],
            'image_in' => [...$rule, 'numeric', 'max:1000'],
            'audio_in' => [...$rule, 'numeric', 'max:1000'],
            'output' => [...$rule, 'numeric', 'max:1000'],
            'usd_vnd' => [...$rule, 'numeric', 'min:1', 'max:1000000'],
            'markup' => [...$rule, 'numeric', 'max:100'],
            'daily_warn' => ['required', 'regex:/^\d{1,7}$/'],
        ], [
            'regex' => 'Giá trị phải là số không âm (tối đa 6 chữ số thập phân).',
            'numeric' => 'Giá trị phải là số.',
            'max' => 'Giá trị quá lớn.',
            'min' => 'Giá trị quá nhỏ.',
        ]);

        $this->pricing->save($validated);

        return redirect()->route('admin.gemini-pricing.index')
            ->with('success', 'Đã lưu bảng giá. Áp dụng cho các lượt AI từ bây giờ.');
    }
}
