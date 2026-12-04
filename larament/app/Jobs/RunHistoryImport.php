<?php

namespace App\Jobs;

use App\Enums\HistoryImportAction;
use App\Enums\HistoryImportStatus;
use App\Models\HistoryImportRun;
use App\Services\HistoryImport\HistoryImportHelper;
use App\Services\HistoryImport\Pusher;
use App\Services\HistoryImport\Reader;
use App\Services\HistoryImport\ReportWriter;
use App\Services\HistoryImport\Rollback;
use App\Services\HistoryImport\ValidatedImport;
use App\Services\HistoryImport\Validator;
use App\Services\HistoryImport\Writer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Runs one mode of the old POS history import (dry run, import, rollback or
 * push) for the vendor page, with the same services as
 * `pos:import-history`, and records phase, progress and the result on its
 * {@see HistoryImportRun} row.
 *
 * Big files (20-30 MB) take minutes, longer than the database queue's
 * `retry_after`. Another worker may then pick the job up again; with one try
 * that copy fails at once with MaxAttemptsExceededException and never runs,
 * and {@see failed()} leaves the still running row alone.
 */
class RunHistoryImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Memory a big workbook needs (100K orders / 300K lines peak at about 530 MB). */
    public const MEMORY_LIMIT_BYTES = 2048 * 1024 * 1024;

    /** Errors and unmatched products kept on the row for the page; the xlsx reports hold all of them. */
    public const LIST_LIMIT = 200;

    public int $tries = 1;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    private int $lastHeartbeat = 0;

    public function __construct(public int $runId) {}

    public function handle(
        Reader $reader,
        Validator $validator,
        ReportWriter $reportWriter,
        Writer $writer,
        Rollback $rollback,
        Pusher $pusher,
    ): void {
        if (! $this->claim()) {
            return;
        }

        $run = HistoryImportRun::query()->findOrFail($this->runId);
        $this->raiseMemoryLimit();

        try {
            match ($run->action) {
                HistoryImportAction::DRY_RUN, HistoryImportAction::IMPORT => $this->runImport($run, $reader, $validator, $reportWriter, $writer),
                HistoryImportAction::ROLLBACK => $this->runRollback($run, $rollback),
                HistoryImportAction::PUSH => $this->runPush($run, $pusher),
            };
        } catch (Throwable $e) {
            report($e);
            $this->finish($run, HistoryImportStatus::FAILED, $e->getMessage());
        }
    }

    public function failed(?Throwable $exception): void
    {
        $run = HistoryImportRun::query()->find($this->runId);
        if (! $run instanceof HistoryImportRun) {
            return;
        }

        // A second pick-up of a job that is still running elsewhere.
        if ($exception instanceof MaxAttemptsExceededException
            && $run->status === HistoryImportStatus::RUNNING
            && ! $run->isStale()) {
            return;
        }

        if ($run->status->isActive()) {
            $message = $exception instanceof MaxAttemptsExceededException || $exception === null
                ? 'توقفت العملية قبل اكتمالها (انتهت مهلة التنفيذ أو أُعيد تشغيل عامل الطوابير).'
                : 'توقفت العملية: '.$exception->getMessage();

            $this->finish($run, HistoryImportStatus::FAILED, $message);
        }
    }

    /**
     * Moves the row from queued to running; false when it was cancelled or
     * another worker already took it.
     */
    private function claim(): bool
    {
        return HistoryImportRun::query()
            ->whereKey($this->runId)
            ->where('status', HistoryImportStatus::QUEUED->value)
            ->update([
                'status' => HistoryImportStatus::RUNNING->value,
                'started_at' => now(),
                'heartbeat_at' => now(),
                'updated_at' => now(),
            ]) === 1;
    }

    private function runImport(
        HistoryImportRun $run,
        Reader $reader,
        Validator $validator,
        ReportWriter $reportWriter,
        Writer $writer,
    ): void {
        $file = $run->file_path !== null ? Storage::disk('local')->path($run->file_path) : null;
        if ($file === null || ! is_file($file)) {
            throw new RuntimeException('ملف الإكسل المرفوع غير موجود. يُرجى رفع الملف مرة أخرى.');
        }

        $this->progress($run, HistoryImportRun::PHASE_READING);

        try {
            $validated = $validator->validate($reader->read($file), (bool) $run->option('create_missing', false));
        } catch (Throwable $e) {
            throw new RuntimeException('تعذّر قراءة ملف الإكسل: '.$e->getMessage(), previous: $e);
        }

        $this->progress($run, HistoryImportRun::PHASE_REPORTS);
        $run->summary = $this->summarize($validated);
        $this->writeReports($run, $validated, $reportWriter);
        $run->save();

        if ($run->action === HistoryImportAction::DRY_RUN) {
            $this->finish($run, HistoryImportStatus::SUCCEEDED, $validated->hasBlockingIssues()
                ? 'انتهى الفحص التجريبي مع وجود ملاحظات تمنع الاستيراد. لم تُكتب أي بيانات.'
                : 'الفحص التجريبي ناجح، والملف جاهز للاستيراد. لم تُكتب أي بيانات.');

            return;
        }

        if ($validated->hasBlockingIssues()) {
            $this->finish($run, HistoryImportStatus::FAILED, 'رُفض الاستيراد لوجود أخطاء في البيانات أو أصناف غير مطابقة. يُرجى مراجعة التقارير وتصحيح الملف.');

            return;
        }

        $userId = $this->resolveUserId($run);
        $days = count(array_unique(array_filter(array_column($validated->orders, 'business_date'))));
        $run->forceFill(['progress_total' => $days, 'progress_current' => 0])->save();
        $this->progress($run, HistoryImportRun::PHASE_WRITING);

        $runLog = $writer->write($validated, $file, $userId, function () use ($run): void {
            $run->progress_current++;
            $this->progress($run, HistoryImportRun::PHASE_WRITING);
        });
        unset($validated);

        $run->import_run_id = (string) $runLog['run_id'];
        $run->result = [
            'run_id' => $runLog['run_id'],
            'log_path' => $runLog['log_path'],
            'counts' => $runLog['counts'],
            'user_id' => $userId,
        ];
        $run->progress_current = $run->progress_total;
        $this->finish($run, HistoryImportStatus::SUCCEEDED, 'تم تنفيذ الاستيراد بنجاح.');

        // The upload is no longer needed; rollback and push use the run log.
        Storage::disk('local')->delete((string) $run->file_path);
    }

    private function runRollback(HistoryImportRun $run, Rollback $rollback): void
    {
        $this->progress($run, null);
        $run->result = $rollback->rollback($this->targetRun($run));
        $this->finish($run, HistoryImportStatus::SUCCEEDED, 'تم التراجع عن عملية الاستيراد بنجاح.');
    }

    private function runPush(HistoryImportRun $run, Pusher $pusher): void
    {
        $this->progress($run, null);
        $result = $pusher->push($this->targetRun($run));
        $run->result = $result;
        $this->finish($run, HistoryImportStatus::SUCCEEDED, "تمت جدولة {$result['queued']} مستندًا في طابور المزامنة للفترة من {$result['from']} إلى {$result['to']}.");
    }

    private function targetRun(HistoryImportRun $run): string
    {
        $target = $run->import_run_id;
        if (! is_string($target) || $target === '') {
            throw new RuntimeException('لم يُحدد معرف عملية الاستيراد.');
        }

        // Only a run id from the run log folder, never a path.
        return basename($target);
    }

    private function resolveUserId(HistoryImportRun $run): int
    {
        $userId = $run->option('user_id');
        if (is_numeric($userId)) {
            return (int) $userId;
        }

        return HistoryImportHelper::defaultUserId()
            ?? throw new RuntimeException('لا يوجد مستخدم متاح في النظام لتُنسب إليه الورديات المستوردة.');
    }

    /**
     * @return array<string, mixed>
     */
    private function summarize(ValidatedImport $validated): array
    {
        $errors = [];
        foreach (array_slice($validated->errors, 0, self::LIST_LIMIT) as $error) {
            $errors[] = ['sheet' => $error->sheet, 'row' => $error->row, 'column' => $error->column, 'message' => $error->message];
        }

        return [
            'total_orders' => $validated->totalOrdersInFile,
            'skipped_orders' => $validated->skippedOrdersCount,
            'total_items' => $validated->totalItemsCount,
            'new_customers' => count($validated->newCustomers),
            'matched_customers' => $validated->matchedCustomersCount,
            'date_from' => $validated->dateFrom,
            'date_to' => $validated->dateTo,
            'sales_per_month' => $validated->salesPerMonth,
            'live_shift_dates' => $validated->liveShiftDates,
            'errors_count' => count($validated->errors),
            'errors' => $errors,
            'unmatched_count' => count($validated->unmatchedProducts),
            'unmatched' => array_slice($validated->unmatchedProducts, 0, self::LIST_LIMIT),
            'create_missing' => $validated->createMissing,
            'blocking' => $validated->hasBlockingIssues(),
        ];
    }

    private function writeReports(HistoryImportRun $run, ValidatedImport $validated, ReportWriter $reportWriter): void
    {
        $dir = 'history-import/runs/'.$run->id;
        File::ensureDirectoryExists(Storage::disk('local')->path($dir));

        if ($validated->errors !== []) {
            $run->errors_report_path = $dir.'/errors.xlsx';
            $reportWriter->writeErrors(Storage::disk('local')->path($run->errors_report_path), $validated->errors);
        }

        if ($validated->unmatchedProducts !== []) {
            $run->unmatched_report_path = $dir.'/unmatched-products.xlsx';
            $reportWriter->writeUnmatchedProducts(Storage::disk('local')->path($run->unmatched_report_path), $validated->unmatchedProducts);
        }
    }

    /**
     * Saves phase and progress, at most once a second while writing days.
     */
    private function progress(HistoryImportRun $run, ?string $phase): void
    {
        $now = time();
        if ($run->phase === $phase && $phase === HistoryImportRun::PHASE_WRITING && $now === $this->lastHeartbeat) {
            return;
        }

        $this->lastHeartbeat = $now;
        $run->phase = $phase;
        $run->heartbeat_at = now();
        $run->save();
    }

    private function finish(HistoryImportRun $run, HistoryImportStatus $status, string $message): void
    {
        $run->status = $status;
        $run->message = $message;
        $run->heartbeat_at = now();
        $run->finished_at = now();
        $run->save();
    }

    private function raiseMemoryLimit(): void
    {
        $current = ini_get('memory_limit');
        if ($current === '-1') {
            return;
        }

        if (ini_parse_quantity($current) < self::MEMORY_LIMIT_BYTES) {
            ini_set('memory_limit', (string) self::MEMORY_LIMIT_BYTES);
        }
    }
}
