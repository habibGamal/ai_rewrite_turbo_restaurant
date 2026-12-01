@if ($receiptPayment->showPaymentMethods)
    @if (count($receiptPayment->methods) > 0)
        @foreach ($receiptPayment->methods as $paymentMethod)
            <tr>
                <td>{{ $paymentMethod['label'] }}</td>
                <td class="number-cell">{{ number_format($paymentMethod['amount'], 2) }}</td>
            </tr>
        @endforeach
    @elseif ($receiptPayment->unpaid)
        <tr>
            <td colspan="2">غير مدفوع</td>
        </tr>
    @endif
@endif
