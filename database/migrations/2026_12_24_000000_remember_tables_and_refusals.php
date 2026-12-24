<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the rows of an Excel table of volumes said when it was loaded last, and which volume each of them is. The same table is often filled in further and loaded once more,
        // and by then a volume may have been corrected, linked with another line of the estimate or deleted on the page.
        Schema::create('drawing_tables', function (Blueprint $table) {
            $table->id();
            // The first version of the document: a table stays good for the next ones.
            $table->foreignId('drawing_id')->constrained()->cascadeOnDelete();
            // The mark that a table gets when it is taken from the page. Empty if that is lost: then only the person's own tables are known.
            $table->string('token', 20);
            $table->foreignId('user_id')->index()->constrained()->restrictOnDelete();
            $table->longText('rows');
            $table->timestamps();
            $table->unique(['drawing_id', 'token', 'user_id']);
        });

        // Lines of the estimate that somebody has said a volume is not: it is never matched with them by itself again.
        Schema::table('drawing_lines', fn (Blueprint $table) => $table->json('refused')->nullable());

        // The newest line there was at the moment when this one left the estimate: only a later one can have come in its place.
        Schema::table('estimate_lines', fn (Blueprint $table) => $table->unsignedBigInteger('removed_after')->nullable());

        // The newest line of the estimate when it was decided: if a later one is called the same, somebody has to look again.
        Schema::table('differences', fn (Blueprint $table) => $table->unsignedBigInteger('newest_line')->nullable());
    }

    public function down(): void
    {
        Schema::table('differences', fn (Blueprint $table) => $table->dropColumn('newest_line'));
        Schema::table('estimate_lines', fn (Blueprint $table) => $table->dropColumn('removed_after'));
        Schema::table('drawing_lines', fn (Blueprint $table) => $table->dropColumn('refused'));
        Schema::dropIfExists('drawing_tables');
    }
};
