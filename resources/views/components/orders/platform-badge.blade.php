@props(['platform' => null, 'size' => 'md'])
@php
    [$letter, $bg] = match ($platform) {
        'Shopee' => ['S', 'bg-[#ee4d2d]'],
        'ShopeeFood' => ['F', 'bg-[#f05d23]'],
        'Lazada' => ['L', 'bg-[#0f146d]'],
        'TikTok' => ['T', 'bg-gray-900'],
        default => [mb_strtoupper(mb_substr((string) $platform, 0, 1)) ?: '?', 'bg-gray-400'],
    };
    $box = $size === 'sm' ? 'w-8 h-8 text-xs rounded-lg' : 'w-10 h-10 text-sm rounded-xl';
@endphp
<span {{ $attributes->merge(['class' => "shrink-0 grid place-items-center font-extrabold text-white {$bg} {$box}"]) }} title="{{ $platform }}" aria-hidden="true">{{ $letter }}</span>
