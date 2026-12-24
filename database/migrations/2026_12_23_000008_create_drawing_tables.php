<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every version of a document is a row of its own, together with the quantities that were read from it.
        Schema::create('drawings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            // The first version of the same document. It has none itself.
            $table->foreignId('first_id')->nullable()->constrained('drawings')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('kind', 10);
            $table->string('name', 200);
            $table->date('dated_on')->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('checked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->unique(['first_id', 'version']);
        });

        Schema::create('drawing_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drawing_id')->constrained()->cascadeOnDelete();
            // The same line in the version where it was written first: decisions hold on to that one.
            $table->foreignId('first_id')->nullable()->index()->constrained('drawing_lines')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            // The sheet, the code of the drawing or the row of the table.
            $table->string('place', 60)->nullable();
            $table->string('name', 300);
            $table->string('unit', 20);
            // NULL when it cannot be read from the drawing: somebody has to find it out.
            $table->decimal('quantity', 16, 4)->nullable();
            // The line of the estimate it speaks of, or the work it is a part of.
            $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->boolean('is_part')->default(false);
            // The line of the estimate that is called the same is another one: somebody has said so, and it is not looked for again.
            $table->boolean('is_apart')->default(false);
            // The system has found that line by its name, and nobody has said that it is the one: it is looked for again when the estimate changes.
            $table->boolean('is_found')->default(false);
            // So many units of the drawing make so many units of the estimate: 6 m are 1 piece. NULL until somebody has confirmed it.
            $table->decimal('per', 16, 6)->nullable();
            $table->decimal('factor', 16, 6)->nullable();
            $table->string('factor_unit', 20)->nullable();
            // Whoever has written or corrected it last, and when: a table that was taken before that does not overwrite it.
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('written_at');
            $table->uuid('form_key')->nullable()->unique();
            $table->index(['drawing_id', 'position']);
        });

        // What was decided about a difference. A new decision is a new row: the last one counts, the others are its history.
        Schema::create('differences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            // It is about a line of the estimate, or about something that the estimate does not have. Either of them may be deleted later: a decision stays.
            $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->nullOnDelete();
            // The lines of the drawings that it was about, by the version where they were written first.
            $table->json('lines');
            // What it looked like at that moment. When this changes, the question is open again.
            // The quantities are only shown and compared, so they are kept as text: SQLite would round long ones.
            $table->string('kind', 10);
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->string('name', 300);
            $table->string('drawn', 40)->nullable();
            $table->string('planned', 40)->nullable();
            $table->string('unit', 20);
            $table->string('source', 500);
            $table->string('decision', 10);
            $table->string('comment', 1000)->nullable();
            $table->decimal('cost', 16, 2)->nullable();
            $table->foreignId('responsible_id')->constrained('users')->restrictOnDelete();
            $table->date('due_on')->nullable();
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
        });

        // The lines of the drawings that a material was asked for because of: asked for once more, it is the same material.
        Schema::table('extra_materials', fn (Blueprint $table) => $table->json('drawing_lines')->nullable());
    }

    public function down(): void
    {
        Schema::table('extra_materials', fn (Blueprint $table) => $table->dropColumn('drawing_lines'));
        Schema::dropIfExists('differences');
        Schema::dropIfExists('drawing_lines');
        Schema::dropIfExists('drawings');
    }
};
