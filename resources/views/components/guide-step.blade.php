{{-- Một bước hướng dẫn: chữ một bên, ảnh minh họa (slot `shot`) bên kia; bước chẵn đảo bên trên PC. --}}
@props(['n', 'title'])
<li {{ $attributes->merge(['class' => 'grid items-center gap-5 sm:grid-cols-2']) }}>
    <div @class(['sm:order-2' => $n % 2 === 0])>
        <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-blue-600 font-bold text-white">{{ $n }}</span>
        <h2 class="mt-2 text-lg font-bold text-gray-900">{{ $title }}</h2>
        <div class="mt-1 space-y-2 text-sm leading-relaxed text-gray-600">{{ $slot }}</div>
    </div>
    <div @class(['sm:order-1' => $n % 2 === 0])>{{ $shot }}</div>
</li>
