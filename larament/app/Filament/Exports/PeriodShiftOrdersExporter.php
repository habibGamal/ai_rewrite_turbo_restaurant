<?php

namespace App\Filament\Exports;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Filament\Exports\Concerns\ScopedExportPayments;
use App\Models\Order;
use App\Orders\OrderTypeCatalog;
use App\Orders\PaymentMethodCatalog;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class PeriodShiftOrdersExporter extends Exporter
{
    use ScopedExportPayments;

    protected static ?string $model = Order::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('order_number')
                ->label('رقم الطلب'),

            ExportColumn::make('shift_info')
                ->label('الشفت')
                ->state(function ($record, array $options) {
                    return $record->shift ?
                        'شفت '.$record->shift->start_at->format('d/m/Y H:i') :
                        'غير محدد';
                }),

            ExportColumn::make('status')
                ->label('الحالة')
                ->formatStateUsing(fn ($state) => $state instanceof OrderStatus ? $state->label() : $state),

            ExportColumn::make('type')
                ->label('النوع')
                ->formatStateUsing(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->label),

            ExportColumn::make('customer_name')
                ->label('العميل')
                ->state(function ($record, array $options) {
                    return $record->customer?->name ?? 'غير محدد';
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
                ->state(function ($record, array $options) {
                    $methods = self::scopedPayments($record, $options)
                        ->pluck('method')
                        ->map(fn ($method) => PaymentMethod::tryFrom((string) $method)?->label() ?? app(PaymentMethodCatalog::class)->labelFor((string) $method))
                        ->unique()
                        ->implode(', ');

                    return $methods ?: 'غير محدد';
                }),

            ExportColumn::make('cash_amount')
                ->label('مدفوع كاش (جنيه)')
                ->state(function ($record, array $options) {
                    $amount = self::scopedPayments($record, $options)
                        ->filter(fn ($payment) => (string) $payment->method === 'cash')
                        ->sum('amount');

                    return number_format($amount, 2);
                }),

            ExportColumn::make('card_amount')
                ->label('مدفوع فيزا (جنيه)')
                ->state(function ($record, array $options) {
                    $amount = self::scopedPayments($record, $options)
                        ->filter(fn ($payment) => (string) $payment->method === 'card')
                        ->sum('amount');

                    return number_format($amount, 2);
                }),

            ExportColumn::make('talabat_card_amount')
                ->label('مدفوع بطاقة طلبات (جنيه)')
                ->state(function ($record, array $options) {
                    $amount = self::scopedPayments($record, $options)
                        ->filter(fn ($payment) => (string) $payment->method === 'talabat_card')
                        ->sum('amount');

                    return number_format($amount, 2);
                }),

            ...self::scopedPaymentExportColumns(),

            ExportColumn::make('employee_name')
                ->label('الموظف')
                ->state(function ($record, array $options) {
                    return $record->user?->name ?? 'غير محدد';
                }),

            ExportColumn::make('created_at')
                ->label('وقت الإنشاء')
                ->formatStateUsing(fn ($state) => $state?->format('d/m/Y H:i:s') ?? ''),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم إكمال تصدير طلبات فترة الشفتات وتم تصدير '.number_format($export->successful_rows).' '.($export->successful_rows == 1 ? 'طلب' : 'طلب').'.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' فشل في تصدير '.number_format($failedRowsCount).' '.($failedRowsCount == 1 ? 'طلب' : 'طلب').'.';
        }

        return $body;
    }
}
