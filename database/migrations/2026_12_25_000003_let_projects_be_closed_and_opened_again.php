<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The day a building was handed over, and what an approved offer says although the names of the buildings may be corrected now. */
return new class extends Migration
{
    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            Schema::table('projects', function (Blueprint $table) {
                // A repeated press finds the project that the first one has made.
                $table->uuid('form_key')->nullable()->unique();
                // The project may be closed much later than that.
                $table->date('handed_on')->nullable();
            });

            // How the buildings were called when the version was approved, by the number of the building.
            Schema::table('offers', fn (Blueprint $table) => $table->json('site_names')->nullable());
            // No name could change until now, so the present ones are those that were approved.
            $approved = DB::table('offers')->where('status', 'approved');
            foreach (DB::table('sites')->whereIn('project_id', (clone $approved)->select('project_id'))->get(['id', 'project_id', 'name'])->groupBy('project_id') as $project => $sites) {
                (clone $approved)->where('project_id', $project)->update(['site_names' => $sites->pluck('name', 'id')->toJson(JSON_UNESCAPED_UNICODE)]);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            Schema::table('offers', fn (Blueprint $table) => $table->dropColumn('site_names'));
            Schema::table('projects', function (Blueprint $table) {
                $table->dropUnique(['form_key']);
                $table->dropColumn(['form_key', 'handed_on']);
            });
        });
    }
};
