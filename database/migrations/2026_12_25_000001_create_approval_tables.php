<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the customer has to agree to before it is bought, and what the customer has said. */
return new class extends Migration
{
    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            Schema::table('project_user', fn (Blueprint $table) => $table->boolean('may_approve')->default(false));

            // The whole project, a section of the estimate or one position: what is filled says which. Nothing filled is the whole project.
            Schema::create('approval_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
                $table->string('section', 200)->nullable();
                $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->cascadeOnDelete();
                $table->foreignId('extra_material_id')->nullable()->index()->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->timestamps();
            });

            // One row is one version of a request. What was decided about it never changes: something else takes a new version.
            Schema::create('approvals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained()->restrictOnDelete();
                $table->unsignedInteger('number');
                $table->unsignedSmallInteger('version')->default(1);
                $table->string('status', 12);
                // What the customer has said: approved, refused or changes. It stays even if the version is cancelled later.
                $table->string('answer', 12)->nullable();
                $table->date('decide_by');
                $table->string('effect', 300)->nullable();
                $table->string('note', 1000)->nullable();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->string('return_reason', 300)->nullable();
                $table->foreignId('sent_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('sent_at')->nullable();
                // To have seen it is not to have agreed to it.
                $table->foreignId('seen_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('seen_at')->nullable();
                $table->string('comment', 1000)->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('decided_at')->nullable();
                // Only for an answer on paper: who has signed it and when. "decided_by" is then the one who wrote it down here.
                $table->string('decided_name', 150)->nullable();
                $table->date('decided_on')->nullable();
                $table->string('cancel_reason', 300)->nullable();
                // The next version is begun with one press and has no form: its number tells it apart.
                $table->uuid('form_key')->nullable()->unique();
                $table->timestamps();
                $table->unique(['project_id', 'number', 'version']);
            });

            // The same material may stand in several buildings: one request asks for all of them.
            Schema::create('approval_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('approval_id')->constrained()->cascadeOnDelete();
                $table->foreignId('site_id')->constrained()->restrictOnDelete();
                $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->restrictOnDelete();
                $table->foreignId('extra_material_id')->nullable()->index()->constrained()->restrictOnDelete();
                $table->decimal('quantity', 16, 4);
                $table->unique(['approval_id', 'estimate_line_id']);
                $table->unique(['approval_id', 'extra_material_id']);
            });

            // The first one is what the company proposes, the others are what the customer may choose instead.
            Schema::create('approval_options', function (Blueprint $table) {
                $table->id();
                $table->foreignId('approval_id')->index()->constrained()->cascadeOnDelete();
                $table->string('name', 300);
                $table->string('brand', 150)->nullable();
                $table->string('model', 150)->nullable();
                $table->string('spec', 1000)->nullable();
                $table->string('colour', 100)->nullable();
                $table->string('size', 100)->nullable();
                // The price that the contract wants agreed with the customer. NULL: nobody asks them about a price.
                $table->decimal('price', 16, 4)->nullable();
                $table->boolean('is_chosen')->default(false);
                $table->uuid('form_key')->nullable()->unique();
                $table->timestamps();
            });

            Schema::table('receipt_lines', function (Blueprint $table) {
                // Whether what came is what the customer agreed to, and how it differs. NULL: nobody had to say.
                $table->boolean('fits')->nullable();
                $table->string('misfit', 300)->nullable();
            });
            foreach (['purchase_order_lines', 'receipt_lines'] as $name) {
                // In the words of the database: for a link Laravel would rebuild the whole table in SQLite, and the indexes with conditions would lose them.
                DB::statement("alter table {$name} add column approval_id bigint null references approvals (id) on delete restrict");
                DB::statement("create index {$name}_approval_id_index on {$name} (approval_id) where approval_id is not null");
            }
        });
    }

    public function down(): void
    {
        foreach (['purchase_order_lines', 'receipt_lines'] as $name) {
            DB::statement("drop index {$name}_approval_id_index");
            DB::statement("alter table {$name} drop column approval_id");
        }
        DB::table('attachments')->whereIn('attachable_type', ['approval', 'approval_option'])->delete();
        DB::table('notifications')->where('type', 'like', 'approval_%')->orWhere('type', 'misfit')->delete();
        Schema::table('receipt_lines', fn (Blueprint $table) => $table->dropColumn(['fits', 'misfit']));
        foreach (['approval_options', 'approval_items', 'approvals', 'approval_rules'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('project_user', fn (Blueprint $table) => $table->dropColumn('may_approve'));
    }
};
