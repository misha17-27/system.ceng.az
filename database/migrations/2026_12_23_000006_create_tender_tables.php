<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What a line of an estimate says. It is copied where it must not change any more. */
    private function line(Blueprint $table): void
    {
        $table->foreignId('site_id')->constrained()->restrictOnDelete();
        $table->unsignedInteger('position');
        $table->string('seq', 20);
        $table->string('section', 200);
        $table->string('name', 300);
        $table->string('spec', 300)->nullable();
        $table->string('kind', 10);
        $table->string('unit', 20);
        $table->decimal('quantity', 16, 4);
        $table->decimal('sale_price', 16, 4)->nullable();
        $table->decimal('purchase_price', 16, 4)->nullable();
        $table->decimal('labor_price', 16, 4)->nullable();
    }

    public function up(): void
    {
        // Only in a tender: the customer's estimate may come without prices. NULL means "not known yet".
        Schema::table('estimate_lines', fn (Blueprint $table) => $table->decimal('sale_price', 16, 4)->nullable()->change());

        Schema::table('estimates', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
            $table->string('origin', 10)->default('file');
            // A repeated press finds the estimate that the first one has made.
            $table->uuid('form_key')->nullable()->unique();
        });

        // What was corrected in a contract is written down whole, and its words are longer than one line.
        Schema::table('log_entries', fn (Blueprint $table) => $table->text('text')->change());

        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 10);
            // The sum of a version that is approved and does not change any more.
            $table->decimal('amount', 16, 2)->nullable();
            // For whom and for what it was approved. The tender's card may change later.
            $table->string('customer_name', 200)->nullable();
            $table->string('object_name', 200)->nullable();
            $table->string('object_address', 250)->nullable();
            $table->string('tender_number', 60)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('return_reason', 300)->nullable();
            $table->date('submitted_on')->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->unique(['project_id', 'version']);
        });

        Schema::create('offer_prices', function (Blueprint $table) {
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('estimate_line_id')->constrained()->cascadeOnDelete();
            $table->decimal('price', 16, 4)->nullable();
            $table->primary(['offer_id', 'estimate_line_id']);
        });

        Schema::create('offer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            // A line typed by hand or a whole estimate may be deleted later. What was offered stays, and the number of the estimate still holds its lines together.
            $table->foreignId('estimate_line_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('estimate_id');
            $table->string('estimate_number', 60);
            $table->string('estimate_vat', 20);
            $this->line($table);
            $table->index(['offer_id', 'estimate_line_id']);
        });

        Schema::create('tenders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->restrictOnDelete();
            $table->string('number', 60)->nullable();
            $table->date('due_on')->nullable();
            $table->foreignId('responsible_id')->constrained('users')->restrictOnDelete();
            $table->string('representative', 200)->nullable();
            $table->string('outcome', 10)->nullable();
            $table->foreignId('offer_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('decided_on')->nullable();
            $table->string('reason', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('number', 60);
            $table->date('dated_on');
            $table->decimal('amount', 16, 2);
            $table->string('vat', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('payment_terms', 1000)->nullable();
            $table->decimal('advance', 16, 2)->nullable();
            $table->decimal('retention', 5, 2)->nullable();
            // As it was on the day of the contract: the sum it is compared with (if there was an estimate), the planned cost and the lines it leaves out.
            $table->decimal('estimate_amount', 16, 2)->nullable();
            $table->string('difference_reason', 300)->nullable();
            $table->decimal('budget', 16, 2);
            $table->unsignedInteger('unpriced');
            // The customer's card may change later, the signed contract does not.
            $table->string('customer_name', 200);
            $table->string('customer_voen', 20)->nullable();
            $table->string('customer_address', 250)->nullable();
            $table->string('representative', 200)->nullable();
            $table->foreignId('manager_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_line_id')->constrained()->cascadeOnDelete();
            $table->string('field', 20);
            $table->decimal('old_price', 16, 4)->nullable();
            $table->decimal('new_price', 16, 4)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::create('estimate_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('origin', 10);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['estimate_id', 'version']);
        });

        Schema::create('estimate_version_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('estimate_line_id')->constrained()->restrictOnDelete();
            $this->line($table);
        });
    }

    public function down(): void
    {
        foreach (['estimate_version_lines', 'estimate_versions', 'price_changes', 'contracts', 'tenders', 'offer_lines', 'offer_prices', 'offers'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('estimates', function (Blueprint $table) {
            $table->dropUnique(['form_key']);
            $table->dropColumn(['version', 'origin', 'form_key']);
        });
        DB::table('log_entries')->whereRaw('length(text) > 300')->update(['text' => DB::raw('substr(text, 1, 300)')]);
        Schema::table('log_entries', fn (Blueprint $table) => $table->string('text', 300)->change());
        DB::table('estimate_lines')->whereNull('sale_price')->update(['sale_price' => 0]);
        Schema::table('estimate_lines', fn (Blueprint $table) => $table->decimal('sale_price', 16, 4)->nullable(false)->change());
    }
};
