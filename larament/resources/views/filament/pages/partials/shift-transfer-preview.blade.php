@php
    /** @var array<string, mixed> $preview */
    $catalog = app(\App\Orders\PaymentMethodCatalog::class);
    $money = fn ($value): string => $value === null ? '—' : number_format((float) $value, 2);
    $methods = collect([$preview['before']['source'] ?? null, $preview['before']['target'] ?? null, $preview['after']['source'], $preview['after']['target']])
        ->filter()
        ->flatMap(fn (array $side): array => array_keys($side['payments']))
        ->unique()
        ->values();

    $rows = [
        'عدد الطلبات' => fn (array $s) => $s['orders_count'],
        'الطلبات المكتملة' => fn (array $s) => $s['completed_count'],
        'مبيعات الطلبات المكتملة' => fn (array $s) => $money($s['sales']),
    ];
    foreach ($methods as $method) {
        $rows['مدفوعات: '.$catalog->labelFor($method)] = fn (array $s) => $money($s['payments'][$method] ?? 0);
    }
    $rows += [
        'إجمالي المدفوعات' => fn (array $s) => $money($s['payments_total']),
        'المصروفات' => fn (array $s) => $money($s['expenses']),
        'الإيرادات' => fn (array $s) => $money($s['revenues']),
        'المرتجعات المدفوعة' => fn (array $s) => $money($s['refunds']),
        'رصيد البداية' => fn (array $s) => $money($s['start_cash']),
        'النقدية المتوقعة' => fn (array $s) => $money($s['expected_cash']),
        'النقدية الفعلية' => fn (array $s) => $money($s['real_cash']),
        'العجز (+) أو الزيادة (−)' => fn (array $s) => $money($s['losses']),
    ];

    $sides = [
        ['title' => $sourceTitle.' — قبل', 'data' => $preview['before']['source']],
        ['title' => $sourceTitle.' — بعد', 'data' => $preview['after']['source']],
        ['title' => $targetTitle.' — بعد', 'data' => $preview['after']['target']],
    ];
    if ($preview['before']['target'] !== null) {
        array_splice($sides, 2, 0, [['title' => $targetTitle.' — قبل', 'data' => $preview['before']['target']]]);
    }
@endphp

<x-filament::section heading="معاينة العملية" description="لم يُغيَّر شيء بعد. هذه الأرقام نتيجة تنفيذ العملية داخل معاملة تُلغى.">
    <div class="space-y-4">
        @foreach ($preview['warnings'] as $warning)
            <div class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">{{ $warning }}</div>
        @endforeach

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b text-start">
                        <th class="p-2 text-start">البند</th>
                        @foreach ($sides as $side)
                            <th class="p-2 text-start">{{ $side['title'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $label => $value)
                        <tr class="border-b">
                            <td class="p-2 font-medium">{{ $label }}</td>
                            @foreach ($sides as $side)
                                <td class="p-2">{{ $value($side['data']) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if (in_array($preview['stock']['status'] ?? 'none', ['split', 'moved'], true))
            @php($stock = $preview['stock'])
            <div class="rounded-lg border p-3 text-sm">
                <strong>المخزون:</strong>
                <span class="mx-1">من {{ implode('، ', $stock['from']) }} ← إلى {{ $stock['to'] }}</span>
                <span class="mx-1">حركات مخزون أُعيد تأريخها: {{ $stock['movements'] }}</span>
                <span class="mx-1">مستندات مخزون أُعيد تأريخها: {{ $stock['documents'] }}</span>
                <span class="mx-1">أيام أُعيد حسابها: {{ implode('، ', $stock['days']) }}</span>
            </div>
        @endif

        @if ($preview['renumbered'])
            <div class="text-sm">
                <strong>أرقام الطلبات التي ستتغير:</strong>
                @foreach ($preview['renumbered'] as $change)
                    <span class="mx-1">#{{ $change['from'] }} ← #{{ $change['to'] }}</span>
                @endforeach
            </div>
        @endif
    </div>
</x-filament::section>
