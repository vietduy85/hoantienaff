<x-app-layout>
    <x-slot name="header">
        <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
            Xoá dữ liệu Facebook/Instagram (theo yêu cầu Meta)
        </h2>
    </x-slot>

    <div class="py-6 px-4 max-w-4xl mx-auto space-y-4">
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('admin.data-deletion.index') }}"
               class="px-3 py-1.5 rounded-full border {{ $status ? 'border-gray-200 text-gray-600' : 'border-emerald-400 bg-emerald-50 text-emerald-700 font-semibold' }}">Tất cả</a>
            @foreach (\App\Models\DataDeletionRequest::STATUSES as $value => $label)
                <a href="{{ route('admin.data-deletion.index', ['status' => $value]) }}"
                   class="px-3 py-1.5 rounded-full border {{ $status === $value ? 'border-emerald-400 bg-emerald-50 text-emerald-700 font-semibold' : 'border-gray-200 text-gray-600' }}">{{ $label }}</a>
            @endforeach
        </div>

        <div class="bg-white rounded-2xl shadow-sm border border-gray-100 divide-y divide-gray-100" data-testid="dd-admin-list">
            @forelse ($requests as $r)
                <a href="{{ route('admin.data-deletion.show', $r) }}" class="flex flex-wrap items-center justify-between gap-2 p-4 hover:bg-gray-50">
                    <div class="min-w-0">
                        <div class="font-mono text-sm font-semibold text-gray-800">{{ $r->reference }}</div>
                        <div class="text-sm text-gray-600 truncate">{{ $r->email }} · {{ $r->platformLabel() }}</div>
                    </div>
                    <div class="text-right">
                        <span class="inline-block text-xs font-semibold px-2 py-1 rounded-full
                            {{ $r->status === 'verified' ? 'bg-amber-100 text-amber-800' : ($r->status === 'completed' ? 'bg-emerald-100 text-emerald-800' : ($r->status === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-600')) }}">
                            {{ $r->statusLabel() }}
                        </span>
                        <div class="text-xs text-gray-400 mt-1">{{ $r->created_at->format('d/m/Y H:i') }}</div>
                    </div>
                </a>
            @empty
                <p class="p-6 text-sm text-gray-500 text-center">Chưa có yêu cầu nào.</p>
            @endforelse
        </div>

        {{ $requests->links() }}
    </div>
</x-app-layout>
