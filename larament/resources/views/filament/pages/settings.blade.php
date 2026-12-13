<x-filament-panels::page>
    <div class="space-y-6">
        @if (\App\Support\AdminUi::usesNewUi())
            {{-- New admin UI: filters the tabs and sections below as you type. Client side only, so every field stays in the form and saves as before. --}}
            <div
                x-data="{
                    query: '',
                    normalize(text) {
                        return (text || '')
                            .toLowerCase()
                            .replace(/[ً-ْـ]/g, '')
                            .replace(/[أإآ]/g, 'ا')
                            .replace(/ى/g, 'ي')
                            .replace(/ة/g, 'ه')
                            .replace(/\s+/g, ' ')
                            .trim()
                    },
                    matches(el) {
                        return this.normalize(el.textContent).includes(this.normalize(this.query))
                    },
                    hide(el, hidden) {
                        if (hidden) {
                            el.setAttribute('data-settings-filtered', '')
                        } else {
                            el.removeAttribute('data-settings-filtered')
                        }
                    },
                    filter() {
                        const form = this.$root.closest('.space-y-6').querySelector('form')
                        const active = this.normalize(this.query) !== ''
                        let firstVisible = null
                        let activeHidden = false
                        let anyVisible = false

                        form.querySelectorAll('[role=tab][data-tab-key]').forEach((trigger) => {
                            const panel = document.getElementById(trigger.getAttribute('aria-controls'))
                            const sections = panel ? Array.from(panel.querySelectorAll('.fi-section')) : []
                            let visible = true

                            if (active) {
                                const labelMatches = this.matches(trigger)
                                visible = labelMatches || (panel ? this.matches(panel) : false)

                                sections.forEach((section) => {
                                    this.hide(section, ! labelMatches && ! this.matches(section))
                                })
                            } else {
                                sections.forEach((section) => this.hide(section, false))
                            }

                            this.hide(trigger, ! visible)
                            anyVisible = anyVisible || visible
                            firstVisible = firstVisible || (visible ? trigger : null)
                            activeHidden = activeHidden || (! visible && trigger.getAttribute('aria-selected') === 'true')
                        })

                        this.empty = active && ! anyVisible

                        if (activeHidden && firstVisible) {
                            firstVisible.click()
                        }
                    },
                    empty: false,
                }"
                class="space-y-2"
            >
                <style>[data-settings-filtered] { display: none !important; }</style>

                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input
                        type="search"
                        x-model="query"
                        x-on:input.debounce.150ms="filter()"
                        placeholder="ابحث في الإعدادات"
                        aria-label="ابحث في الإعدادات"
                    />
                </x-filament::input.wrapper>

                <p x-show="empty" x-cloak class="text-sm text-gray-500 dark:text-gray-400">لا توجد إعدادات مطابقة.</p>
            </div>
        @endif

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
                        سيتم حفظ الإعدادات تلقائياً في قاعدة البيانات
                    </span>
                </div>
            </div>
        </form>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
