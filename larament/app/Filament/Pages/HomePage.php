<?php

namespace App\Filament\Pages;

use App\Filament\Home\AdminHome;
use App\Support\AdminUi;
use Filament\Pages\Page;

/**
 * «الرئيسية»: the first screen of the new admin UI. Current shift, today's
 * numbers, alerts and shortcuts.
 *
 * It is never in the old UI's navigation. A user on the old UI who opens the
 * URL is sent to the panel home, which keeps its own redirect for them.
 */
class HomePage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?string $navigationLabel = 'الرئيسية';

    protected static ?string $title = 'الرئيسية';

    protected static ?int $navigationSort = -100;

    protected static string $routePath = 'home';

    protected string $view = 'filament.pages.home';

    public static function shouldRegisterNavigation(): bool
    {
        return AdminUi::usesNewUi();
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
        if (! AdminUi::usesNewUi()) {
            return ['shift' => null, 'alerts' => [], 'tiles' => []];
        }

        $shift = AdminHome::shift();

        return [
            'shift' => $shift,
            'alerts' => AdminHome::alerts($shift['open']),
            'tiles' => AdminHome::tiles(),
        ];
    }
}
