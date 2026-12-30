<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** When a report was sent for the first time: whether somebody reports in time is seen from that. */
return new class extends Migration
{
    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            Schema::table('daily_reports', fn (Blueprint $table) => $table->timestamp('first_sent_at')->nullable());
            // Until now only the last time was known. It differs only for a report that was sent back, and such a report has the same mark with either day.
            DB::table('daily_reports')->whereNotNull('sent_at')->update(['first_sent_at' => DB::raw('sent_at')]);
        });
    }

    public function down(): void
    {
        DB::transaction(fn () => Schema::table('daily_reports', fn (Blueprint $table) => $table->dropColumn('first_sent_at')));
    }
};
