<script>
    {{-- New admin UI: groups start collapsed except the first (المبيعات), once per browser and menu version.
         Runs in the head, before Alpine reads localStorage into the sidebar store. The store key and the
         pinnable sidebar's own key are both seeded. --}}
    (() => {
        const version = 'new-admin-nav-1'
        if (localStorage.getItem('adminUiNavSeed') === version) return
        const groups = JSON.stringify(@js(\App\Filament\Navigation\NewAdminNavigation::collapsedByDefault()))
        localStorage.setItem('collapsedGroups', groups)
        localStorage.setItem('filament:sidebar:collapsed_groups', groups)
        localStorage.setItem('adminUiNavSeed', version)
    })()
</script>
