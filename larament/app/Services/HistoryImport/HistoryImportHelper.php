<?php

namespace App\Services\HistoryImport;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Ramsey\Uuid\Uuid;
use Throwable;

final class HistoryImportHelper
{
    /**
     * Fixed UUID v5 namespace for all history import deterministic UUIDs.
     */
    public const UUID_NAMESPACE = '8b5c2d94-6a3e-4f1a-9c7b-3d2e1f0a8b5c';

    public const TIMEZONE = 'Africa/Cairo';

    public const LEGACY_CATEGORY = 'أصناف النظام السابق';

    public const SHEET_INSTRUCTIONS = 'تعليمات';

    public const SHEET_CUSTOMERS = 'العملاء';

    public const SHEET_ORDERS = 'الطلبات';

    public const SHEET_ITEMS = 'أصناف الطلبات';

    public const SHEET_MAPPING = 'مطابقة الأصناف';

    public static function orderUuid(string $oldOrderNumber): string
    {
        return Uuid::uuid5(self::UUID_NAMESPACE, 'history-order:'.trim($oldOrderNumber))->toString();
    }

    public static function itemUuid(string $oldOrderNumber, int $lineIndex): string
    {
        return Uuid::uuid5(self::UUID_NAMESPACE, 'history-item:'.trim($oldOrderNumber).':'.$lineIndex)->toString();
    }

    public static function shiftUuid(string $businessDate): string
    {
        return Uuid::uuid5(self::UUID_NAMESPACE, 'history-shift:'.$businessDate)->toString();
    }

    public static function normalizeHeader(string $header): string
    {
        $trimmed = trim($header);
        $withoutStar = preg_replace('/\s*\*\s*$/u', '', $trimmed) ?? $trimmed;

        return preg_replace('/\s+/u', ' ', trim($withoutStar)) ?? trim($withoutStar);
    }

    public static function toLatinDigits(string $value): string
    {
        $arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٫'];
        $latin = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.'];

        return str_replace($arabic, $latin, $value);
    }

    public static function normalizeArabic(string $value): string
    {
        $value = trim($value);
        // Strip Arabic tashkeel (harakat) and tatweel.
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = str_replace(['أ', 'إ', 'آ'], 'ا', $value);
        $value = str_replace('ة', 'ه', $value);
        $value = str_replace('ى', 'ي', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value), 'UTF-8');
    }

    public static function scalarToString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (floor($value) === $value && abs($value) < 1e15) {
                return sprintf('%.0f', $value);
            }

            return (string) $value;
        }

        $str = trim((string) $value);

        return $str === '' ? null : $str;
    }

    /**
     * Normalize phone: Arabic digits -> Latin, digits only, length 7..20.
     *
     * @return array{ok: bool, value: ?string}
     */
    public static function parsePhone(mixed $raw): array
    {
        $str = self::scalarToString($raw);
        if ($str === null) {
            return ['ok' => true, 'value' => null];
        }

        $latin = self::toLatinDigits($str);
        $digits = preg_replace('/\D+/', '', $latin) ?? '';
        $len = strlen($digits);

        if ($len < 7 || $len > 20) {
            return ['ok' => false, 'value' => null];
        }

        return ['ok' => true, 'value' => $digits];
    }

    /**
     * Parse a decimal number (supports Arabic-Indic digits).
     */
    public static function parseNumber(mixed $raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        $latin = self::toLatinDigits($str);
        $latin = str_replace([',', '٬', ' '], '', $latin);

        if (! is_numeric($latin)) {
            return null;
        }

        return (float) $latin;
    }

    /**
     * Parse order date from YYYY-MM-DD HH:MM (or HH:MM:SS) or Excel serial date in Africa/Cairo.
     */
    public static function parseCairoDateTime(mixed $raw): ?Carbon
    {
        if ($raw === null) {
            return null;
        }

        if ($raw instanceof CarbonInterface) {
            return Carbon::instance($raw)->setTimezone(self::TIMEZONE);
        }

        if (is_int($raw) || is_float($raw)) {
            $num = (float) $raw;
            if ($num < 1 || $num > 2958465) {
                return null;
            }

            try {
                $dt = ExcelDate::excelToDateTimeObject($num);

                return Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), self::TIMEZONE) ?: null;
            } catch (Throwable) {
                return null;
            }
        }

        $str = trim(self::toLatinDigits((string) $raw));
        if ($str === '') {
            return null;
        }

        if (is_numeric($str)) {
            $num = (float) $str;
            if ($num >= 1 && $num <= 2958465) {
                try {
                    $dt = ExcelDate::excelToDateTimeObject($num);

                    return Carbon::createFromFormat('Y-m-d H:i:s', $dt->format('Y-m-d H:i:s'), self::TIMEZONE) ?: null;
                } catch (Throwable) {
                    return null;
                }
            }
        }

        foreach (['Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}(:\d{2})?$/', $str)) {
                continue;
            }

            try {
                $parsed = Carbon::createFromFormat($format, $str, self::TIMEZONE);
                if ($parsed instanceof Carbon && $parsed->format($format) === $str) {
                    return $parsed;
                }
            } catch (Throwable) {
                // Try next format.
            }
        }

        return null;
    }

    public static function cairoToAppTimestamp(CarbonInterface|string $cairoTime): string
    {
        $carbon = $cairoTime instanceof CarbonInterface
            ? Carbon::instance($cairoTime)->setTimezone(self::TIMEZONE)
            : Carbon::createFromFormat('Y-m-d H:i:s', $cairoTime, self::TIMEZONE);

        if (! $carbon instanceof Carbon) {
            $carbon = Carbon::parse((string) $cairoTime, self::TIMEZONE);
        }

        $appTz = (string) config('app.timezone', self::TIMEZONE);

        return $carbon->copy()->setTimezone($appTz !== '' ? $appTz : self::TIMEZONE)->format('Y-m-d H:i:s');
    }

    public static function runLogDirectory(): string
    {
        return storage_path('app/history-import');
    }

    public static function resolveRunLogPath(string $run): string
    {
        if (is_file($run)) {
            return $run;
        }

        $sanitized = basename($run);
        if (! str_ends_with($sanitized, '.json')) {
            $sanitized .= '.json';
        }

        return self::runLogDirectory().DIRECTORY_SEPARATOR.$sanitized;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readRunLog(string $run): ?array
    {
        $path = self::resolveRunLogPath($run);
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function writeRunLog(string $runId, array $data): string
    {
        $dir = self::runLogDirectory();
        File::ensureDirectoryExists($dir);

        $path = $dir.DIRECTORY_SEPARATOR.$runId.'.json';
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * The user imported shifts belong to when none is given: the first
     * admin, else the first user.
     */
    public static function defaultUserId(): ?int
    {
        $adminId = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'admin'))
            ->orderBy('id')
            ->value('id');

        if ($adminId !== null) {
            return (int) $adminId;
        }

        $fallbackId = User::query()->orderBy('id')->value('id');

        return $fallbackId !== null ? (int) $fallbackId : null;
    }

    /**
     * Saved import run logs, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function listRunLogs(): array
    {
        $files = glob(self::runLogDirectory().DIRECTORY_SEPARATOR.'*.json') ?: [];
        $logs = [];

        foreach ($files as $file) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded) && is_string($decoded['run_id'] ?? null)) {
                $logs[] = $decoded;
            }
        }

        usort($logs, fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return $logs;
    }
}
