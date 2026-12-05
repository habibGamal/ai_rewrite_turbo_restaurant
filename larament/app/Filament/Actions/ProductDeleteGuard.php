<?php

namespace App\Filament\Actions;

use App\Models\Product;
use App\Support\ProductDeletionGuard;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Product delete actions that refuse a product with sales or stock history
 * (ProductDeletionGuard) with a notification, instead of letting the model
 * guard throw a server error.
 */
class ProductDeleteGuard
{
    public static function delete(?DeleteAction $action = null): DeleteAction
    {
        return ($action ?? DeleteAction::make())
            ->modalDescription('يُحذف المنتج نهائياً. المنتج الذي له مبيعات أو حركة مخزون لا يُحذف، وإنما يُوقَف بجعله غير نشط.')
            ->before(function (DeleteAction $action, Product $record): void {
                $guard = app(ProductDeletionGuard::class);
                $usages = $guard->usages($record);

                if ($usages === []) {
                    return;
                }

                Notification::make()
                    ->title('تعذّر حذف المنتج')
                    ->body($guard->message($record, $usages))
                    ->danger()
                    ->persistent()
                    ->send();

                $action->cancel();
            });
    }

    public static function bulk(?DeleteBulkAction $action = null): DeleteBulkAction
    {
        return ($action ?? DeleteBulkAction::make())
            ->modalDescription('تُحذف المنتجات المحددة نهائياً. المنتجات التي لها مبيعات أو حركة مخزون لا تُحذف، وإنما تُوقَف بجعلها غير نشطة.')
            ->before(function (DeleteBulkAction $action, Collection $records): void {
                $guard = app(ProductDeletionGuard::class);
                $blocked = $records->filter(fn (Product $product): bool => ! $guard->canDelete($product));

                if ($blocked->isEmpty()) {
                    return;
                }

                Notification::make()
                    ->title('تعذّر حذف المنتجات')
                    ->body('لم يُحذف أي منتج، لأن هذه المنتجات لها مبيعات أو حركة مخزون: '
                        .$blocked->pluck('name')->take(10)->implode('، ')
                        .($blocked->count() > 10 ? ' و'.($blocked->count() - 10).' غيرها' : '')
                        .'. ألغِ تحديدها أو أوقِفها بجعلها غير نشطة.')
                    ->danger()
                    ->persistent()
                    ->send();

                $action->cancel();
            });
    }
}
