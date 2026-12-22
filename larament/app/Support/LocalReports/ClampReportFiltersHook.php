<?php

namespace App\Support\LocalReports;

use Filament\Pages\Dashboard\Concerns\HasFilters;
use Livewire\Component;
use Livewire\ComponentHook;

/**
 * Livewire hook that clamps every report page's filters to {@see LocalReportWindow} before actions run and before
 * rendering, so widgets, exports and header actions all read clamped
 * dates. Does nothing unless the request is restricted.
 */
class ClampReportFiltersHook extends ComponentHook
{
    /** Public properties on report pages that hold a period or shifts. */
    private const PROPERTY_DATES = ['startDate', 'endDate'];

    public function hydrate(): void
    {
        $this->clamp();
    }

    public function call(): void
    {
        $this->clamp();
    }

    public function render(): void
    {
        $this->clamp();
    }

    private function clamp(): void
    {
        $component = $this->component;

        if (! self::isReportComponent($component) || ! LocalReportWindow::isRestricted()) {
            return;
        }

        // Widgets read the page's filters through the reactive pageFilters
        // prop, which Livewire forbids children to change; clamping the
        // page's own filters is enough because the page passes them down.
        // Report pages built on a plain form (shift logs) keep the same
        // keys under $data.
        foreach (['filters', 'data'] as $property) {
            if (property_exists($component, $property) && is_array($component->{$property})) {
                $clamped = LocalReportWindow::clampFilters($component->{$property});

                if ($clamped !== $component->{$property}) {
                    $component->{$property} = $clamped;
                }
            }
        }

        foreach (self::PROPERTY_DATES as $property) {
            if (property_exists($component, $property) && is_string($component->{$property})) {
                $component->{$property} = LocalReportWindow::clampDate($component->{$property});
            }
        }

        if (property_exists($component, 'shifts') && is_array($component->shifts)) {
            $component->shifts = LocalReportWindow::allowedShiftIds($component->shifts);

            // Detail pages: no shift picked means every shift ever.
            if ($component->shifts === [] && property_exists($component, 'filterType') && $component->filterType === 'shifts') {
                $component->shifts = LocalReportWindow::defaultShiftIds();
            }
        }

        // Detail pages in period mode with no dates fall back to wide defaults.
        if (property_exists($component, 'filterType') && $component->filterType !== 'shifts') {
            foreach (self::PROPERTY_DATES as $property) {
                if (property_exists($component, $property) && blank($component->{$property})) {
                    $component->{$property} = $property === 'startDate'
                        ? LocalReportWindow::start()->toDateString()
                        : now()->toDateString();
                }
            }
        }
    }

    public static function isReportComponent(Component $component): bool
    {
        $class = $component::class;

        if (! str_starts_with($class, 'App\\')) {
            return false;
        }

        if (str_contains($class, '\\Reports\\') || str_contains($class, '\\ShiftMoney\\')) {
            return true;
        }

        return isset(class_uses_recursive($component)[HasFilters::class]);
    }
}
