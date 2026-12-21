@php
    use App\Enums\SettingKey;
    use Illuminate\Support\Facades\Storage;

    $display = $order->display();
    $receiptPayment = $receiptPayment ?? \App\Orders\ReceiptPayment::forOrder($order);
    $receiptView = $receiptView ?? \App\Orders\ReceiptView::forOrder($order);
    $hasExternalOrders = count($receiptView['external_orders'] ?? []) > 0;

    $receiptFooter = setting(SettingKey::RECEIPT_FOOTER);
    $logoPath =
        setting(SettingKey::RESTAURANT_PRINT_LOGO) !== ''
        ? Storage::disk('public')->path(setting(SettingKey::RESTAURANT_PRINT_LOGO))
        : null;
    $qrLogoPath =
        setting(SettingKey::RESTAURANT_QR_LOGO) !== '' ? Storage::disk('public')->path(setting(SettingKey::RESTAURANT_QR_LOGO)) : null;

    // Format dates
    $orderDate = $order->created_at->setTimezone('Africa/Cairo')->format('d/m/Y H:i:s');
    $printDate = now()->setTimezone('Africa/Cairo')->format('d/m/Y H:i:s');

    // Convert image to data URI
    $imgToDataUri = function ($imagePath) {
        if (!file_exists($imagePath)) {
            return '';
        }
        $imageData = file_get_contents($imagePath);
        $base64 = base64_encode($imageData);
        $mimeType = mime_content_type($imagePath);
        return "data:{$mimeType};base64,{$base64}";
    };
    $footerLogo = $imgToDataUri(public_path('images/turbo.png'));
@endphp

<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt</title>
    <style>
        /* @import url('https://fonts.googleapis.com/css2?family=Amiri:wght@400;700&family=Cairo:wght@400;700&display=swap'); */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            color: black;
        }

        body {
            /* font-family: sans-serif; */
            font-family: "Droid Sans Arabic", serif;
            direction: rtl;
            font-size: 22px;
            font-weight: bold;
            line-height: 1.4;
            color: black;
            background: white;
            padding: 20px;
            width: 572px;
            direction: rtl;
        }

        .receipt {
            width: 100%;
            space-y: 16px;
        }

        .receipt>* {
            margin-bottom: 16px;
        }

        .logo {
            display: block;
            margin: 0 auto;
            width: 200px;
            max-width: 50mm;
        }

        .order-number {
            font-size: 48px;
            text-align: center;
            font-weight: bold;
        }

        .center {
            text-align: center;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            border: 2px solid black;
            margin: 16px 0;
        }

        th,
        td {
            border: 1px solid black;
            padding: 8px;
            text-align: center;
            word-break: normal;
            font-size: 20px;
        }

        th {
            background-color: #f0f0f0;
            font-weight: bold;
        }

        .product-cell {
            text-align: right;
            max-width: 200px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }

        .number-cell {
            font-size: 20px;
            white-space: nowrap;
        }

        .reference {
            text-align: center;
            margin-top: 20px;
        }

        .footer-text {
            white-space: pre-line;
            text-align: center;
        }

        .turbo-logo {
            display: block;
            margin: 20px auto;
            width: 200px;
            max-width: 50mm;
        }

        .footer-logos {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 20px;
            margin: 20px auto;
            text-align: center;
        }

        .footer-logos img {
            width: 150px;
            max-width: 40mm;
        }

        .company-info {
            text-align: center;
            font-size: 18px;
        }
    </style>
</head>

<body>
    <div class="receipt">
        @if ($logoPath)
            <img class="logo" src="{{ $imgToDataUri($logoPath) }}" alt="Logo" />
        @elseif($name = setting(SettingKey::RESTAURANT_NAME))
            <h1 style="text-align: center;">{{ $name }}</h1>
        @else
            <h1>-- TURBO --</h1>
        @endif

        <p class="order-number">{{ \App\Orders\ReceiptView::orderHeading($order) }}</p>

        <p>الكابتن : {{ $order->user?->email }}</p>
        <p>الكاشير : {{ auth()->user()?->email ?? $order->user?->email }}</p>
        <p>تاريخ الطلب : {{ $orderDate }}</p>
        <p>تاريخ الطباعة : {{ $printDate }}</p>
        <p>نوع الطلب : {{ $display->label }} </p>

        {{-- Conditional fields based on order type --}}
        @if ($display->showTable && $order->dine_table_number)
            <p>طاولة رقم {{ $order->dine_table_number }}</p>
        @endif

        @if ((int) $order->guests_count > 0)
            <p>عدد الأفراد : {{ (int) $order->guests_count }}</p>
        @endif

        {{-- Takeaway: show customer name and phone --}}
        @if ($display->showCustomer && $order->customer && ! $display->showAddress && ! $display->showDriver)
            <p>اسم العميل : {{ $order->customer?->name ?? '-' }}</p>
            <p>رقم الهاتف : {{ $order->customer?->phone ?? '-' }}</p>
        @endif

        {{-- Delivery: show phone, name, address, driver --}}
        @if ($display->showAddress || $display->showDriver)
            <p>رقم الهاتف : {{ $order->customer?->phone ?? '-' }}</p>
            <p>اسم العميل : {{ $order->customer?->name ?? '-' }}</p>
            @if ($display->showAddress)
                <p>العنوان : {{ $order->customer?->address ?? '-' }}</p>
            @endif
            @if ($display->showDriver)
                <p>السائق : {{ $order->driver?->name ?? '-' }}</p>
            @endif
        @endif

        @include('print.receipt-lines-table', ['items' => $order->items])

        @include('print.receipt-charges')

        <table>
            <tbody>
                <tr>
                    <td>اجمالي الطلب</td>
                    <td class="number-cell">{{ receipt_number($order->sub_total) }}</td>
                </tr>
                <tr>
                    <td>الخصم</td>
                    <td class="number-cell">{{ receipt_number($order->discount) }}</td>
                </tr>
                @if ((float) $order->service != 0)
                    <tr>
                        <td>الخدمة</td>
                        <td class="number-cell">{{ receipt_number($order->service) }}</td>
                    </tr>
                @endif
                @foreach (collect($receiptView['tax_lines'] ?? [])->filter(fn ($taxLine) => (float) $taxLine['amount'] != 0) as $taxLine)
                    <tr>
                        <td>{{ $taxLine['label'] }}</td>
                        <td class="number-cell">{{ receipt_number($taxLine['amount']) }}</td>
                    </tr>
                @endforeach
                @if ((float) $order->equipment_total > 0)
                    <tr>
                        <td>المعدات</td>
                        <td class="number-cell">{{ receipt_number($order->equipment_total) }}</td>
                    </tr>
                @endif
                @if ((float) $order->fees_total > 0)
                    <tr>
                        <td>رسوم إضافية</td>
                        <td class="number-cell">{{ receipt_number($order->fees_total) }}</td>
                    </tr>
                @endif
                <tr>
                    <td>الاجمالي النهائي</td>
                    <td class="number-cell">{{ receipt_number($receiptView['restaurant_total']) }}</td>
                </tr>
                @if ($receiptPayment->partial)
                    <tr>
                        <td>المدفوع</td>
                        <td class="number-cell">{{ receipt_number($receiptPayment->paid) }}</td>
                    </tr>
                    <tr>
                        <td>المتبقي</td>
                        <td class="number-cell">{{ receipt_number($receiptPayment->remaining) }}</td>
                    </tr>
                @endif
                @if (! $hasExternalOrders)
                    @include('print.receipt-payment-rows', ['receiptPayment' => $receiptPayment])
                @endif
            </tbody>
        </table>

        @include('print.receipt-external')
        @if ($hasExternalOrders && $receiptPayment->showPaymentMethods && (count($receiptPayment->methods) > 0 || $receiptPayment->unpaid))
            <table>
                <tbody>
                    @include('print.receipt-payment-rows', ['receiptPayment' => $receiptPayment])
                </tbody>
            </table>
        @endif
        @include('print.receipt-reference')
        @if ($order->order_notes)
            <p>{{ $order->order_notes }}</p>
        @endif
        <p class="footer-text">{{ $receiptFooter }}</p>

        <div class="footer-logos">
            @if ($qrLogoPath)
                <img src="{{ $imgToDataUri($qrLogoPath) }}" alt="Restaurant QR Logo" />
            @else
                <img src="{{ $footerLogo }}" alt="Turbo Logo" />
            @endif
        </div>

        <p class="company-info">Turbo Software Space</p>
        <p class="center">{{ $printDate }}</p>
    </div>
</body>

</html>
