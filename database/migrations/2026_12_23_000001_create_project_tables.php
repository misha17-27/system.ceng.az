<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('sector', 10);
            $table->string('voen', 20)->nullable();
            $table->string('contact', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address', 250)->nullable();
            $table->timestamps();
        });

        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 200);
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('address', 250)->nullable();
            $table->string('status', 12);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });

        Schema::create('project_user', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'user_id']);
        });

        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('code', 12);
            $table->string('name', 150);
            $table->timestamps();
            $table->unique(['project_id', 'code']);
        });

        Schema::create('estimates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->string('number', 60);
            $table->date('dated_on')->nullable();
            $table->string('vat', 20);
            $table->string('file');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
        });

        Schema::create('estimate_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('seq', 20);
            $table->string('section', 200);
            $table->string('name', 300);
            $table->string('spec', 300)->nullable();
            $table->string('kind', 10);
            $table->string('unit', 20);
            $table->decimal('quantity', 16, 4);
            $table->decimal('sale_price', 16, 4);
            // NULL means "not known yet" and must never be read as zero.
            $table->decimal('purchase_price', 16, 4)->nullable();
            $table->decimal('labor_price', 16, 4)->nullable();
            $table->string('note', 300)->nullable();
            $table->unique(['estimate_id', 'site_id', 'seq']);
        });

        Schema::create('import_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('filename', 200);
            $table->string('file');
            $table->longText('data');
            $table->timestamps();
        });

        Schema::create('log_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('text', 300);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['log_entries', 'import_drafts', 'estimate_lines', 'estimates', 'sites', 'project_user', 'projects', 'customers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
