<x-filament-panels::page>
    <x-filament::section>
        <dl class="divide-y divide-gray-100 dark:divide-white/10">
            @foreach ($this->getInfo() as $row)
                <div class="grid grid-cols-3 gap-4 py-3 text-sm">
                    <dt class="font-medium text-gray-950 dark:text-white">{{ $row['label'] }}</dt>
                    <dd class="col-span-2 break-all text-gray-600 dark:text-gray-400">{{ $row['value'] }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-4 text-xs text-gray-500">{{ __('cobrancas-filament::messages.settings_page.hint') }}</p>
    </x-filament::section>
</x-filament-panels::page>
