{{--
    Bí kíp sử dụng thẻ tín dụng — mỗi thẻ một khối, nội dung lấy từ dữ liệu chính sách hệ thống
    (lưu ý / gợi ý Admin soạn, chi tiêu tối thiểu, trần hoàn, phí thường niên). Xem GuideController::cardTips().
    Thêm/sửa bí kíp của một thẻ: sửa "Lưu ý" của mẫu chính sách đó trong trang quản trị.
--}}
@php $ccTipBanks = collect($cardTips)->pluck('bank')->filter()->unique()->sort()->values(); @endphp
<div class="space-y-8" x-data="{ q: '', bank: '' , norm(s) { return (s || '').toString().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd'); } }">
    <div class="rounded-2xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <p class="font-bold">💡 Bí kíp chung cho mọi thẻ</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            <li>Hoàn tiền tính theo <strong>mã MCC</strong> của nơi bán, không theo tên cửa hàng. Chưa chắc thì tra ở tab <strong>Tra cứu → Tra cứu MCC</strong> trước khi quẹt.</li>
            <li>Nhiều thẻ chỉ hoàn khi đạt <strong>chi tiêu tối thiểu</strong> trong kỳ và có <strong>trần hoàn</strong> mỗi kỳ — chi đủ, đừng chi quá trần ở một thẻ.</li>
            <li>Dùng <strong>Lựa chọn thẻ</strong> để biết khoản sắp chi nên quẹt thẻ nào, và theo dõi tiến độ miễn phí thường niên ở <strong>Sao kê → Phí thường niên</strong>.</li>
            <li>Điều kiện có thể thay đổi theo ngân hàng; nội dung dưới đây là tóm tắt để tham khảo, luôn đối chiếu thể lệ mới nhất của ngân hàng.</li>
        </ul>
    </div>

    <div class="space-y-3">
        <label class="relative block">
            <span class="sr-only">Tìm thẻ</span>
            <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </span>
            <input type="search" x-model="q" placeholder="Tìm theo tên thẻ hoặc ngân hàng…" data-testid="card-tips-search"
                   class="h-12 w-full rounded-xl border border-gray-200 bg-white pl-10 pr-3 text-base text-gray-800 placeholder:text-gray-400 focus:border-sky-500 focus:ring-sky-500">
        </label>
        @if ($ccTipBanks->isNotEmpty())
            <div class="flex gap-2 overflow-x-auto pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                <button type="button" @click="bank = ''" :class="bank === '' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-200'"
                        class="h-9 shrink-0 rounded-full border px-3 text-sm font-semibold">Tất cả</button>
                @foreach ($ccTipBanks as $tipBank)
                    <button type="button" @click="bank = @js($tipBank)" :class="bank === @js($tipBank) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-200'"
                            class="h-9 shrink-0 rounded-full border px-3 text-sm font-semibold">{{ $tipBank }}</button>
                @endforeach
            </div>
        @endif
    </div>

    <div class="space-y-3" data-testid="card-tips-list">
        @forelse ($cardTips as $tip)
            <details class="group rounded-2xl border border-gray-200 bg-white shadow-sm open:shadow-md" data-testid="card-tip"
                     data-search="{{ mb_strtolower(\Illuminate\Support\Str::ascii($tip['name'].' '.($tip['bank'] ?? ''))) }}"
                     x-show="(bank === '' || bank === @js($tip['bank'])) && (q.trim() === '' || $el.dataset.search.includes(norm(q).trim()))">
                <summary class="flex cursor-pointer list-none items-center gap-3 p-4 [&::-webkit-details-marker]:hidden">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-xl" aria-hidden="true">💳</span>
                    <span class="min-w-0 flex-1">
                        <span class="block font-bold text-gray-900">{{ $tip['name'] }}</span>
                        @if ($tip['bank'])
                            <span class="block text-xs font-semibold text-blue-700">{{ $tip['bank'] }}</span>
                        @endif
                    </span>
                    <svg class="h-5 w-5 shrink-0 text-gray-400 transition-transform group-open:rotate-180" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                </summary>

                <div class="space-y-4 border-t border-gray-100 p-4 text-sm leading-relaxed text-gray-700">
                    @if ($tip['description'])
                        <p class="text-gray-500">{{ $tip['description'] }}</p>
                    @endif

                    @php
                        $facts = array_filter([
                            'Chi tiêu tối thiểu/kỳ' => $tip['min_total_spend'] !== null && (float) $tip['min_total_spend'] > 0 ? $tip['min_total_spend'] : null,
                            'Trần hoàn tiền/kỳ' => $tip['max_cashback_per_period'] !== null && (float) $tip['max_cashback_per_period'] > 0 ? $tip['max_cashback_per_period'] : null,
                            'Phí thường niên (thẻ chính)' => $tip['annual_fee'],
                            'Chi tiêu năm để miễn/hoàn phí' => $tip['annual_fee_waiver'],
                        ], fn ($v) => $v !== null);
                    @endphp
                    @if ($facts !== [])
                        <dl class="grid grid-cols-2 gap-2">
                            @foreach ($facts as $label => $value)
                                <div class="rounded-xl bg-gray-50 p-3">
                                    <dt class="text-[11px] font-semibold uppercase tracking-wide text-gray-400">{{ $label }}</dt>
                                    <dd class="mt-0.5 font-bold text-gray-900"><x-credit-card.money :value="$value" /></dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif

                    @if ($tip['tips'] !== [])
                        <div>
                            <p class="mb-1.5 font-bold text-gray-900">Bí kíp &amp; lưu ý</p>
                            <ul class="space-y-1.5">
                                @foreach ($tip['tips'] as $line)
                                    <li class="flex gap-2"><span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-blue-500"></span><span>{{ $line }}</span></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($tip['options'] !== [])
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3">
                            <p class="mb-1 font-bold text-amber-900">Danh mục tuỳ chọn</p>
                            <ul class="space-y-1 text-amber-900">
                                @foreach ($tip['options'] as $line)
                                    <li>{{ $line }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <a href="{{ route('credit-cards.lookup') }}" class="inline-flex items-center gap-1 font-semibold text-blue-700 hover:text-blue-800">
                        Xem bậc hoàn tiền &amp; MCC chi tiết ở Tra cứu thẻ →
                    </a>
                </div>
            </details>
        @empty
            <p class="rounded-2xl border border-dashed border-gray-200 p-6 text-center text-gray-500">Chưa có bí kíp nào.</p>
        @endforelse
    </div>
</div>
