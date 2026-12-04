@php
    /** @var \App\Models\HistoryImportRun $run */
    $summary = $run->summary ?? [];
    $result = $run->result ?? [];
    $counts = $result['counts'] ?? null;
    $statusLabel = $run->isStale() ? 'متوقفة' : $run->status->label();
@endphp

<div class="space-y-6 text-sm">
    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
        <div><strong>الحالة:</strong> {{ $statusLabel }}@if ($run->phaseLabel()) ({{ $run->phaseLabel() }})@endif</div>
        @if ($run->original_name)
            <div><strong>الملف:</strong> {{ $run->original_name }}</div>
        @endif
        @if ($run->import_run_id)
            <div><strong>معرف التشغيل:</strong> <span dir="ltr">{{ $run->import_run_id }}</span></div>
        @endif
        @if ($run->action->value === 'dry_run' || $run->action->value === 'import')
            <div><strong>إنشاء الأصناف غير المطابقة:</strong> {{ $run->option('create_missing') ? 'نعم' : 'لا' }}</div>
        @endif
        @if ($run->message)
            <div class="sm:col-span-2"><strong>النتيجة:</strong> {{ $run->message }}</div>
        @endif
    </div>

    @if ($summary !== [])
        <div class="space-y-2">
            <h4 class="font-bold">ملخص الفحص</h4>
            <ul class="list-disc space-y-1 ps-5">
                <li>إجمالي الطلبات في الملف: {{ $summary['total_orders'] ?? 0 }} (المتكررة التي سيُتخطى استيرادها: {{ $summary['skipped_orders'] ?? 0 }})</li>
                <li>إجمالي أسطر الأصناف: {{ $summary['total_items'] ?? 0 }}</li>
                <li>العملاء الجدد: {{ $summary['new_customers'] ?? 0 }} | العملاء المطابقون مسبقًا: {{ $summary['matched_customers'] ?? 0 }}</li>
                @if (!empty($summary['date_from']) && !empty($summary['date_to']))
                    <li>النطاق الزمني: من {{ $summary['date_from'] }} إلى {{ $summary['date_to'] }}</li>
                @endif
            </ul>
        </div>

        @if (!empty($summary['sales_per_month']))
            <div class="space-y-2">
                <h4 class="font-bold">المبيعات الشهرية (للطلبات المكتملة)</h4>
                <table class="w-full text-start">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-white/10">
                            <th class="py-1 text-start">الشهر</th>
                            <th class="py-1 text-start">عدد الطلبات</th>
                            <th class="py-1 text-start">إجمالي المبيعات (ج.م)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($summary['sales_per_month'] as $month => $row)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-1">{{ $month }}</td>
                                <td class="py-1">{{ $row['orders'] ?? 0 }}</td>
                                <td class="py-1">{{ number_format((float) ($row['sales'] ?? 0), 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if (!empty($summary['live_shift_dates']))
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300">
                تحذير: توجد ورديات حية (غير مستوردة) في التواريخ التالية: {{ implode('، ', $summary['live_shift_dates']) }}
            </div>
        @endif

        @if (($summary['errors_count'] ?? 0) > 0)
            <div class="space-y-2">
                <h4 class="font-bold text-danger-600 dark:text-danger-400">الأخطاء المكتشفة ({{ $summary['errors_count'] }})</h4>
                <ul class="list-disc space-y-1 ps-5">
                    @foreach ($summary['errors'] ?? [] as $error)
                        <li>[{{ $error['sheet'] }} | صف {{ $error['row'] }} | {{ $error['column'] }}] {{ $error['message'] }}</li>
                    @endforeach
                </ul>
                @if ($summary['errors_count'] > count($summary['errors'] ?? []))
                    <p class="text-gray-500">تُعرض أول {{ count($summary['errors'] ?? []) }} أخطاء فقط؛ القائمة الكاملة في «ملف الأخطاء».</p>
                @endif
            </div>
        @endif

        @if (($summary['unmatched_count'] ?? 0) > 0)
            <div class="space-y-2">
                <h4 class="font-bold {{ !empty($summary['create_missing']) ? 'text-warning-600 dark:text-warning-400' : 'text-danger-600 dark:text-danger-400' }}">
                    @if (!empty($summary['create_missing']))
                        أصناف ستُنشأ غير مفعّلة ({{ $summary['unmatched_count'] }})
                    @else
                        الأصناف غير المطابقة ({{ $summary['unmatched_count'] }})
                    @endif
                </h4>
                <ul class="list-disc space-y-1 ps-5">
                    @foreach ($summary['unmatched'] ?? [] as $item)
                        <li>
                            {{ $item['old_name'] }} | السطور: {{ $item['line_count'] }} | المبيعات: {{ number_format((float) $item['sales_sum'], 2) }} ج.م
                            | أقرب الأصناف: {{ !empty($item['suggestions']) ? implode('، ', $item['suggestions']) : 'لا توجد اقتراحات' }}
                        </li>
                    @endforeach
                </ul>
                @if ($summary['unmatched_count'] > count($summary['unmatched'] ?? []))
                    <p class="text-gray-500">تُعرض أول {{ count($summary['unmatched'] ?? []) }} أصناف فقط؛ القائمة الكاملة في ملف «الأصناف غير المطابقة».</p>
                @endif
            </div>
        @endif
    @endif

    @if (is_array($counts))
        <div class="space-y-2">
            <h4 class="font-bold">نتيجة الاستيراد</h4>
            <ul class="list-disc space-y-1 ps-5">
                <li>الطلبات المستوردة: {{ $counts['orders'] ?? 0 }} | المتخطاة (موجودة مسبقًا): {{ $counts['skipped_orders'] ?? 0 }}</li>
                <li>الأصناف: {{ $counts['items'] ?? 0 }} | المدفوعات: {{ $counts['payments'] ?? 0 }} | الورديات المنشأة: {{ $counts['shifts'] ?? 0 }}</li>
                <li>العملاء الجدد: {{ $counts['created_customers'] ?? 0 }} | العملاء المطابقون: {{ $counts['matched_customers'] ?? 0 }}</li>
                @if (($counts['created_products'] ?? 0) > 0)
                    <li>الأصناف المنشأة (غير مفعّلة): {{ $counts['created_products'] }}</li>
                @endif
            </ul>
        </div>
    @elseif ($run->action->value === 'rollback' && $result !== [])
        <ul class="list-disc space-y-1 ps-5">
            <li>الورديات المحذوفة: {{ $result['deleted_shifts'] ?? 0 }} | الطلبات المحذوفة: {{ $result['deleted_orders'] ?? 0 }} | العملاء المحذوفون: {{ $result['deleted_customers'] ?? 0 }}</li>
            <li>الأصناف المحذوفة: {{ $result['deleted_products'] ?? 0 }}@if (!empty($result['deleted_category'])) | تم حذف تصنيف «{{ \App\Services\HistoryImport\HistoryImportHelper::LEGACY_CATEGORY }}»@endif</li>
        </ul>
    @endif
</div>
