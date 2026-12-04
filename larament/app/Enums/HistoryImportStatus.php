<?php

namespace App\Enums;

enum HistoryImportStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => 'في الانتظار',
            self::RUNNING => 'قيد التنفيذ',
            self::SUCCEEDED => 'نجحت',
            self::FAILED => 'فشلت',
            self::CANCELLED => 'أُلغيت',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QUEUED => 'gray',
            self::RUNNING => 'info',
            self::SUCCEEDED => 'success',
            self::FAILED => 'danger',
            self::CANCELLED => 'warning',
        };
    }

    public function isActive(): bool
    {
        return $this === self::QUEUED || $this === self::RUNNING;
    }
}
