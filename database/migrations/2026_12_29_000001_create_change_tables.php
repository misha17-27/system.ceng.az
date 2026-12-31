<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Changes of a contract: what they change in the estimates and in the schedule, what the customer was sent and has answered. */
return new class extends Migration
{
    public function up(): void
    {
        // In SQLite a migration has no transaction of its own, see 2026_12_25_000001.
        DB::transaction(function () {
            // Not the right to approve materials: that one is may_approve.
            Schema::table('project_user', fn (Blueprint $table) => $table->boolean('may_agree')->default(false));

            Schema::create('changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained()->restrictOnDelete();
                $table->unsignedInteger('number');
                $table->string('status', 12)->default('counting');
                $table->string('what', 1000);
                $table->string('asked_by', 10);
                $table->foreignId('site_id')->nullable()->constrained()->restrictOnDelete();
                // Work that was done before anybody agreed to it.
                $table->decimal('done_quantity', 16, 4)->nullable();
                $table->string('done_unit', 20)->nullable();
                // Where it was opened: "line:12", "extra:5", "gap:c123", "approval:7", "schedule", "file".
                $table->string('source', 40)->nullable()->index();
                $table->timestamp('counted_at')->nullable();
                // Only if the contract changes by another sum than its lines say. A change in force always has it.
                $table->decimal('amount', 16, 2)->nullable();
                $table->string('amount_reason', 300)->nullable();
                $table->integer('days')->default(0);
                $table->string('days_reason', 300)->nullable();
                $table->string('surplus', 300)->nullable();
                $table->string('note', 1000)->nullable();
                $table->string('return_reason', 300)->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('decide_reason', 300)->nullable();
                $table->foreignId('schedule_version_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->uuid('form_key')->unique();
                $table->timestamps();
                $table->unique(['project_id', 'number']);
                $table->index(['project_id', 'status']);
            });

            // Differences, never "it was and it will be": several changes of one line can wait at the same time.
            Schema::create('change_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('change_id')->constrained()->cascadeOnDelete();
                $table->foreignId('estimate_id')->index()->constrained()->restrictOnDelete();
                $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->restrictOnDelete();
                $table->foreignId('from_line_id')->nullable()->constrained('estimate_lines')->restrictOnDelete();
                $table->foreignId('extra_material_id')->nullable()->constrained()->restrictOnDelete();
                $table->string('what', 10);
                $table->decimal('quantity', 16, 4)->nullable();
                // NULL means "not known yet" and must never be read as zero.
                $table->decimal('sale_price', 16, 4)->nullable();
                $table->string('unit', 20);
                $table->foreignId('site_id')->nullable()->constrained()->restrictOnDelete();
                $table->string('section', 200)->nullable();
                $table->string('name', 300)->nullable();
                $table->string('spec', 300)->nullable();
                $table->string('kind', 10)->nullable();
                $table->string('note', 300)->nullable();
                $table->decimal('purchase_price', 16, 4)->nullable();
                $table->decimal('labor_price', 16, 4)->nullable();
                // Written when it comes into force, so that its page always says what it has changed.
                $table->decimal('was_quantity', 16, 4)->nullable();
                $table->decimal('was_price', 16, 4)->nullable();
                $table->uuid('form_key')->nullable()->unique();
                $table->timestamps();
                $table->unique(['change_id', 'estimate_line_id', 'what']);
            });

            Schema::create('change_tasks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('change_id')->constrained()->cascadeOnDelete();
                $table->foreignId('task_id')->index()->constrained('schedule_tasks')->restrictOnDelete();
                // NULL: the work leaves the schedule.
                $table->decimal('quantity', 16, 4)->nullable();
                $table->integer('starts')->default(0);
                $table->integer('ends')->default(0);
                $table->unique(['change_id', 'task_id']);
            });

            Schema::create('change_answers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('change_id')->index()->constrained()->cascadeOnDelete();
                // What the customer has read. It never changes, whatever becomes of the change itself.
                $table->string('what', 1000);
                $table->json('lines');
                $table->decimal('amount', 16, 2);
                // Whether VAT is in the sum, as the contract said it on that day.
                $table->string('vat', 20);
                $table->string('amount_reason', 300)->nullable();
                $table->integer('days');
                $table->string('days_reason', 300)->nullable();
                // Photos and papers that they could open beside it, by number.
                $table->json('files')->nullable();
                $table->date('answer_by')->nullable();
                $table->foreignId('sent_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('sent_at')->nullable();
                // To have seen it is not to have agreed to it.
                $table->foreignId('seen_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('seen_at')->nullable();
                $table->string('answer', 3)->nullable();
                $table->string('comment', 1000)->nullable();
                $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
                $table->timestamp('answered_at')->nullable();
                // By this answer the change came into force. The customer may have agreed to other numbers before and after it.
                $table->boolean('in_force')->default(false);
                // Only on paper: who has signed it and when. "user_id" is then the one who wrote it down here.
                $table->string('name', 150)->nullable();
                $table->date('dated_on')->nullable();
                $table->uuid('form_key')->unique();
                $table->timestamps();
            });

            // In the words of the database: for a link Laravel would rebuild the whole table in SQLite, and the indexes with conditions would lose them.
            DB::statement('alter table extra_materials add column line_id bigint null references estimate_lines (id) on delete restrict');
            // Nearly all rows have none of these links, see 2026_12_24_000004_index_more_columns.
            foreach ([['extra_materials', 'line_id'], ['change_lines', 'from_line_id'], ['change_lines', 'extra_material_id']] as [$table, $column]) {
                DB::statement("create index {$table}_{$column}_index on {$table} ({$column}) where {$column} is not null");
            }
        });
    }

    public function down(): void
    {
        DB::statement('drop index extra_materials_line_id_index');
        DB::statement('alter table extra_materials drop column line_id');
        DB::table('attachments')->whereIn('attachable_type', ['change', 'change_answer'])->delete();
        DB::table('notifications')->where('type', 'change')->orWhere('type', 'like', 'change_%')->delete();
        // Without the changes nobody knows this word.
        foreach (['estimates', 'estimate_versions'] as $table) {
            DB::table($table)->where('origin', 'change')->update(['origin' => 'update']);
        }
        foreach (['change_answers', 'change_tasks', 'change_lines', 'changes'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('project_user', fn (Blueprint $table) => $table->dropColumn('may_agree'));
    }
};
