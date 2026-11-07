<x-app-layout>
    {{-- Giao diện 2 (xem App\Services\UiVersionService). Header + thanh dưới mobile nằm ở layouts/navigation. --}}
    <div class="min-h-screen bg-gradient-to-b from-[#eafaf3] to-white" data-testid="ui2-home">
        <div class="max-w-lg mx-auto px-3.5 min-[430px]:px-4 py-3 space-y-3">

            @include('dashboard.partials.shopee-fashion-alert', [
                'shopeeFashionAlert' => $shopeeFashionAlert ?? null,
            ])

            @include('dashboard.partials.link-generator-v2')

            @include('dashboard.partials.announcements', ['announcements' => $announcements ?? collect()])

            @include('dashboard.partials.credit-card-tip')

            @include('dashboard.partials.wallet-summary')

            @include('dashboard.partials.recent-orders')

            @include('dashboard.partials.guide-section')

        </div>
    </div>
</x-app-layout>
