<?php

namespace App\Enums;

/**
 * What a queued history import run does; each case is one mode of
 * `pos:import-history`.
 */
enum HistoryImportAction: string
{
    case DRY_RUN = 'dry_run';
    case IMPORT = 'import';
    case ROLLBACK = 'rollback';
    case PUSH = 'push';

    public function label(): string
    {
        return match ($this) {
            self::DRY_RUN => 'فحص تجريبي',
            self::IMPORT => 'استيراد',
            self::ROLLBACK => 'تراجع عن استيراد',
            self::PUSH => 'إرسال إلى المنصة',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::DRY_RUN => 'info',
            self::IMPORT => 'primary',
            self::ROLLBACK => 'warning',
            self::PUSH => 'gray',
        };
    }
}
