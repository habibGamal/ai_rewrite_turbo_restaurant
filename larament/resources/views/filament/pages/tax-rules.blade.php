@php
    $preview = $this->previewMatrix();
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            <div class="flex justify-between items-center pt-6 border-t border-gray-200 dark:border-gray-700">
                <div class="flex gap-3">
                    @foreach ($this->getFormActions() as $action)
                        {{ $action }}
                    @endforeach
                </div>

                <div class="text-sm text-gray-500 dark:text-gray-400">
                    <span class="flex items-center gap-2">
                        <x-heroicon-m-information-circle class="w-4 h-4" />
                        القواعد غير المفعّلة لا تُطبّق على الطلبات
                    </span>
                </div>
            </div>
        </form>

        <section class="rounded-xl bg-white dark:bg-gray-900 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10 overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-800">
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                    معاينة الضرائب الفعلية
                </h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    النسبة الفعلية المطبقة على كل فئة ونوع طلب وفق القواعد المفعّلة أعلاه، وتتحدث تلقائياً قبل الحفظ.
                </p>
            </div>

            @if ($preview['rows'] === [] || $preview['orderTypes'] === [])
                <div class="p-6 text-center text-sm text-gray-500 dark:text-gray-400">
                    لا توجد فئات أو أنواع طلبات مفعّلة للمعاينة.
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-800 text-sm">
                        <thead class="bg-gray-50 dark:bg-gray-800/60">
                            <tr>
                                <th scope="col" class="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-300 whitespace-nowrap">
                                    الفئة
                                </th>
                                @foreach ($preview['orderTypes'] as $orderType)
                                    <th scope="col" class="px-4 py-3 text-center font-medium text-gray-700 dark:text-gray-300 whitespace-nowrap">
                                        {{ $orderType['label'] }}
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-800 bg-white dark:bg-gray-900">
                            @foreach ($preview['rows'] as $row)
                                <tr class="hover:bg-gray-50/60 dark:hover:bg-gray-800/40">
                                    <td class="px-4 py-3 font-medium text-gray-900 dark:text-gray-100 whitespace-nowrap">
                                        {{ $row['label'] }}
                                    </td>
                                    @foreach ($preview['orderTypes'] as $orderType)
                                        @php
                                            $cell = $row['rates'][$orderType['id']] ?? ['rate' => 0.0, 'matched' => false];
                                            $formatted = \App\Filament\Pages\TaxRules::formatRate($cell['rate'], $cell['matched']);
                                        @endphp
                                        <td class="px-4 py-3 text-center whitespace-nowrap">
                                            @if ($cell['matched'] && $cell['rate'] > 0.0)
                                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-primary-50 text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">
                                                    {{ $formatted }}
                                                </span>
                                            @elseif ($cell['matched'])
                                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                                                    {{ $formatted }}
                                                </span>
                                            @else
                                                <span class="text-gray-400 dark:text-gray-500">{{ $formatted }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
