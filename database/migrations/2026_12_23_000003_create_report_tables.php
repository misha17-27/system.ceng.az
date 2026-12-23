<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->string('weather', 10);
            $table->unsignedInteger('workers');
            $table->string('idle_reason', 300)->nullable();
            $table->decimal('lost_hours', 8, 2)->nullable();
            $table->string('plan_tomorrow', 1000)->nullable();
            $table->string('status', 12);
            $table->string('return_reason', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            // A correction is a new report. It replaces the approved one when it is approved itself.
            $table->foreignId('corrects_id')->nullable()->index()->constrained('daily_reports')->restrictOnDelete();
            $table->string('correction_reason', 300)->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->index(['project_id', 'work_date']);
            $table->index(['site_id', 'user_id', 'work_date']);
        });

        Schema::create('report_works', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->constrained('daily_reports')->cascadeOnDelete();
            $table->foreignId('estimate_line_id')->index()->constrained()->restrictOnDelete();
            $table->decimal('quantity', 16, 4);
            // What went over the estimate moves here when the report is approved.
            $table->decimal('extra_quantity', 16, 4)->default(0);
            $table->unique(['report_id', 'estimate_line_id']);
        });

        Schema::create('report_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->index()->constrained('daily_reports')->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('extra_material_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('owner', 10);
            $table->decimal('quantity', 16, 4);
        });

        // The document of a "use" movement, as receipt_line_id is of a receipt.
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('report_material_id')->nullable()->index()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('report_material_id');
        });
        foreach (['report_materials', 'report_works', 'daily_reports'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
