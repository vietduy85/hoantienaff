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
            {{-- Module thẻ: chuyển trang không tải lại (resources/js/turbo-nav.js), bật theo config('credit_card.fast_nav').
                 turbo-asset-version: bản build đổi ⇒ Turbo tự tải lại hẳn trang để lấy JS/CSS mới. --}}
            @php $ccFastNav = (string) config('credit_card.fast_nav', 'off'); @endphp
            @if (request()->routeIs('credit-cards.*') && ($ccFastNav === 'all' || ($ccFastNav === 'admin' && auth()->user()->hasRole('Admin'))))
                <meta name="cc-fast-nav" content="on">
                <meta name="turbo-cache-control" content="no-cache">
                <meta name="turbo-asset-version" content="{{ \Illuminate\Support\Facades\Vite::manifestHash() }}" data-turbo-track="reload">
            @endif
        @endauth

        @include('components.pwa-meta')

        <title>{{ config('app.name', 'Laravel') }}</title>

        <style>[x-cloak] { display: none !important; }</style>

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
        @include('partials.domain-moved-notice')
    </body>
</html>
