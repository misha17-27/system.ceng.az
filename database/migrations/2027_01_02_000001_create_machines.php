<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Machines: a card for each of them, and where it stands from when to when. What a rented one costs goes the same way as the pay of a master, see 2026_12_27_000001. */
return new class extends Migration
{
    /** Nəqliyyat, by number: the director may have given it another name. */
    private const TRANSPORT = 2;

    /** What the price of a machine may hold as well. The director may have made such categories himself. */
    private const NEW = ['fuel' => 'Yanacaq', 'operator' => 'Operator'];

    private const COLUMNS = ['with_transport', 'with_operator', 'with_fuel', 'operator', 'gone_time', 'came_time', 'machine_id'];

    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            Schema::create('machines', function (Blueprint $table) {
                $table->id();
                // What it is: "Ekskavator".
                $table->string('kind', 150);
                // Of the state or of the company. NULL: it has none, or nobody has read it yet.
                $table->string('number', 60)->nullable();
                $table->boolean('is_own')->default(false);
                // Whose it is, if somebody else rents it out.
                $table->string('owner', 150)->nullable();
                $table->string('note', 300)->nullable();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->uuid('form_key')->nullable()->unique();
                $table->timestamps();
            });

            // In the words of the database: for a link Laravel would rebuild the whole table in SQLite, and the indexes with conditions would lose them.
            DB::statement('alter table deals add column machine_id bigint null references machines (id) on delete restrict');
            Schema::table('deals', function (Blueprint $table) {
                // "08:30" on the first day and on the last one: a machine may leave one project and come to another on the same day.
                $table->string('came_time', 5)->nullable();
                $table->string('gone_time', 5)->nullable();
                $table->string('operator', 150)->nullable();
                // What is in the price already and must not be paid for once more.
                $table->boolean('with_fuel')->default(false);
                $table->boolean('with_operator')->default(false);
                $table->boolean('with_transport')->default(false);
            });
            DB::statement('create index deals_machine_id_index on deals (machine_id) where machine_id is not null');

            // What somebody has already said a category is about stays as it is.
            DB::table('expense_categories')->where('id', self::TRANSPORT)->whereNull('covers')->update(['covers' => 'transport']);
            $names = DB::table('expense_categories')->orderBy('id')->pluck('name', 'id')->map(fn (string $name) => mb_strtolower(trim($name)));
            foreach (self::NEW as $covers => $name) {
                if ($known = $names->search(mb_strtolower($name))) {
                    DB::table('expense_categories')->where('id', $known)->whereNull('covers')->update(['covers' => $covers]);
                } else {
                    DB::table('expense_categories')->insert(['name' => $name, 'covers' => $covers, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            // The older system knows terms only of people, and would stop at those of a machine. What its owner was paid stays.
            $deals = fn (): Builder => DB::table('deals')->whereNotNull('machine_id');
            $accruals = fn (): Builder => DB::table('accruals')->whereIn('deal_id', $deals()->select('id'));
            foreach ($accruals()->pluck('id')->chunk(500) as $some) {
                DB::table('notifications')->whereIn('subject', $some->map(fn (int $id) => "accrual:{$id}")->all())->delete();
            }
            // What still has to be done in these projects is counted anew on the next page that somebody opens, and nobody is reminded of a machine then.
            DB::table('projects')->whereIn('id', $deals()->select('project_id'))->update(['reminded_on' => null]);
            DB::table('accrual_shares')->whereIn('accrual_id', $accruals()->select('id'))->delete();
            $accruals()->delete();
            foreach (['report_labours', 'deal_rates', 'deal_stages'] as $table) {
                DB::table($table)->whereIn('deal_id', $deals()->select('id'))->delete();
            }
            $deals()->delete();

            // The categories stay: expenses may stand in them, and an ordinary one harms nobody.
            DB::table('expense_categories')->whereIn('covers', ['transport', ...array_keys(self::NEW)])->update(['covers' => null]);
            DB::statement('drop index deals_machine_id_index');
            foreach (self::COLUMNS as $column) {
                DB::statement("alter table deals drop column {$column}");
            }
            DB::statement('drop table machines');
        });
    }
};
