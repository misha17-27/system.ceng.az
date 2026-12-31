<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Masters, crews and contractors: what was agreed with them, who came, who did the work, what they have earned, and what of that stands in the invoice of a supplier already. */
return new class extends Migration
{
    /** Indexes of only the rows that have something, see 2026_12_24_000004. */
    private const INDEXES = [
        'performers_crew_id_index' => 'performers (crew_id) where crew_id is not null',
        'deals_estimate_line_id_index' => 'deals (estimate_line_id) where estimate_line_id is not null',
        'deals_job_id_index' => 'deals (job_id) where job_id is not null',
        // Unlike the live ones below these find the cancelled ones, too: a report or a stage that goes is looked for here.
        'accruals_report_id_index' => 'accruals (report_id) where report_id is not null',
        'accruals_stage_id_index' => 'accruals (stage_id) where stage_id is not null',
        'attendances_accrual_id_index' => 'attendances (accrual_id) where accrual_id is not null',
        'accrual_shares_estimate_line_id_index' => 'accrual_shares (estimate_line_id) where estimate_line_id is not null',
        'accrual_shares_site_id_index' => 'accrual_shares (site_id) where site_id is not null',
        'invoice_line_labours_estimate_line_id_index' => 'invoice_line_labours (estimate_line_id) where estimate_line_id is not null',
    ];

    /** What cannot be there twice at the same time. What was replaced or cancelled stays beside it. */
    private const ONCE = [
        'deal_rates_live_unique' => 'deal_rates (deal_id, starts_on) where replaced_at is null',
        'accruals_report_live_unique' => "accruals (report_id, deal_id) where report_id is not null and status in ('waiting', 'confirmed')",
        'accruals_month_live_unique' => "accruals (deal_id, from_on) where month_days is not null and status in ('waiting', 'confirmed')",
        'accruals_stage_live_unique' => "accruals (stage_id) where stage_id is not null and status in ('waiting', 'confirmed')",
    ];

    /** The same for the tables that were there before. */
    private const OLD = [
        'money_operations_performer_id_index' => 'money_operations (performer_id) where performer_id is not null',
        'money_operations_list_key_index' => 'money_operations (list_key) where list_key is not null',
        'invoice_lines_labour_index' => 'invoice_lines (invoice_id) where is_labour',
    ];

    /** İş haqqı, İcarə, Texnika, Subpodrat. By number, in the order of 2026_12_23_000004: the director may have given them other names. */
    private const LABOUR = [1, 3, 4, 8];

    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            $this->agree();
            $this->work();
            $this->earn();
            $this->mount();

            // In the words of the database: for a link Laravel would rebuild the whole table in SQLite, and the indexes with conditions would lose them.
            DB::statement('alter table money_operations add column performer_id bigint null references performers (id) on delete restrict');
            Schema::table('money_operations', function (Blueprint $table) {
                // Advance, part or last. NULL: written before anybody was asked.
                $table->string('purpose', 10)->nullable();
                // Payments that were written as one list, one for each person.
                $table->uuid('list_key')->nullable();
            });
            // Installation that a supplier has written as a line of its own. It is no goods: nobody receives it and nobody gives it back.
            Schema::table('invoice_lines', fn (Blueprint $table) => $table->boolean('is_labour')->default(false));
            // What an expense of this category may be about, so that a master is not paid twice.
            Schema::table('expense_categories', fn (Blueprint $table) => $table->string('covers', 10)->nullable());
            DB::table('expense_categories')->whereIn('id', self::LABOUR)->update(['covers' => 'labour']);

            foreach ([...self::INDEXES, ...self::OLD] as $name => $definition) {
                DB::statement("create index {$name} on {$definition}");
            }
            foreach (self::ONCE as $name => $definition) {
                DB::statement("create unique index {$name} on {$definition}");
            }
        });
    }

    /** Who works for the company, and on what terms in which project. */
    private function agree(): void
    {
        Schema::create('performers', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);
            $table->string('name', 150);
            $table->string('phone', 40)->nullable();
            $table->string('speciality', 150)->nullable();
            // The crew a person belongs to. It is only shown: the crew is paid as a whole.
            $table->foreignId('crew_id')->nullable()->constrained('performers')->restrictOnDelete();
            $table->string('note', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            // NULL only for a machine of the company itself.
            $table->foreignId('performer_id')->nullable()->index()->constrained()->restrictOnDelete();
            // NULL: the whole project.
            $table->foreignId('site_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('responsible_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('starts_on');
            // The last day. NULL: still at work. A project closed before the first day leaves it before that day, and then the terms were never in force.
            $table->date('ends_on')->nullable();
            // How the pay is counted. NULL: written at the gate, nobody has said yet.
            $table->string('kind', 10)->nullable();
            $table->string('title', 300)->nullable();
            $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
            // What was agreed with the master may be measured in something else than the line of the estimate.
            $table->string('unit', 20)->nullable();
            $table->decimal('quantity', 16, 4)->nullable();
            // Accepted work that is not paid by these terms: paid earlier, or done by the company's own people.
            $table->decimal('settled_quantity', 16, 4)->default(0);
            // The first terms of a job have their own number here, and those who share the job have the same. NULL: not compared with the reports.
            $table->foreignId('job_id')->nullable()->constrained('deals')->restrictOnDelete();
            $table->string('month_rule', 10)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamps();
        });

        // A price from a day on. One that was corrected stays with the day on which it was replaced.
        Schema::create('deal_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deal_id')->index()->constrained()->cascadeOnDelete();
            $table->date('starts_on');
            $table->decimal('price', 16, 4);
            $table->string('reason', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('deal_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deal_id')->index()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name', 200);
            // NULL: whoever wrote the stage does not see prices, and nobody has written the sum yet.
            $table->decimal('amount', 14, 2)->nullable();
        });
    }

    /** What the foreman writes: who came, and who did the work. */
    private function work(): void
    {
        Schema::create('days_off', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);
            $table->date('starts_on')->index();
            $table->date('ends_on');
            $table->string('name', 150)->nullable();
            // A master or somebody of the staff. Neither of them: a holiday of the whole company.
            $table->foreignId('performer_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('person_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('report_labours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->index()->constrained('daily_reports')->cascadeOnDelete();
            // NULL for the hours of a machine: they belong to no work of the report.
            $table->foreignId('report_work_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->foreignId('deal_id')->index()->constrained()->restrictOnDelete();
            // Zero is an answer as well: he was asked about, and did none of it. NULL: what was said about him does not count any more, and nobody has said it anew.
            $table->decimal('quantity', 16, 4)->nullable();
            $table->timestamps();
        });
    }

    /** What was earned. It never changes: it is cancelled and written anew. */
    private function earn(): void
    {
        Schema::create('accruals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('deal_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('report_id')->nullable()->constrained('daily_reports')->restrictOnDelete();
            $table->foreignId('stage_id')->nullable()->constrained('deal_stages')->restrictOnDelete();
            $table->date('from_on');
            $table->date('to_on');
            $table->decimal('quantity', 16, 4)->nullable();
            // Of how many days the month of a salary had.
            $table->unsignedSmallInteger('month_days')->nullable();
            // The day on which it stands in the account with the master: after a correction later than the work.
            $table->date('posted_on');
            // NULL: nobody has written the price, or there were two in these days. The sum is then unknown, which is not zero.
            $table->decimal('price', 16, 4)->nullable();
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('status', 10);
            $table->string('note', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decide_reason', 300)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamps();
            $table->index(['project_id', 'status']);
        });

        // Which part of it belongs to which line of the estimate or building. Nobody has to say it.
        Schema::create('accrual_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accrual_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('performer_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            // The whole day, half of it, or none.
            $table->decimal('share', 3, 2);
            // How many came of a crew or a contractor. NULL for one person.
            $table->unsignedInteger('people')->nullable();
            // The accrual that has paid this day already. A salary closes the days of its month without it.
            $table->foreignId('accrual_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'performer_id', 'work_date']);
            $table->index(['performer_id', 'work_date']);
            $table->index(['project_id', 'work_date']);
        });
    }

    /** Installation that is in the price of goods, and whether a master was paid for the very same work. Of both the last row counts, and the others say how it was before. */
    private function mount(): void
    {
        Schema::create('invoice_line_labours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_line_id')->index()->constrained()->cascadeOnDelete();
            // Which work it is. NULL: the line of the estimate that the goods belong to.
            $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('quantity', 16, 4)->nullable();
            // NULL: nobody knows yet how much of the price it is. Zero: there is none after all.
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('reason', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('montage_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_line_id')->index()->constrained()->cascadeOnDelete();
            $table->string('answer', 10);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['deal_id', 'invoice_line_id']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            // The older system knows neither these payments nor their files and notices, and would stop at them.
            DB::table('attachments')->where('attachable_type', 'payment')->delete();
            DB::table('notifications')->whereIn('type', ['terms', 'wage_price', 'accrual', 'accrual_back', 'salary', 'wages', 'package', 'montage', 'montage_off', 'wage_over'])->delete();
            $paid = fn () => DB::table('money_operations')->where('kind', 'performer_payment');
            DB::table('payment_allocations')->whereIn('operation_id', $paid()->select('id'))->delete();
            $paid()->whereNotNull('reverses_id')->delete();
            $paid()->delete();

            foreach (array_keys(self::OLD) as $name) {
                DB::statement("drop index {$name}");
            }
            foreach (['expense_categories' => ['covers'], 'invoice_lines' => ['is_labour'], 'money_operations' => ['list_key', 'purpose', 'performer_id']] as $name => $columns) {
                foreach ($columns as $column) {
                    DB::statement("alter table {$name} drop column {$column}");
                }
            }
            // SQLite empties a table before it goes, and a row that leads to another one of the same table would not let it.
            DB::table('deals')->update(['job_id' => null]);
            DB::table('performers')->update(['crew_id' => null]);
            foreach (['montage_answers', 'invoice_line_labours', 'attendances', 'accrual_shares', 'accruals', 'report_labours', 'days_off', 'deal_stages', 'deal_rates', 'deals', 'performers'] as $table) {
                DB::statement("drop table {$table}");
            }
        });
    }
};
