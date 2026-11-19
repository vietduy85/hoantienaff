<x-app-layout>
    <x-slot name="header">
        <div class="min-w-0">
            <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">📊 Báo cáo đối chiếu RCGV</h2>
            <p class="text-sm text-gray-500 mt-0.5">
                So dữ liệu RCGV đã quét với mẫu chính sách và hồ sơ MCC của mình. Chỉ để xem; sửa vẫn làm ở
                <a href="{{ route('admin.credit-card-policies.index') }}" class="text-emerald-700 underline">Chính sách hoàn tiền</a> /
                <a href="{{ route('admin.credit-card.mcc.index') }}" class="text-emerald-700 underline">Quản lý MCC</a>
                theo tài liệu chính thức của ngân hàng.
            </p>
        </div>
    </x-slot>

    @php($r = $report)
    @php($money = fn ($v) => $v === null ? '—' : number_format((float) $v, 0, ',', '.').'đ')

    <div class="py-6 px-4 max-w-6xl mx-auto space-y-5">
        <a href="{{ route('admin.credit-card.rcgv-sync.index') }}" class="text-sm text-emerald-700 underline">← Về trang đồng bộ</a>

        <div class="grid gap-3 grid-cols-2 sm:grid-cols-4">
            @foreach ([
                ['Mẫu đã ghép được bài RCGV', $r['templates_matched'].' / '.$r['templates_total']],
                ['Thẻ RCGV mình chưa có mẫu', count($r['missing_cards'])],
                ['Mẫu lệch MCC', count($r['mcc_gaps'])],
                ['Mẫu lệch / mâu thuẫn phí', count($r['fee_diffs'])],
            ] as [$label, $value])
                <div class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
                    <p class="text-xs text-gray-500">{{ $label }}</p>
                    <p class="text-2xl font-bold text-gray-800">{{ $value }}</p>
                </div>
            @endforeach
        </div>

        @if ($r['changed'] !== [])
            <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 space-y-2">
                <h3 class="font-semibold text-amber-800">Bài RCGV vừa thay đổi — nên kiểm tra lại chính sách</h3>
                <ul class="text-sm text-amber-800 list-disc pl-5">
                    @foreach ($r['changed'] as $c)
                        <li>{{ $c['template'] }} — <a href="{{ $c['url'] }}" target="_blank" rel="noopener noreferrer" class="underline">xem bài</a>
                            @if ($c['modified']) (sửa {{ $c['modified']->format('d/m/Y') }}) @endif</li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="rounded-2xl border border-gray-100 bg-white shadow-sm overflow-x-auto">
            <h3 class="p-4 font-semibold text-gray-800">Lệch MCC: RCGV nêu được hoàn nhưng hồ sơ mình chưa có / đang loại trừ</h3>
            <table class="min-w-full text-sm" data-testid="rcgv-report-mcc">
                <thead class="bg-gray-50 text-xs text-gray-500"><tr>
                    <th class="p-3 text-left">Mẫu</th><th class="p-3 text-left">Chưa có trong hồ sơ</th><th class="p-3 text-left">Hồ sơ mình LOẠI TRỪ</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">
                @forelse ($r['mcc_gaps'] as $g)
                    <tr>
                        <td class="p-3"><a href="{{ $g['url'] }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ $g['template'] }}</a>
                            @unless ($g['has_profile'])<span class="ml-1 text-xs text-gray-400">(chưa có hồ sơ MCC)</span>@endunless</td>
                        <td class="p-3 font-mono text-xs">{{ implode(', ', $g['missing']) ?: '—' }}</td>
                        <td class="p-3 font-mono text-xs text-rose-700">{{ implode(', ', $g['conflict']) ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-4 text-gray-400">Không có lệch.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <section class="rounded-2xl border border-gray-100 bg-white shadow-sm overflow-x-auto">
            <h3 class="p-4 font-semibold text-gray-800">Phí thường niên: chính thức khác RCGV, hoặc bài RCGV tự mâu thuẫn</h3>
            <table class="min-w-full text-sm" data-testid="rcgv-report-fee">
                <thead class="bg-gray-50 text-xs text-gray-500"><tr>
                    <th class="p-3 text-left">Mẫu</th><th class="p-3 text-left">Chính thức (hồ sơ)</th><th class="p-3 text-left">RCGV (thông số)</th><th class="p-3 text-left">RCGV (câu FAQ)</th><th class="p-3">Ghi chú</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">
                @forelse ($r['fee_diffs'] as $f)
                    <tr>
                        <td class="p-3"><a href="{{ $f['url'] }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ $f['template'] }}</a></td>
                        <td class="p-3">{{ $money($f['official']) }}</td>
                        <td class="p-3">{{ $f['rcgv_raw'] ?? '—' }}</td>
                        <td class="p-3">{{ $f['fee_sentence'] ?? '—' }}</td>
                        <td class="p-3 text-xs">{{ $f['conflict_in_page'] ? 'Bài RCGV tự mâu thuẫn ⇒ không dùng' : 'Đang dùng số chính thức' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-4 text-gray-400">Không có lệch.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <section class="rounded-2xl border border-gray-100 bg-white shadow-sm overflow-x-auto">
            <h3 class="p-4 font-semibold text-gray-800">Thẻ có trên RCGV nhưng mình chưa có mẫu ({{ count($r['missing_cards']) }})</h3>
            <table class="min-w-full text-sm" data-testid="rcgv-report-missing">
                <thead class="bg-gray-50 text-xs text-gray-500"><tr>
                    <th class="p-3 text-left">Thẻ</th><th class="p-3 text-left">Ngân hàng</th><th class="p-3 text-left">Phí thường niên (RCGV)</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">
                @forelse ($r['missing_cards'] as $c)
                    <tr>
                        <td class="p-3"><a href="{{ $c['url'] }}" target="_blank" rel="noopener noreferrer" class="text-emerald-700 underline">{{ $c['title'] }}</a></td>
                        <td class="p-3">{{ $c['bank'] ?? '—' }}</td>
                        <td class="p-3">{{ $c['fee'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="p-4 text-gray-400">Không có.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        @if ($r['unmatched_templates'] !== [])
            <section class="rounded-2xl border border-gray-100 bg-white p-4 shadow-sm space-y-1">
                <h3 class="font-semibold text-gray-800">Mẫu của mình chưa ghép được bài RCGV ({{ count($r['unmatched_templates']) }})</h3>
                <p class="text-xs text-gray-500">Ghép chặt theo tên (bỏ dấu, không phân biệt thứ tự từ). Mẫu ở đây không nhận gợi ý phí từ RCGV.</p>
                <p class="text-sm text-gray-700">{{ implode(' · ', $r['unmatched_templates']) }}</p>
            </section>
        @endif
    </div>
</x-app-layout>
