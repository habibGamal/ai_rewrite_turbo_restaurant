<?php

namespace App\Models;

use App\Enums\HistoryImportAction;
use App\Enums\HistoryImportStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One queued run of the old POS history import, started from the vendor's
 * «استيراد سجل الطلبات القديم» page (`App\Filament\Pages\HistoryImport`) and
 * executed by `App\Jobs\RunHistoryImport`.
 *
 * @property int $id
 * @property HistoryImportAction $action
 * @property HistoryImportStatus $status
 * @property string|null $file_path path on the local disk (storage/app)
 * @property string|null $original_name
 * @property array<string, mixed>|null $options
 * @property string|null $phase
 * @property int $progress_current
 * @property int $progress_total
 * @property array<string, mixed>|null $summary
 * @property array<string, mixed>|null $result
 * @property string|null $message
 * @property string|null $errors_report_path
 * @property string|null $unmatched_report_path
 * @property string|null $import_run_id
 * @property int|null $created_by
 * @property Carbon|null $started_at
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class HistoryImportRun extends Model
{
    /** A running run whose job has not reported for this long is treated as stopped. */
    public const STALE_AFTER_MINUTES = 30;

    public const PHASE_READING = 'reading';

    public const PHASE_WRITING = 'writing';

    public const PHASE_REPORTS = 'reports';

    protected $fillable = [
        'action',
        'status',
        'file_path',
        'original_name',
        'options',
        'phase',
        'progress_current',
        'progress_total',
        'summary',
        'result',
        'message',
        'errors_report_path',
        'unmatched_report_path',
        'import_run_id',
        'created_by',
        'started_at',
        'heartbeat_at',
        'finished_at',
    ];

    protected $casts = [
        'action' => HistoryImportAction::class,
        'status' => HistoryImportStatus::class,
        'options' => 'array',
        'summary' => 'array',
        'result' => 'array',
        'progress_current' => 'integer',
        'progress_total' => 'integer',
        'started_at' => 'datetime',
        'heartbeat_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Queued or running runs, without running ones whose job stopped reporting.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('status', HistoryImportStatus::QUEUED->value)
                ->orWhere(function (Builder $query): void {
                    $query->where('status', HistoryImportStatus::RUNNING->value)
                        ->where('heartbeat_at', '>=', now()->subMinutes(self::STALE_AFTER_MINUTES));
                });
        });
    }

    public function isStale(): bool
    {
        return $this->status === HistoryImportStatus::RUNNING
            && ($this->heartbeat_at === null || $this->heartbeat_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)));
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return ($this->options ?? [])[$key] ?? $default;
    }

    public function phaseLabel(): ?string
    {
        if ($this->status !== HistoryImportStatus::RUNNING) {
            return null;
        }

        if ($this->isStale()) {
            return 'توقفت دون استجابة';
        }

        return match ($this->phase) {
            self::PHASE_READING => 'قراءة الملف والتحقق من البيانات',
            self::PHASE_REPORTS => 'إعداد ملفات التقارير',
            self::PHASE_WRITING => $this->progress_total > 0
                ? "كتابة الأيام {$this->progress_current} من {$this->progress_total}"
                : 'كتابة البيانات',
            default => 'بدء التنفيذ',
        };
    }

    public function progressPercent(): ?int
    {
        if ($this->phase !== self::PHASE_WRITING || $this->progress_total <= 0) {
            return null;
        }

        return (int) min(100, floor($this->progress_current * 100 / $this->progress_total));
    }
}
