<?php

namespace App\Modules\WebOrders\Filament\Exports;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Orders\PaymentMethodCatalog;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class WebOrdersExporter extends Exporter
{
    protected static ?string $model = Order::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('order_number')
                ->label('رقم الطلب'),

            ExportColumn::make('status')
                ->label('الحالة')
                ->formatStateUsing(fn ($state) => $state instanceof OrderStatus ? $state->label() : $state),

            ExportColumn::make('customer_name')
                ->label('العميل')
                ->state(function ($record) {
                    return $record->customer?->name ?? 'غير محدد';
                }),

            ExportColumn::make('customer_phone')
                ->label('رقم الهاتف')
                ->state(function ($record) {
                    return $record->customer?->phone ?? 'غير محدد';
                }),

            ExportColumn::make('driver_name')
                ->label('السائق')
                ->state(function ($record) {
                    return $record->driver?->name ?? 'غير محدد';
                }),

            ExportColumn::make('sub_total')
                ->label('المجموع الفرعي (جنيه)')
                ->formatStateUsing(fn ($state) => number_format($state ?? 0, 2)),

            ExportColumn::make('tax')
                ->label('الضريبة (جنيه)')
                ->formatStateUsing(fn ($state) => number_format($state ?? 0, 2)),

            ExportColumn::make('service')
                ->label('الخدمة (جنيه)')
                ->formatStateUsing(fn ($state) => number_format($state ?? 0, 2)),

            ExportColumn::make('discount')
                ->label('الخصم (جنيه)')
                ->formatStateUsing(fn ($state) => number_format($state ?? 0, 2)),

            ExportColumn::make('total')
                ->label('الإجمالي (جنيه)')
                ->formatStateUsing(fn ($state) => number_format($state ?? 0, 2)),

            ExportColumn::make('profit')
                ->label('الربح (جنيه)')
                ->formatStateUsing(fn ($state) => number_format($state ?? 0, 2)),

            ExportColumn::make('payment_methods')
                ->label('طرق الدفع')
                ->state(function ($record) {
                    $methods = $record->payments
                        ->pluck('method')
                        ->map(fn ($method) => PaymentMethod::tryFrom((string) $method)?->label() ?? app(PaymentMethodCatalog::class)->labelFor((string) $method))
                        ->unique()
                        ->implode(', ');

                    return $methods ?: 'غير محدد';
                }),

            ExportColumn::make('cash_amount')
                ->label('مدفوع كاش (جنيه)')
                ->state(function ($record) {
                    $amount = $record->payments
                        ->filter(fn ($payment) => (string) $payment->method === 'cash')
                        ->sum('amount');

                    return number_format($amount, 2);
                }),

            ExportColumn::make('card_amount')
                ->label('مدفوع فيزا (جنيه)')
                ->state(function ($record) {
                    $amount = $record->payments
                        ->filter(fn ($payment) => (string) $payment->method === 'card')
                        ->sum('amount');

                    return number_format($amount, 2);
                }),

            ExportColumn::make('employee_name')
                ->label('الموظف')
                ->state(function ($record) {
                    return $record->user?->name ?? 'غير محدد';
                }),

            ExportColumn::make('created_at')
                ->label('وقت الإنشاء')
                ->formatStateUsing(fn ($state) => $state?->format('d/m/Y H:i:s') ?? ''),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم إكمال تصدير أوردرات الويب وتم تصدير '.number_format($export->successful_rows).' '.($export->successful_rows == 1 ? 'أوردر' : 'أوردر').'.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' فشل في تصدير '.number_format($failedRowsCount).' '.($failedRowsCount == 1 ? 'أوردر' : 'أوردر').'.';
        }

        return $body;
    }
}
