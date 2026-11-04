{{-- Chênh lệch số đơn: $d (null = kỳ so sánh 0 đơn), $p (%). --}}
<span class="font-mono whitespace-nowrap {{ $d === null ? 'text-gray-400' : ($d > 0 ? 'text-emerald-600' : ($d < 0 ? 'text-red-600' : 'text-gray-600')) }}">@if ($d === null)—@else{{ $d > 0 ? '+' : '' }}{{ number_format($d, 0, ',', '.') }} đơn @if ($p !== null)({{ $p > 0 ? '+' : '' }}{{ $p }}%)@endif @endif</span>
