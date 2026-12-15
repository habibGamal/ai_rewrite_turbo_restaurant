<x-filament-panels::page>
    @if ($shift !== null)
        <div class="flex flex-col gap-6">
            @foreach ($alerts as $alert)
                <x-filament::callout
                    :color="$alert['color']"
                    :icon="$alert['color'] === 'danger' ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-information-circle'"
                    :heading="$alert['message']"
                    wire:key="alert-{{ $alert['key'] }}"
                >
                    @if ($alert['url'] !== null)
                        <x-slot name="footer">
                            <x-filament::link :href="$alert['url']" wire:navigate>
                                {{ $alert['action'] }}
                            </x-filament::link>
                        </x-slot>
                    @endif
                </x-filament::callout>
            @endforeach

            <x-filament::section heading="الوردية الحالية">
                @if ($shift['open'])
                    <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-600 dark:text-gray-300">
                        <x-filament::badge color="success">وردية مفتوحة</x-filament::badge>
                        @if ($shift['started_at'])
                            <span>بدأت: {{ $shift['started_at'] }}</span>
                        @endif
                        @if ($shift['cashier'])
                            <span>المسؤول: {{ $shift['cashier'] }}</span>
                        @endif
                    </div>

                    @if ($shift['numbers'] !== null)
                        @php
                            $numbers = $shift['numbers'];
                            $money = fn (float $value): string => number_format($value, 2).' جنيه';
                            $figures = [
                                ['label' => 'المبيعات', 'value' => $money($numbers['sales'])],
                                ['label' => 'طلبات مكتملة', 'value' => (string) $numbers['completed']],
                                ['label' => 'طلبات قيد التنفيذ', 'value' => (string) $numbers['processing']],
                                ['label' => 'متوسط الفاتورة', 'value' => $money($numbers['average'])],
                                ['label' => 'المصروفات', 'value' => $money($numbers['expenses'])],
                            ];

                            if ($numbers['profit'] !== null) {
                                $figures[] = ['label' => 'الأرباح', 'value' => $money($numbers['profit'])];
                            }
                        @endphp

                        <dl class="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
                            @foreach ($figures as $figure)
                                <div class="rounded-xl p-4 ring-1 ring-gray-950/10 dark:ring-white/20">
                                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $figure['label'] }}</dt>
                                    <dd class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $figure['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                @else
                    <div class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                        <x-filament::badge color="gray">لا توجد وردية مفتوحة</x-filament::badge>
                    </div>
                @endif
            </x-filament::section>

            @if ($tiles !== [])
                <x-filament::section heading="اختصارات">
                    <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
                        @foreach ($tiles as $tile)
                            <a
                                href="{{ $tile['url'] }}"
                                wire:navigate
                                wire:key="tile-{{ $tile['key'] }}"
                                class="flex flex-col items-center justify-center gap-3 rounded-xl p-6 text-center ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:ring-white/20 dark:hover:bg-white/5"
                            >
                                <x-filament::icon :icon="$tile['icon']" class="h-8 w-8 text-primary-600 dark:text-primary-400" />
                                <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $tile['label'] }}</span>
                            </a>
                        @endforeach
                    </div>
                </x-filament::section>
            @endif
        </div>
    @endif
</x-filament-panels::page>
