<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            // The building is that of the line.
            $table->foreignId('estimate_line_id')->index()->constrained()->restrictOnDelete();
            $table->string('title', 300);
            $table->foreignId('responsible_id')->index()->constrained('users')->restrictOnDelete();
            $table->string('executor', 150)->nullable();
            $table->string('resource', 300)->nullable();
            // The plan in force. NULL until it is approved for the first time.
            $table->decimal('quantity', 16, 4)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // The plan is counted from this day on, and so much had been done by then: the days of a work can change while it goes on.
            $table->date('from_on')->nullable();
            $table->decimal('from_quantity', 16, 4)->nullable();
            // The plan as it was approved for the first time.
            $table->decimal('first_quantity', 16, 4)->nullable();
            $table->date('first_starts_on')->nullable();
            $table->date('first_ends_on')->nullable();
            // What waits to be approved. NULL where nothing changes.
            $table->decimal('new_quantity', 16, 4)->nullable();
            $table->date('new_starts_on')->nullable();
            $table->date('new_ends_on')->nullable();
            $table->boolean('is_leaving')->default(false);
            // The version of the schedule that does not have it any more.
            $table->unsignedInteger('removed_in')->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('schedule_links', function (Blueprint $table) {
            $table->foreignId('task_id')->constrained('schedule_tasks')->cascadeOnDelete();
            $table->foreignId('previous_id')->index()->constrained('schedule_tasks')->cascadeOnDelete();
            $table->primary(['task_id', 'previous_id']);
        });

        // What was done of a line when its plan was approved last, and by which of its works: that stays so. No work: it was done before there was a plan, or by a work that has left.
        Schema::create('schedule_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('estimate_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('task_id')->nullable()->index()->constrained('schedule_tasks')->cascadeOnDelete();
            $table->decimal('quantity', 16, 4);
            // The part of it from reports that were approved by then. The rest was waiting for the manager.
            $table->decimal('approved', 16, 4);
            // The day of that approval.
            $table->date('until');
            $table->unique(['estimate_line_id', 'task_id']);
        });

        Schema::create('schedule_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            // The first one needs no reason. For a work that has ended there is a little more than the person has typed, see Planning::finish().
            $table->string('reason', 320)->nullable();
            // What each work was before and what it is since then.
            $table->json('changes');
            $table->date('ends_on')->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
        });

        Schema::create('schedule_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('schedule_tasks')->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('extra_material_id')->nullable()->index()->constrained()->restrictOnDelete();
            // NULL when it is the line of the work itself: then as much is needed as there is work.
            $table->decimal('quantity', 16, 4)->nullable();
            // The volume of the work for which that quantity was written. If the work becomes bigger or smaller, so does what it needs.
            $table->decimal('work_quantity', 16, 4)->nullable();
            // All of these are working days. How long the delivery takes is NULL until somebody has said it.
            $table->unsignedSmallInteger('days_before')->default(0);
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->unsignedSmallInteger('acceptance_days')->default(0);
            $table->unsignedSmallInteger('approval_days')->default(0);
            $table->unsignedSmallInteger('reserve_days')->default(0);
            $table->timestamps();
            $table->unique(['task_id', 'estimate_line_id']);
            $table->unique(['task_id', 'extra_material_id']);
        });

        // What the rows of an Excel table said when somebody loaded it last, and which work each of them is: the same table is often filled in further, corrected and loaded once more.
        Schema::create('schedule_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            // The mark that a table gets when it is taken from the page. Empty if somebody has made it themself.
            $table->string('token', 20);
            $table->foreignId('user_id')->index()->constrained()->restrictOnDelete();
            $table->longText('rows');
            $table->timestamps();
            $table->unique(['project_id', 'token', 'user_id']);
        });

        // The day on which the reminders of this project were last brought up to date.
        Schema::table('projects', fn (Blueprint $table) => $table->date('reminded_on')->nullable());
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('reminded_on'));
        // New tables count from 1 again: what is left of the old ones would be taken for something of the new ones.
        DB::table('notifications')->whereIn('type', ['work_start', 'work_late', 'work_material', 'purchase', 'delivery'])->delete();
        Schema::dropIfExists('schedule_tables');
        Schema::dropIfExists('schedule_materials');
        Schema::dropIfExists('schedule_versions');
        Schema::dropIfExists('schedule_shares');
        Schema::dropIfExists('schedule_links');
        Schema::dropIfExists('schedule_tasks');
    }
};
