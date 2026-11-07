<div class="relative bg-white rounded-xl shadow-sm max-[390px]:px-3 max-[390px]:py-2 px-4 py-2.5">
    <div class="flex items-center gap-2">
        <span class="max-[390px]:text-lg text-xl">👋</span>
        <p class="text-gray-900 text-sm truncate flex-1 min-w-0">
            Xin chào, {{ auth()->user()->name }}
        </p>
        @include('dashboard.partials.zalo-link')
    </div>
</div>
