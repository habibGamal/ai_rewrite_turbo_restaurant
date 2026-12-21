<x-filament-panels::page>
    <div class="space-y-6" wire:poll.5s="refreshStatus">
        @if ($error !== null)
            <x-filament::section>
                <div class="flex items-center gap-3 text-danger-600 dark:text-danger-400">
                    <x-heroicon-m-exclamation-triangle class="w-5 h-5" />
                    <span class="font-semibold">{{ $error }}</span>
                </div>
            </x-filament::section>
        @else
            @php
                $backup = $this->backup();
                $lastFull = $backup['last_full'] ?? null;
                $upload = $backup['current_upload'] ?? null;
                $fullUpload = $backup['full_upload'] ?? null;
                $verify = $status['last_verify'] ?? null;
                $connected = (bool) ($status['connected'] ?? false);
            @endphp

            <x-filament::section heading="البرنامج والاتصال">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">إصدار البرنامج</div>
                        <div class="text-sm font-semibold" dir="ltr">{{ $status['agent_version'] ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">الاتصال بخادم الإدارة</div>
                        <x-filament::badge :color="$connected ? 'success' : 'danger'">
                            {{ $connected ? 'متصل' : 'غير متصل' }}
                        </x-filament::badge>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">الخادم</div>
                        <div class="text-sm" dir="ltr">{{ $status['server_url'] ?? '—' }}</div>
                    </div>
                </div>
            </x-filament::section>

            <x-filament::section heading="حالة النسخ">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">النسخ الاحتياطي</div>
                        <x-filament::badge :color="$this->stateColor()">
                            {{ ($backup['enabled'] ?? false) ? 'مفعّل' : 'غير مفعّل' }} — {{ $this->stateLabel() }}
                        </x-filament::badge>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">الفاصل بين الرفعات</div>
                        <div class="text-sm font-semibold">
                            {{ isset($backup['interval_minutes']) ? $backup['interval_minutes'].' دقيقة' : '—' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">آخر قطعة مؤكدة</div>
                        <div class="text-sm font-semibold">
                            @if (isset($backup['last_confirmed_seq']))
                                #{{ $backup['last_confirmed_seq'] }} — {{ $this->ago($backup['last_confirmed_at'] ?? null) }}
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">القطع المنتظرة</div>
                        <div class="text-sm font-semibold">
                            {{ (int) ($backup['waiting_pieces'] ?? 0) }}
                            @if ((int) ($backup['waiting_pieces'] ?? 0) > 0)
                                (أقدمها منذ {{ (int) ($backup['oldest_waiting_minutes'] ?? 0) }} دقيقة)
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">آخر نسخة كاملة</div>
                        <div class="text-sm font-semibold">
                            @if (is_array($lastFull))
                                {{ $this->at($lastFull['made_at'] ?? null) }} — {{ $this->size($lastFull['size'] ?? null) }}
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">النسخة الكاملة التالية</div>
                        <div class="text-sm font-semibold">{{ $this->at($backup['next_full_at'] ?? null) }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">الرفع الجاري</div>
                        <div class="text-sm font-semibold">
                            @if (is_array($upload))
                                قطعة #{{ $upload['seq'] ?? '' }}: {{ (int) ($upload['percent'] ?? 0) }}%
                            @elseif (is_array($fullUpload))
                                نسخة كاملة: {{ (int) ($fullUpload['percent'] ?? 0) }}%
                            @else
                                لا يوجد رفع حالياً
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">آخر فحص ليلي</div>
                        <div class="text-sm font-semibold">
                            @if (is_array($verify))
                                {{ $this->at($verify['at'] ?? null) }} — {{ $this->verifyLabel($verify['status'] ?? null) }}
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 mb-1">آخر خطأ</div>
                        <div class="text-sm font-semibold text-danger-600 dark:text-danger-400">
                            {{ $backup['last_error'] ?? '—' }}
                        </div>
                    </div>
                </div>
            </x-filament::section>
        @endif

        <p class="text-sm text-gray-500 dark:text-gray-400">
            استعادة النسخة لا تتم من هذه الصفحة، وإنما من نظام الإدارة (manage_operations).
        </p>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
