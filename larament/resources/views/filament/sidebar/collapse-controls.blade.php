@if (\App\Support\AdminUi::usesNewUi())<script>
    {{-- New admin UI: groups start collapsed except the first (المبيعات), once per browser and menu version. --}}
    (() => {
        const version = 'new-admin-nav-1'
        if (localStorage.getItem('adminUiNavSeed') === version) return
        localStorage.setItem('collapsedGroups', JSON.stringify(@js(\App\Filament\Navigation\NewAdminNavigation::collapsedByDefault())))
        localStorage.setItem('adminUiNavSeed', version)
    })()
</script>@endif<div
    x-cloak
    x-data="{}"
    x-show="$store.sidebar.isOpen"
    style="margin-block-end: -0.75rem;"
>
    <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;">
        <x-filament::link
            tag="button"
            type="button"
            color="gray"
            size="xs"
            icon="heroicon-m-chevron-up"
            aria-label="طي جميع مجموعات القائمة"
            x-on:click="$store.sidebar.collapsedGroups = [...new Set(Array.from(($el.closest('nav') ?? document).querySelectorAll('.fi-sidebar-group.fi-collapsible')).map((el) => el.dataset.groupLabel).filter((label) => typeof label === 'string' && label.trim().length > 0))]"
        >
            طي الكل
        </x-filament::link>

        <x-filament::link
            tag="button"
            type="button"
            color="gray"
            size="xs"
            icon="heroicon-m-chevron-down"
            aria-label="توسيع جميع مجموعات القائمة"
            x-on:click="$store.sidebar.collapsedGroups = []"
        >
            توسيع الكل
        </x-filament::link>
    </div>
</div>
