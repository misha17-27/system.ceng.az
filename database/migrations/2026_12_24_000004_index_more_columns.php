<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * After some years a table has hundreds of thousands of rows, and what has no index is looked for in all of them.
 * The links to a line of the estimate and to a material outside it are needed for deleting as well: for every line that goes away the database looks whether anything still leads to it.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'daily_reports' => [['work_date']],
        'drawing_tables' => [['updated_at']],
        'estimate_version_lines' => [['estimate_version_id', 'position'], ['estimate_line_id']],
        'extra_materials' => [['project_id'], ['parent_line_id']],
        'invoice_lines' => [['estimate_line_id']],
        // With the day and the sum a balance is counted from the index alone.
        'money_operations' => [['project_id'], ['from_account_id', 'happened_on', 'amount'], ['to_account_id', 'happened_on', 'amount']],
        'notifications' => [['type', 'subject']],
        'offer_lines' => [['estimate_line_id']],
        'offer_prices' => [['estimate_line_id']],
        'price_changes' => [['estimate_line_id']],
        'project_user' => [['user_id']],
        'receipt_lines' => [['estimate_line_id']],
        'report_materials' => [['estimate_line_id']],
        'schedule_tables' => [['updated_at']],
        'stock_movements' => [['project_id', 'kind'], ['estimate_line_id', 'kind']],
    ];

    /**
     * What the builder has no words for, by name.
     * Most rows have no correction, no reversal, no material outside the estimate, no receipt and no report. SQLite would look for exactly those in an index of all rows and so go through the whole table, and PostgreSQL reads them all on the way when it joins.
     * An index of only those that have something cannot be taken for that, and nobody has to write into it for the others. They are made last: of two that seem equally good SQLite takes the newer one.
     * The two lists are read in the order in which they are shown. A later migration that makes SQLite rebuild one of these tables, as change() does, has to make its indexes from here once more: Laravel forgets the conditions.
     */
    private const SPECIAL = [
        'daily_reports_corrects_id_index' => 'daily_reports (corrects_id) where corrects_id is not null',
        'invoice_lines_extra_material_id_index' => 'invoice_lines (extra_material_id) where extra_material_id is not null',
        'invoices_list_index' => "invoices ((case when status = 'draft' then 0 else 1 end) desc, dated_on)",
        'money_operations_reverses_id_unique' => 'money_operations (reverses_id) where reverses_id is not null',
        'notifications_list_index' => 'notifications (notifiable_id, (case when read_at is null then 0 else 1 end), created_at desc)',
        'notifications_unread_index' => 'notifications (notifiable_id, read_at) where read_at is null',
        'receipt_lines_extra_material_id_index' => 'receipt_lines (extra_material_id) where extra_material_id is not null',
        'report_materials_extra_material_id_index' => 'report_materials (extra_material_id) where extra_material_id is not null',
        // What there is of every position of a project is counted from this index alone, see Supply::amounts().
        'stock_movements_balance_index' => 'stock_movements (project_id, estimate_line_id, extra_material_id, owner, kind, from_place, to_place, quantity)',
        'stock_movements_extra_material_id_kind_index' => 'stock_movements (extra_material_id, kind) where extra_material_id is not null',
        'stock_movements_receipt_line_id_index' => 'stock_movements (receipt_line_id) where receipt_line_id is not null',
        'stock_movements_report_material_id_index' => 'stock_movements (report_material_id) where report_material_id is not null',
        'stock_movements_returns_index' => "stock_movements (project_id) where kind = 'supplier_return'",
        'stock_movements_reverses_id_unique' => 'stock_movements (reverses_id) where reverses_id is not null',
    ];

    /** Indexes of all rows that were there before. Beside the new ones they are only written, or lead SQLite the longer way. */
    private const BEFORE = [
        'daily_reports' => ['index' => [['corrects_id']]],
        'money_operations' => ['unique' => [['reverses_id']], 'index' => [['from_account_id'], ['to_account_id']]],
        'notifications' => ['index' => [['project_id']]],
        'stock_movements' => ['unique' => [['reverses_id']], 'index' => [['project_id', 'estimate_line_id'], ['project_id', 'extra_material_id'], ['receipt_line_id'], ['report_material_id']]],
    ];

    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        if (Schema::hasIndex('stock_movements', 'stock_movements_balance_index')) {
            return;
        }
        DB::transaction(function () {
            $this->each(self::BEFORE, fn (Blueprint $table, string $kind, array $columns) => $table->{"drop{$kind}"}($columns));
            $this->each(array_map(fn (array $indexes) => ['index' => $indexes], self::COLUMNS), fn (Blueprint $table, string $kind, array $columns) => $table->index($columns));
            foreach (self::SPECIAL as $name => $definition) {
                DB::statement('create '.(str_ends_with($name, '_unique') ? 'unique' : '')." index {$name} on {$definition}");
            }
        });
    }

    public function down(): void
    {
        foreach (array_keys(self::SPECIAL) as $name) {
            DB::statement("drop index {$name}");
        }
        $this->each(array_map(fn (array $indexes) => ['index' => $indexes], self::COLUMNS), fn (Blueprint $table, string $kind, array $columns) => $table->dropIndex($columns));
        $this->each(self::BEFORE, fn (Blueprint $table, string $kind, array $columns) => $table->{$kind}($columns));
    }

    /** @param array<string, array<string, list<list<string>>>> $tables columns by table and kind of index */
    private function each(array $tables, callable $do): void
    {
        foreach ($tables as $name => $kinds) {
            Schema::table($name, function (Blueprint $table) use ($kinds, $do) {
                foreach ($kinds as $kind => $indexes) {
                    foreach ($indexes as $columns) {
                        $do($table, $kind, $columns);
                    }
                }
            });
        }
    }
};
