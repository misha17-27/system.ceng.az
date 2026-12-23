<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estimate_lines', function (Blueprint $table) {
            // The first version of the estimate without this line. The line itself stays: requests, receipts and reports hold on to it.
            $table->unsignedInteger('removed_in')->nullable();
            $table->dropUnique(['estimate_id', 'site_id', 'seq']);
            $table->index(['estimate_id', 'position']);
        });
        // The number of a line that is gone may be given to another one.
        // SQLite loses the condition when a later migration rebuilds this table (change(), a foreign key): that migration must create the index again.
        DB::statement('create unique index estimate_lines_number_unique on estimate_lines (estimate_id, site_id, seq) where removed_in is null');

        Schema::table('estimates', function (Blueprint $table) {
            $table->string('note', 300)->nullable();
            // The version that the contract was signed on. The customer has never agreed on a line that was taken out before it.
            $table->unsignedInteger('agreed_version')->nullable();
        });
        DB::table('estimates')->whereIn('project_id', DB::table('contracts')->select('project_id'))->update(['agreed_version' => DB::raw('version')]);
        Schema::table('estimate_versions', function (Blueprint $table) {
            $table->string('file')->default('');
            $table->date('dated_on')->nullable();
            $table->string('note', 300)->nullable();
        });
        DB::table('estimate_versions')->update([
            'file' => DB::raw('(select file from estimates where estimates.id = estimate_versions.estimate_id)'),
            'dated_on' => DB::raw('(select dated_on from estimates where estimates.id = estimate_versions.estimate_id)'),
        ]);

        // Filled when the file is a new version of an estimate that is here already.
        Schema::table('import_drafts', fn (Blueprint $table) => $table->foreignId('estimate_id')->nullable()->index()->constrained()->cascadeOnDelete());
    }

    public function down(): void
    {
        DB::table('import_drafts')->whereNotNull('estimate_id')->delete();
        Schema::table('import_drafts', function (Blueprint $table) {
            $table->dropForeign(['estimate_id']);
            $table->dropIndex(['estimate_id']);
            $table->dropColumn('estimate_id');
        });
        Schema::table('estimate_versions', fn (Blueprint $table) => $table->dropColumn(['file', 'dated_on', 'note']));
        Schema::table('estimates', fn (Blueprint $table) => $table->dropColumn(['note', 'agreed_version']));
        foreach (['estimates', 'estimate_versions'] as $table) {
            DB::table($table)->where('origin', 'update')->update(['origin' => 'file']);
        }
        DB::statement('drop index estimate_lines_number_unique');
        DB::table('estimate_lines')->whereNotNull('removed_in')->update(['seq' => DB::raw("'x' || id")]);
        Schema::table('estimate_lines', function (Blueprint $table) {
            $table->dropIndex(['estimate_id', 'position']);
            $table->dropColumn('removed_in');
            $table->unique(['estimate_id', 'site_id', 'seq']);
        });
    }
};
