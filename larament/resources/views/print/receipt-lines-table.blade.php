{{--
    Customer receipt line items, shared by the single receipt and the split (header/items) receipt.
    Expects $items (order items) and $receiptView. Discount and net columns print only when some
    line of the order has a discount; otherwise the line total is already the net.
--}}
@php
    $showLineDiscount = collect($receiptView['restaurant_lines'] ?? [])->contains(fn ($line) => (float) $line['discount'] > 0);
@endphp
<style>
    table.receipt-lines th,
    table.receipt-lines td {
        padding: 6px 4px;
        word-break: normal;
        overflow-wrap: normal;
    }

    table.receipt-lines th {
        white-space: nowrap;
        font-size: 18px;
        padding: 6px 8px;
    }

    table.receipt-lines td.line-product {
        text-align: right;
        font-size: 20px;
    }

    table.receipt-lines td.line-number {
        white-space: nowrap;
        font-size: 20px;
        padding: 6px 10px;
        width: 1%;
    }

    table.receipt-lines td.line-net {
        background-color: #f9f9f9;
    }

    table.receipt-lines .line-percent {
        display: block;
        font-size: 16px;
    }
</style>
<table class="receipt-lines">
    <thead>
        <tr>
            <th>المنتج</th>
            <th>الكمية</th>
            <th>السعر</th>
            @if ($showLineDiscount)
                <th>الخصم</th>
                <th>الصافي</th>
            @else
                <th>الإجمالي</th>
            @endif
        </tr>
    </thead>
    <tbody>
        @foreach ($items as $item)
            @php($line = $receiptView['restaurant_lines'][$item->id])
            <tr>
                <td class="line-product">{{ $item->product->name }}</td>
                <td class="line-number">{{ (float) $line['quantity'] }}</td>
                <td class="line-number">{{ receipt_number($line['price']) }}</td>
                @if ($showLineDiscount)
                    <td class="line-number">
                        @if ($item->item_discount_type === 'percent' && $item->item_discount_percent)
                            <span class="line-percent">({{ receipt_number($item->item_discount_percent) }}%)</span>
                        @endif
                        {{ receipt_number($line['discount']) }}
                    </td>
                @endif
                <td class="line-number line-net">{{ receipt_number($line['total']) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
