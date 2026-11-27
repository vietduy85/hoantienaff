@php
    $deletionUser = auth()->user();
    $confirmValue = \App\Services\AccountDeletionService::confirmationValue($deletionUser);
    $confirmLabel = $deletionUser->email ? 'email' : 'tên đăng nhập';
@endphp
<section class="space-y-4" data-testid="account-deletion">
    <header>
        <h2 class="text-lg font-medium text-gray-900">Xoá tài khoản</h2>

        <p class="mt-1 text-sm text-gray-600">
            Sau khi được duyệt, thông tin cá nhân (tên, số điện thoại, tài khoản ngân hàng, ảnh đại diện) sẽ bị xoá và bạn không thể đăng nhập lại.
            Hãy rút hết số dư ví trước khi gửi yêu cầu. Lịch sử giao dịch ví được giữ lại theo quy định đối soát.
        </p>
    </header>

    @if (session('status') === 'deletion-cancelled')
        <p class="text-sm text-emerald-700">Đã huỷ yêu cầu xoá tài khoản.</p>
    @endif

    @if ($deletionUser->deletion_requested_at)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800" data-testid="deletion-pending">
            Bạn đã gửi yêu cầu xoá tài khoản lúc
            <span class="whitespace-nowrap font-medium">{{ $deletionUser->deletion_requested_at->format('H:i d/m/Y') }}</span>.
            Chúng tôi đang xử lý.
            <form method="post" action="{{ route('profile.deletion.cancel') }}" class="mt-3">
                @csrf
                <button type="submit" class="inline-flex min-h-[44px] items-center rounded-lg border border-amber-300 bg-white px-4 text-sm font-semibold text-amber-800 hover:bg-amber-100">
                    Huỷ yêu cầu xoá
                </button>
            </form>
        </div>
    @else
        <x-danger-button
            class="min-h-[44px]"
            x-data=""
            x-on:click.prevent="$dispatch('open-modal', 'confirm-user-deletion')"
        >Xoá tài khoản</x-danger-button>

        <x-modal name="confirm-user-deletion" :show="$errors->userDeletion->isNotEmpty()" focusable>
            <form method="post" action="{{ route('profile.destroy') }}" class="p-6">
                @csrf
                @method('delete')

                <h2 class="text-lg font-medium text-gray-900">Bạn chắc chắn muốn xoá tài khoản?</h2>

                <p class="mt-1 text-sm text-gray-600">
                    Để xác nhận, hãy nhập {{ $confirmLabel }} của bạn:
                    <span class="font-semibold text-gray-900 break-all">{{ $confirmValue }}</span>
                </p>

                <div class="mt-5">
                    <x-input-label for="confirm" value="Xác nhận" class="sr-only" />
                    <x-text-input
                        id="confirm"
                        name="confirm"
                        type="text"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        class="mt-1 block w-full sm:w-3/4"
                        placeholder="{{ $confirmValue }}"
                    />
                    <x-input-error :messages="$errors->userDeletion->get('confirm')" class="mt-2" />
                </div>

                <div class="mt-6 flex flex-wrap justify-end gap-3">
                    <x-secondary-button class="min-h-[44px]" x-on:click="$dispatch('close')">Huỷ</x-secondary-button>
                    <x-danger-button class="min-h-[44px]">Gửi yêu cầu xoá</x-danger-button>
                </div>
            </form>
        </x-modal>
    @endif
</section>
