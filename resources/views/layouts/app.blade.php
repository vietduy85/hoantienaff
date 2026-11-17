<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @auth
            {{-- Thống kê truy cập (resources/js/usage-tracker.js): chỉ người đã đăng nhập. --}}
            <meta name="usage-track" content="{{ route('usage-events.store') }}" data-user="{{ auth()->id() }}">
            @if ($usageView = \App\Support\UsageEvents::viewEventFor(request()->route()?->getName()))
                <meta name="usage-view" content="{{ $usageView }}">
            @endif
            {{-- Tab cũ tự tải lại khi giao diện/bản build đã đổi (resources/js/stale-tab.js). --}}
            <meta name="ui-build" content="{{ app(\App\Services\UiVersionService::class)->buildFor(auth()->user()) }}"
                  data-url="{{ route('ui-build') }}" data-rendered="{{ now()->timestamp }}">
        @endauth

        @include('components.pwa-meta')

        <title>{{ config('app.name', 'Laravel') }}</title>

        <style>[x-cloak] { display: none !important; }</style>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=be-vietnam-pro:400,500,600,700,800&display=swap" rel="stylesheet" />
        <!-- Test: Inter for hero elements -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <div class="min-h-screen bg-gray-100">
            @include('layouts.navigation')

            <!-- Page Heading -->
            @isset($header)
                <header class="bg-white shadow">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            <!-- Page Content -->
            <main>
                {{ $slot }}
            </main>

            {{-- Chừa chỗ cho thanh điều hướng dưới trên mobile --}}
            <div class="sm:hidden" style="height: calc(4rem + env(safe-area-inset-bottom, 0px));" aria-hidden="true"></div>
        </div>

        @stack('scripts')
    </body>
</html>
