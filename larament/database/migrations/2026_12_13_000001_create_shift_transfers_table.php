<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log of the vendor's «تقسيم وردية» and «نقل طلبات» operations. The snapshot
 * keeps every moved row with its previous values so the operation can be undone.
 * The shift ids are plain columns (no foreign keys): the log must outlive a
 * shift that an undo deletes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->unsignedBigInteger('source_shift_id');
            $table->unsignedBigInteger('target_shift_id');
            $table->boolean('created_shift')->default(false);
            $table->timestamp('cut_at')->nullable();
            $table->text('reason');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('snapshot');
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('source_shift_id');
            $table->index('target_shift_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_transfers');
    }
};
