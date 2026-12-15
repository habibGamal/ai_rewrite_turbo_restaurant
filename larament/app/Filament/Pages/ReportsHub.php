<?php

namespace App\Filament\Pages;

use App\Filament\Navigation\ReportCatalog;
use App\Support\AdminUi;
use Filament\Pages\Page;

/**
 * «كل التقارير»: the one link in the «التقارير» group of the new admin UI.
 * Cards for the reports the user can open, in four topics, with a search box.
 *
 * Only in the new UI's sidebar. A user on the old UI who opens the URL is sent
 * back to the panel home; the individual report pages are unchanged.
 */
class ReportsHub extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'التقارير';

    protected static ?string $navigationLabel = 'كل التقارير';

    protected static ?string $title = 'التقارير';

    protected static ?int $navigationSort = 0;

    protected static string $routePath = 'reports';

    protected string $view = 'filament.pages.reports-hub';

    public static function shouldRegisterNavigation(): bool
    {
        return AdminUi::usesNewUi() && ReportCatalog::hasAny();
    }

    public function mount(): void
    {
        if (! AdminUi::usesNewUi()) {
            $this->redirect(filament()->getUrl());
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return ['topics' => AdminUi::usesNewUi() ? ReportCatalog::forUser() : []];
    }
}
