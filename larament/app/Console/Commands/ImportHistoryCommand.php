<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\HistoryImport\HistoryImportHelper;
use App\Services\HistoryImport\Pusher;
use App\Services\HistoryImport\Reader;
use App\Services\HistoryImport\ReportWriter;
use App\Services\HistoryImport\Rollback;
use App\Services\HistoryImport\ValidatedImport;
use App\Services\HistoryImport\Validator;
use App\Services\HistoryImport\Writer;
use Illuminate\Console\Command;
use Throwable;

class ImportHistoryCommand extends Command
{
    protected $signature = 'pos:import-history
        {file? : مسار ملف الإكسل المراد استيراده}
        {--template : إنشاء ملف نموذج إكسل فارغ مطابق للتصميم المطلوب}
        {--output= : مسار حفظ ملف النموذج عند استخدام --template}
        {--dry-run : فحص الملف والتحقق من البيانات دون كتابة أي سجلات}
        {--user= : رقم المستخدم المسؤول عن الورديات المستوردة}
        {--rollback= : التراجع عن عملية استيراد سابقة باستخدام معرف التشغيل}
        {--create-missing : إنشاء الأصناف غير المطابقة كأصناف غير مفعّلة بدلًا من رفض الاستيراد}
        {--push= : إرسال بيانات عملية استيراد سابقة إلى المنصة المركزية}';

    protected $description = 'استيراد سجل الطلبات التاريخي من ملف إكسل مباشرة إلى قاعدة البيانات';

    public function handle(
        Reader $reader,
        Validator $validator,
        ReportWriter $reportWriter,
        Writer $writer,
        Rollback $rollback,
        Pusher $pusher,
    ): int {
        if ($this->option('template')) {
            return $this->handleTemplate($reportWriter);
        }

        $rollbackRun = $this->option('rollback');
        if (is_string($rollbackRun) && $rollbackRun !== '') {
            return $this->handleRollback($rollback, $rollbackRun);
        }

        $pushRun = $this->option('push');
        if (is_string($pushRun) && $pushRun !== '') {
            return $this->handlePush($pusher, $pushRun);
        }

        $file = $this->argument('file');
        if (! is_string($file) || trim($file) === '') {
            $this->error('يُرجى تحديد مسار ملف الإكسل، أو استخدام أحد الخيارات (--template أو --rollback أو --push).');

            return self::FAILURE;
        }

        if (! is_file($file)) {
            $this->error("الملف المحدد غير موجود: {$file}");

            return self::FAILURE;
        }

        try {
            $workbook = $reader->read($file);
            $validated = $validator->validate($workbook, (bool) $this->option('create-missing'));
        } catch (Throwable $e) {
            $this->error('تعذّر قراءة ملف الإكسل: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->printSummary($validated);

        if ($this->option('dry-run')) {
            return $this->handleDryRun($validated, $reportWriter, $file);
        }

        $this->syncBlockingReports($validated, $reportWriter, $file);

        if ($validated->hasBlockingIssues()) {
            $this->error('رُفض الاستيراد لوجود أخطاء في البيانات أو أصناف غير مطابقة. يُرجى مراجعة التقارير وتصحيح الملف.');

            return self::FAILURE;
        }

        $userId = $this->resolveUserId();
        if ($userId === null) {
            return self::FAILURE;
        }

        $daysCount = count(array_unique(array_filter(array_column($validated->orders, 'business_date'))));
        $bar = $this->output->createProgressBar(max(1, $daysCount));
        $bar->start();

        try {
            $runLog = $writer->write($validated, $file, $userId, function () use ($bar): void {
                $bar->advance();
            });
        } catch (Throwable $e) {
            $bar->finish();
            $this->newLine();
            $this->error('فشل الاستيراد: '.$e->getMessage());

            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine(2);

        $counts = $runLog['counts'];
        $this->info('تم تنفيذ الاستيراد بنجاح.');
        $this->line("معرف التشغيل: {$runLog['run_id']}");
        $this->line("مسار سجل التشغيل: {$runLog['log_path']}");
        $this->line("الطلبات المستوردة: {$counts['orders']} | الطلبات المتخطاة (موجودة مسبقًا): {$counts['skipped_orders']}");
        $this->line("الأصناف: {$counts['items']} | المدفوعات: {$counts['payments']} | الورديات المنشأة: {$counts['shifts']}");
        $this->line("العملاء الجدد: {$counts['created_customers']} | العملاء المطابقون: {$counts['matched_customers']}");
        if ($validated->createMissing) {
            $this->line("الأصناف المنشأة (غير مفعّلة): {$counts['created_products']}");
        }

        return self::SUCCESS;
    }

    private function handleTemplate(ReportWriter $reportWriter): int
    {
        $output = $this->option('output') ?: $this->argument('file');
        $path = is_string($output) && trim($output) !== ''
            ? $output
            : getcwd().DIRECTORY_SEPARATOR.'history-import-template.xlsx';

        $reportWriter->writeTemplate($path);
        $this->info("تم إنشاء ملف النموذج بنجاح: {$path}");

        return self::SUCCESS;
    }

    private function handleDryRun(ValidatedImport $validated, ReportWriter $reportWriter, string $inputFile): int
    {
        $this->syncBlockingReports($validated, $reportWriter, $inputFile);

        if ($validated->hasBlockingIssues()) {
            $this->warn('الفحص التجريبي (dry-run) انتهى مع وجود ملاحظات تمنع الاستيراد. لم تُكتب أي بيانات في قاعدة البيانات.');

            return self::FAILURE;
        }

        $this->info('الفحص التجريبي (dry-run) ناجح. الملف جاهز للاستيراد، ولم تُكتب أي بيانات في قاعدة البيانات.');

        return self::SUCCESS;
    }

    private function handleRollback(Rollback $rollback, string $run): int
    {
        try {
            $result = $rollback->rollback($run);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('تم التراجع عن عملية الاستيراد بنجاح.');
        $this->line("الورديات المحذوفة: {$result['deleted_shifts']} | الطلبات المحذوفة: {$result['deleted_orders']} | العملاء المحذوفون: {$result['deleted_customers']}");
        $this->line("الأصناف المحذوفة: {$result['deleted_products']}".($result['deleted_category'] ? ' | تم حذف تصنيف «'.HistoryImportHelper::LEGACY_CATEGORY.'»' : ''));

        return self::SUCCESS;
    }

    private function handlePush(Pusher $pusher, string $run): int
    {
        $this->warn('تنبيه: إرسال البيانات إلى المنصة المركزية إجراء نهائي لا يمكن التراجع عنه بعد تنفيذه.');

        try {
            $result = $pusher->push($run);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("تمت جدولة {$result['queued']} مستندًا في طابور المزامنة للفترة من {$result['from']} إلى {$result['to']}.");

        return self::SUCCESS;
    }

    private function printSummary(ValidatedImport $validated): void
    {
        $this->info('ملخص الفحص:');
        $this->line("إجمالي الطلبات في الملف: {$validated->totalOrdersInFile} (المتكررة التي سيُتخطى استيرادها: {$validated->skippedOrdersCount})");
        $this->line("إجمالي أسطر الأصناف: {$validated->totalItemsCount}");
        $this->line('العملاء الجدد: '.count($validated->newCustomers)." | العملاء المطابقون مسبقًا: {$validated->matchedCustomersCount}");

        if ($validated->dateFrom !== null && $validated->dateTo !== null) {
            $this->line("النطاق الزمني: من {$validated->dateFrom} إلى {$validated->dateTo}");
        }

        if ($validated->salesPerMonth !== []) {
            $this->newLine();
            $this->info('المبيعات الشهرية (للطلبات المكتملة):');
            $monthRows = [];
            foreach ($validated->salesPerMonth as $month => $data) {
                $monthRows[] = [$month, $data['orders'], number_format($data['sales'], 2, '.', '')];
            }
            $this->table(['الشهر', 'عدد الطلبات', 'إجمالي المبيعات (ج.م)'], $monthRows);
        }

        if ($validated->liveShiftDates !== []) {
            $this->newLine();
            $this->warn('تحذير: توجد ورديات حية (غير مستوردة) في التواريخ التالية: '.implode('، ', $validated->liveShiftDates));
        }

        if ($validated->errors !== []) {
            $this->newLine();
            $this->error('الأخطاء المكتشفة ('.count($validated->errors).'):');
            foreach ($validated->errors as $error) {
                $this->line("- [{$error->sheet} | صف {$error->row} | {$error->column}] {$error->message}");
            }
        }

        if ($validated->unmatchedProducts !== []) {
            $this->newLine();
            if ($validated->createMissing) {
                $this->warn('أصناف ستُنشأ غير مفعّلة ('.count($validated->unmatchedProducts).')؛ يمكن تصحيح الأسماء عبر ورقة «مطابقة الأصناف» قبل الاستيراد:');
            } else {
                $this->error('الأصناف غير المطابقة ('.count($validated->unmatchedProducts).'):');
            }
            foreach ($validated->unmatchedProducts as $item) {
                $suggestions = $item['suggestions'] !== []
                    ? implode('، ', $item['suggestions'])
                    : 'لا توجد اقتراحات';
                $sales = number_format($item['sales_sum'], 2, '.', '');
                $this->line("- {$item['old_name']} | السطور: {$item['line_count']} | المبيعات: {$sales} ج.م | أقرب الأصناف: {$suggestions}");
            }
        }
    }

    private function syncBlockingReports(ValidatedImport $validated, ReportWriter $reportWriter, string $inputFile): void
    {
        $dir = dirname($inputFile);
        $errorsPath = $dir.DIRECTORY_SEPARATOR.'errors.xlsx';
        $unmatchedPath = $dir.DIRECTORY_SEPARATOR.'unmatched-products.xlsx';

        if ($validated->errors !== []) {
            $reportWriter->writeErrors($errorsPath, $validated->errors);
            $this->line("تم حفظ ملف الأخطاء: {$errorsPath}");
        } elseif (is_file($errorsPath)) {
            @unlink($errorsPath);
        }

        if ($validated->unmatchedProducts !== []) {
            $reportWriter->writeUnmatchedProducts($unmatchedPath, $validated->unmatchedProducts);
            $this->line("تم حفظ ملف الأصناف غير المطابقة: {$unmatchedPath}");
        } elseif (is_file($unmatchedPath)) {
            @unlink($unmatchedPath);
        }
    }

    private function resolveUserId(): ?int
    {
        $userOption = $this->option('user');
        if ($userOption !== null && $userOption !== '') {
            if (! is_numeric($userOption)) {
                $this->error('قيمة --user يجب أن تكون رقمًا صحيحًا.');

                return null;
            }

            $userId = (int) $userOption;
            $exists = User::query()->whereKey($userId)->exists();
            if (! $exists) {
                $this->error("المستخدم رقم {$userId} غير موجود.");

                return null;
            }

            return $userId;
        }

        $adminId = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'admin'))
            ->orderBy('id')
            ->value('id');

        if ($adminId !== null) {
            return (int) $adminId;
        }

        $fallbackId = User::query()->orderBy('id')->value('id');
        if ($fallbackId !== null) {
            return (int) $fallbackId;
        }

        $this->error('لا يوجد مستخدم متاح في النظام. يُرجى تحديد رقم المستخدم عبر --user.');

        return null;
    }
}
