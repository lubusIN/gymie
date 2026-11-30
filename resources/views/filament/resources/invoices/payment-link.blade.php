<div
    class="flex flex-col items-center gap-5 text-center"
    x-data="{ copied: false }"
>
    <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-gray-950/10 dark:ring-white/20">
        <img
            src="{{ $qrCode }}"
            alt="{{ __('app.online_payments.qr_alt', ['invoice' => $invoice->number]) }}"
            class="size-56"
        >
    </div>

    <div class="flex flex-col gap-2">
        <p class="max-w-sm text-sm text-gray-600 dark:text-gray-300">
            {{ __('app.online_payments.qr_description') }}
        </p>

        <p class="break-all rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-500 ring-1 ring-gray-950/5 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10">
            {{ $url }}
        </p>
    </div>

    <div class="flex flex-wrap justify-center gap-3">
        <x-filament::button
            tag="a"
            :href="$url"
            target="_blank"
            rel="noreferrer"
            icon="heroicon-o-arrow-top-right-on-square"
        >
            {{ __('app.actions.open_payment_page') }}
        </x-filament::button>

        <x-filament::button
            type="button"
            color="gray"
            icon="heroicon-o-clipboard-document"
            outlined
            x-on:click="navigator.clipboard.writeText(@js($url)); copied = true; setTimeout(() => copied = false, 2000)"
        >
            <span x-show="! copied">{{ __('app.actions.copy_link') }}</span>
            <span x-cloak x-show="copied">{{ __('app.online_payments.link_copied') }}</span>
        </x-filament::button>

        <x-filament::button
            tag="a"
            :href="$qrCode"
            :download="'invoice-' . $invoice->number . '-payment.svg'"
            color="gray"
            icon="heroicon-o-arrow-down-tray"
            outlined
        >
            {{ __('app.actions.download_qr') }}
        </x-filament::button>
    </div>
</div>
