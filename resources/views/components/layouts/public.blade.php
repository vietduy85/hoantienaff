<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $pageTitle ?? 'Hoàn Tiền Aff' }} - HoanTien.xyz</title>
    <meta name="description" content="{{ $pageDescription ?? 'Hoàn Tiền Aff - Nền tảng hoàn tiền affiliate hàng đầu Việt Nam.' }}">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="{{ $canonical ?? url()->current() }}">

    {{-- PWA --}}
    @include('components.pwa-meta')

    {{-- Open Graph --}}
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $pageTitle ?? 'Hoàn Tiền Aff' }}">
    <meta property="og:description" content="{{ $ogDescription ?? $pageDescription ?? 'Hoàn tiền đến 15% khi mua sắm online.' }}">
    <meta property="og:url" content="{{ $canonical ?? url()->current() }}">
    <meta property="og:site_name" content="Hoàn Tiền Aff">
    <meta property="og:locale" content="vi_VN">
    @if(!empty($ogImage))
        <meta property="og:image" content="{{ $ogImage }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
    @endif

    {{-- Twitter Card --}}
    <meta name="twitter:card" content="{{ !empty($ogImage) ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $pageTitle ?? 'Hoàn Tiền Aff' }}">
    <meta name="twitter:description" content="{{ $ogDescription ?? $pageDescription ?? 'Hoàn tiền đến 15% khi mua sắm online.' }}">
    @if(!empty($ogImage))
        <meta name="twitter:image" content="{{ $ogImage }}">
    @endif

    {{-- Favicon --}}
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">

    {{-- Fonts --}}
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=be-vietnam-pro:400,500,600,700,800&display=swap" rel="stylesheet">

    {{-- Tailwind via Vite. Trang truyền :appNav="true" và người đã đăng nhập: dùng thanh menu của app (cần Alpine + csrf). --}}
    @if (! empty($appNav) && auth()->check())
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        @vite(['resources/css/app.css'])
    @endif

    <style>
        [x-cloak] { display: none !important; }
        body { font-family: 'Be Vietnam Pro', sans-serif; }
    </style>
</head>
<body class="bg-white text-gray-800 antialiased">
    @if (! empty($appNav) && auth()->check())
        @include('layouts.navigation')
    @else
        @include('components.site-header')
    @endif
    <main>
        {{ $slot }}
    </main>
    @include('components.site-footer')
    @if (! empty($appNav) && auth()->check())
        {{-- Chừa chỗ cho thanh điều hướng dưới trên mobile --}}
        <div class="sm:hidden" style="height: calc(4rem + env(safe-area-inset-bottom, 0px));" aria-hidden="true"></div>
    @endif
</body>
</html>
