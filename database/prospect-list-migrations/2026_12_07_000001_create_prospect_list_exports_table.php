<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every file made on the List Builder page: who made it, with which filters and columns, its report and its parts.
     * The page lists them so a file can be downloaded again at any time, and a running one shows after a refresh.
     */
    public function up(): void
    {
        if (Schema::hasTable('prospect_list_exports')) {
            return;
        }

        Schema::create('prospect_list_exports', function (Blueprint $table) {
            $table->id();
            $table->string('export_key', 80)->unique();
            $table->string('run_id', 36);
            $table->string('tenant', 100);
            $table->string('actor', 100);
            // "export" while the file is being made, empty after. The unique index lets one file be made at a time:
            // every export stamps the same prospects, whichever company asks for it.
            $table->string('active_slot', 20)->nullable()->unique();
            $table->string('status', 20);
            $table->text('filters');
            $table->text('columns');
            $table->unsignedInteger('row_limit');
            $table->unsignedInteger('rows_per_file')->nullable();
            $table->unsignedInteger('rows_written')->default(0);
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedInteger('file_count')->nullable();
            $table->mediumText('summary')->nullable();
            $table->string('failure_reason', 40)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['tenant', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospect_list_exports');
    }
};
