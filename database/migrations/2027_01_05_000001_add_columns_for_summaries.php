<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the customer may see besides his drawings and photos, when a project was closed, when an invoice was cancelled, and when a price was written late. No new table: everything else is counted from what is there. */
return new class extends Migration
{
    /** Rent and machinery among the first categories, see create_money_tables. People may have given them another name since. */
    private const MACHINES = [3, 4];

    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            Schema::table('projects', function (Blueprint $table) {
                // The open sections of the cabinet, see Cabinet::SECTIONS. Null: none, as before.
                $table->json('cabinet')->nullable();
                // Null: not closed, or it was closed before anybody wrote the day down.
                $table->date('closed_on')->nullable();
                // The plan of the estimate that the director was told about when the costs went above it. Another plan may be told about again.
                $table->decimal('cost_told', 18, 2)->nullable();
            });
            Schema::table('daily_reports', function (Blueprint $table) {
                $table->boolean('visible_to_customer')->default(false);
                $table->string('customer_note', 1000)->nullable();
            });
            // Few reports are shown, and the cabinet asks for them alone.
            DB::statement('create index daily_reports_visible_index on daily_reports (project_id, work_date) where visible_to_customer');
            Schema::table('invoices', fn (Blueprint $table) => $table->timestamp('cancelled_at')->nullable());
            // Nothing can be changed in a cancelled invoice, so the last change was that.
            DB::table('invoices')->where('status', 'cancelled')->update(['cancelled_at' => DB::raw('updated_at')]);
            // Null: it had a price when it was written, or the price came before anybody wrote the day down.
            Schema::table('accruals', fn (Blueprint $table) => $table->date('priced_on')->nullable());
            // Money for a machine is not money for people, although it is asked about in the same way.
            DB::table('expense_categories')->whereIn('id', self::MACHINES)->where('covers', 'labour')->update(['covers' => 'machine']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::table('expense_categories')->where('covers', 'machine')->update(['covers' => 'labour']);
            Schema::table('accruals', fn (Blueprint $table) => $table->dropColumn('priced_on'));
            Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('cancelled_at'));
            DB::statement('drop index daily_reports_visible_index');
            Schema::table('daily_reports', fn (Blueprint $table) => $table->dropColumn(['visible_to_customer', 'customer_note']));
            Schema::table('projects', fn (Blueprint $table) => $table->dropColumn(['cabinet', 'closed_on', 'cost_told']));
        });
    }
};
