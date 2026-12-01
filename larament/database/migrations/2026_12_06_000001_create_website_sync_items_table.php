<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Queue of updates the POS owes the linked website (ADR 0002): one row per
 * change, e.g. "order 1234 → completed". The row never stores the website URL
 * or token; every send reads the current settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_sync_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->json('payload');
            $table->string('state', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->index(['state', 'next_attempt_at']);
            $table->index(['order_id', 'state']);
        });
    }
};
