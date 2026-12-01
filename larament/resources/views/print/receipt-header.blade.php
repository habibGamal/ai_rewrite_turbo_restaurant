@php
    use App\Enums\SettingKey;
    use Illuminate\Support\Facades\Storage;

    $display = $order->display();

    $logoPath =
        setting(SettingKey::RESTAURANT_PRINT_LOGO) !== ''
            ? Storage::disk('public')->path(setting(SettingKey::RESTAURANT_PRINT_LOGO))
            : null;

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
@endphp

<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt Header</title>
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
            padding-left: 20px;
            padding-right: 20px;
            width: 572px;
            direction: rtl;
        }

        .receipt {
            width: 100%;
        }

        .receipt>* {}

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
            /* margin: 16px 0; */
        }

        th,
        td {
            border: 1px solid black;
            padding: 8px;
            text-align: center;
            word-break: break-word;
            font-size: 20px;
        }

        th {
            background-color: #f0f0f0;
            font-weight: bold;
        }

        .product-cell {
            text-align: right;
            width: 150px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }

        .number-cell {
            max-width: 80px;
            font-size: 18px;
            overflow: hidden;
            text-overflow: ellipsis;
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

        <p>الكاشير : {{ $order->user?->email }}</p>
        <p>تاريخ الطلب : {{ $orderDate }}</p>
        <p>تاريخ الطباعة : {{ $printDate }}</p>
        <p>نوع الطلب : {{ $display->label }} </p>

        {{-- Conditional fields based on order type --}}
        @if ($display->showTable && $order->dine_table_number)
            <p>طاولة رقم {{ $order->dine_table_number }}</p>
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

        <table>
            <thead>
                <tr>
                    <th>المنتج</th>
                    <th>الكمية</th>
                    <th>السعر</th>
                    <th>الاجمالي</th>
                    <th>الخصم</th>
                    <th>الصافي</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($items as $item)
                    @php
                        $itemSubtotal = $receiptView['restaurant_lines'][$item->id]['subtotal'];
                        $itemDiscount = $receiptView['restaurant_lines'][$item->id]['discount'];
                        $itemTotal = $receiptView['restaurant_lines'][$item->id]['total'];
                    @endphp
                    <tr>
                        <td class="product-cell">{{ $item->product->name }}</td>
                        <td class="number-cell">{{ $item->quantity }}</td>
                        <td class="number-cell">{{ number_format($item->price, 2) }}</td>
                        <td class="number-cell">{{ number_format($itemSubtotal, 2) }}</td>
                        <td class="number-cell" style="text-align: left; padding-right: 20px;">
                            @if ($item->item_discount_type === 'percent' && $item->item_discount_percent)
                                ({{ number_format($item->item_discount_percent, 0) }}%)
                            @endif
                            {{ number_format($itemDiscount, 2) }}
                        </td>

                        <td class="number-cell" style="background-color: #f9f9f9;">
                            {{ number_format($itemTotal, 2) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</body>

</html>
