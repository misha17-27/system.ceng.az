<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The card of a customer says when each of their people signed in last, and after some years the journal has hundreds of thousands of rows.
 * Only the sign-ins stand in this index, so whatever else is written into the journal has no more work with it. The text is the one of LogEntry::SIGNED_IN.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create index log_entries_sign_ins_index on log_entries (user_id, created_at) where text = 'Sistemə daxil oldu'");
    }

    public function down(): void
    {
        DB::statement('drop index log_entries_sign_ins_index');
    }
};
