@php
    use App\Enums\SettingKey;
    use Illuminate\Support\Facades\Storage;

    $receiptFooter = setting(SettingKey::RECEIPT_FOOTER);
    $receiptPayment = $receiptPayment ?? \App\Orders\ReceiptPayment::forOrder($order);
    $receiptView = $receiptView ?? \App\Orders\ReceiptView::forOrder($order);
    $hasExternalOrders = count($receiptView['external_orders'] ?? []) > 0;

    $qrLogoPath =
        setting(SettingKey::RESTAURANT_QR_LOGO) !== '' ? Storage::disk('public')->path(setting(SettingKey::RESTAURANT_QR_LOGO)) : null;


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
    <title>Receipt Footer</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            color: black;
        }

        body {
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
