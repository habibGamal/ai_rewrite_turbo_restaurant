<?php

namespace App\Livewire;

use App\Services\InventoryDailyAggregationService;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Livewire\Component;

class GlobalActions extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public function toCashierAction(): Action
    {
        return Action::make('toCashier')
            ->label('الكاشير')
            ->icon('heroicon-o-computer-desktop')
            ->labeledFrom('md')
            ->color('primary')
            ->url(route('orders.index'))
            ->authorize('pos.access');
    }

    public function openDayAction(): Action
    {
        return Action::make('openDay')
            ->label('فتح اليوم')
            ->icon('heroicon-o-lock-open')
            ->labeledFrom('md')
            ->color('success')
            ->authorize('inventory.toggle_day')
            ->visible(fn (): bool => app(InventoryDailyAggregationService::class)->dayStatus() === null)
            ->action(function () {
                $isDayClosed = app(InventoryDailyAggregationService::class)->dayStatus() === null;
                if (! $isDayClosed) {
                    Notification::make()
                        ->title('خطأ')
                        ->body('اليوم مفتوح بالفعل.')
                        ->danger()
                        ->send();

                    return;
                }
                app(InventoryDailyAggregationService::class)->openDay();
            });
    }

    public function closeDayAction(): Action
    {
        return Action::make('closeDay')
            ->label('إغلاق اليوم')
            ->icon('heroicon-o-lock-closed')
            ->labeledFrom('md')
            ->color('danger')
            ->authorize('inventory.toggle_day')
            ->visible(fn (): bool => app(InventoryDailyAggregationService::class)->dayStatus() !== null)
            ->action(function () {
                try {
                    $isDayClosed = app(InventoryDailyAggregationService::class)->dayStatus() === null;
                    if ($isDayClosed) {
                        throw new Exception('اليوم مغلق بالفعل.');
                    }
                    app(InventoryDailyAggregationService::class)->closeDay();
                } catch (Exception $e) {
                    Notification::make()
                        ->title('خطأ')
                        ->body('حدث خطأ أثناء إغلاق اليوم: '.$e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public function render()
    {
        return view('livewire.global-actions');
    }
}
