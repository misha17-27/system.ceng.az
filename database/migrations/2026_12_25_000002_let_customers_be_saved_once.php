<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The key of the form in which a customer was written down: a second press on the button finds it again. */
return new class extends Migration
{
    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(fn () => Schema::table('customers', fn (Blueprint $table) => $table->uuid('form_key')->nullable()->unique()));
    }

    public function down(): void
    {
        DB::transaction(fn () => Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['form_key']);
            $table->dropColumn('form_key');
        }));
    }
};
