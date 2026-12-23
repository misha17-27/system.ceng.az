<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Tasks, notifications, and since when each foreman has to write daily reports. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->string('title', 200);
            $table->string('comment', 1000)->nullable();
            $table->foreignId('assignee_id')->constrained('users')->restrictOnDelete();
            $table->date('due_on');
            $table->string('status', 12);
            $table->timestamp('done_at')->nullable();
            // What the assignee wrote when it was done.
            $table->string('answer', 1000)->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->index(['project_id', 'status']);
            $table->index(['assignee_id', 'status']);
        });

        // Laravel's own table with two columns more: the project hides a notification from those who left the team,
        // and by the subject it is found again when the matter is settled.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 20);
            $table->string('notifiable_type', 40);
            $table->unsignedBigInteger('notifiable_id');
            $table->foreignId('project_id')->index()->constrained()->cascadeOnDelete();
            $table->string('subject', 40)->index();
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['notifiable_type', 'notifiable_id', 'type', 'subject']);
        });

        // Roles, teams and projects change, and what was expected of a person last month must not change with them.
        Schema::create('report_duties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
        });
        $foremen = DB::table('users')->where('is_active', true)
            ->whereExists(fn (Builder $query) => $query->from('user_roles')->whereColumn('user_id', 'users.id')->where('role', 'foreman'))
            ->whereExists(fn (Builder $query) => $query->from('project_user')->join('projects', 'projects.id', '=', 'project_user.project_id')->whereColumn('project_user.user_id', 'users.id')->where('projects.status', 'active'))
            ->pluck('id');
        DB::table('report_duties')->insert($foremen->map(fn (int $id) => ['user_id' => $id, 'starts_on' => today()->format('Y-m-d')])->all());
    }

    public function down(): void
    {
        foreach (['report_duties', 'notifications', 'tasks'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
