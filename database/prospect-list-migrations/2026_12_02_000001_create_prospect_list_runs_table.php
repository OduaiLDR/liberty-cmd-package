<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * List Builder keeps its counts, exports and locks here instead of the app's `cache` table,
 * which every deploy empties (`optimize:clear`). Same layout as Laravel's cache tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('prospect_list_runs')) {
            Schema::create('prospect_list_runs', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration')->index();
            });
        }

        if (! Schema::hasTable('prospect_list_run_locks')) {
            Schema::create('prospect_list_run_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration')->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prospect_list_run_locks');
        Schema::dropIfExists('prospect_list_runs');
    }
};
