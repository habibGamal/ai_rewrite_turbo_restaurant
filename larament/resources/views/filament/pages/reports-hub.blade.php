<x-filament-panels::page>
    @if ($topics === [])
        <x-filament::empty-state
            heading="لا توجد تقارير متاحة لك"
            description="لا تملك صلاحية عرض أي تقرير. يمكن لمدير النظام منحك الصلاحية من «الأدوار والصلاحيات»."
            icon="heroicon-o-chart-bar"
        />
    @else
        <div
            x-data="{
                query: '',
                topics: @js(collect($topics)->map(fn ($topic) => collect($topic['cards'])->map(fn ($card) => $card['label'].' '.$card['description'])->all())->values()->all()),
                normalize(text) {
                    return (text ?? '')
                        .toString()
                        .replace(/[ً-ٰٟـ]/g, '')
                        .replace(/[أإآ]/g, 'ا')
                        .replace(/ى/g, 'ي')
                        .replace(/ة/g, 'ه')
                        .toLowerCase()
                        .trim()
                },
                matches(text) {
                    const term = this.normalize(this.query)

                    return term === '' || this.normalize(text).includes(term)
                },
                visibleIn(topicIndex) {
                    return this.topics[topicIndex].filter((text) => this.matches(text)).length
                },
                total() {
                    return this.topics.reduce((sum, cards, index) => sum + this.visibleIn(index), 0)
                },
            }"
            class="flex flex-col gap-6"
        >
            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                <x-filament::input
                    type="search"
                    x-model="query"
                    placeholder="ابحث عن تقرير بالاسم أو بالوصف"
                    aria-label="بحث في التقارير"
                />
            </x-filament::input.wrapper>

            @foreach ($topics as $topicIndex => $topic)
                <x-filament::section :heading="$topic['topic']" x-show="visibleIn({{ $topicIndex }}) > 0">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                        @foreach ($topic['cards'] as $card)
                            <a
                                href="{{ $card['url'] }}"
                                wire:navigate
                                x-show="matches(@js($card['label'].' '.$card['description']))"
                                class="block rounded-xl p-4 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:ring-white/20 dark:hover:bg-white/5"
                            >
                                <div class="text-sm font-semibold text-gray-950 dark:text-white">{{ $card['label'] }}</div>
                                <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $card['description'] }}</div>
                            </a>
                        @endforeach
                    </div>
                </x-filament::section>
            @endforeach

            <div x-show="total() === 0" x-cloak>
                <x-filament::empty-state
                    heading="لا توجد نتائج"
                    description="لا يوجد تقرير يطابق ما كتبته. جرّب كلمة أخرى."
                    icon="heroicon-o-magnifying-glass"
                />
            </div>
        </div>
    @endif
</x-filament-panels::page>
