<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The numbers the screening vendor found on the Federal DNC or the litigator list, and when. A later List Builder
     * file skips them for a while (prospect-list-builder.remember_listed_days) instead of paying to screen them again.
     */
    public function up(): void
    {
        if (Schema::hasTable('prospect_list_listed_phones')) {
            return;
        }

        Schema::create('prospect_list_listed_phones', function (Blueprint $table) {
            $table->char('phone', 10)->primary();
            $table->string('reason', 20);
            $table->date('screened_on')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prospect_list_listed_phones');
    }
};
