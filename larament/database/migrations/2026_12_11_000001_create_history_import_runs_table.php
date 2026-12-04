<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('history_import_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('action', 20);
            $table->string('status', 20)->default('queued');
            $table->string('file_path')->nullable();
            $table->string('original_name')->nullable();
            $table->json('options')->nullable();
            $table->string('phase', 30)->nullable();
            $table->unsignedInteger('progress_current')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->json('summary')->nullable();
            $table->json('result')->nullable();
            $table->text('message')->nullable();
            $table->string('errors_report_path')->nullable();
            $table->string('unmatched_report_path')->nullable();
            $table->string('import_run_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('history_import_runs');
    }
};
