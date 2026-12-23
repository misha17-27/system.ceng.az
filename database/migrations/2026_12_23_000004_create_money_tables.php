<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Invoices, expenses, the cash box and the bank. Debts and balances are not here: they are counted from these rows. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('number', 60);
            $table->date('dated_on');
            $table->date('due_on')->nullable();
            $table->decimal('discount', 16, 2)->default(0);
            $table->decimal('delivery', 16, 2)->default(0);
            $table->decimal('total', 16, 2);
            $table->string('status', 12);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->index(['supplier_id', 'status']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('extra_material_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('receipt_line_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->decimal('quantity', 16, 4);
            // NULL only while a draft waits for the price.
            $table->decimal('price', 16, 4)->nullable();
            // This line's share of the discount and the delivery, fixed when the invoice is posted.
            $table->decimal('discount', 16, 2)->default(0);
            $table->decimal('delivery', 16, 2)->default(0);
            $table->uuid('form_key')->nullable()->unique();
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamps();
        });
        DB::table('expense_categories')->insert(array_map(
            fn (string $name) => ['name' => $name, 'created_at' => now(), 'updated_at' => now()],
            ['İş haqqı', 'Nəqliyyat', 'İcarə', 'Texnika', 'Alət', 'Rabitə', 'Yaşayış yeri', 'Subpodrat', 'Digər'],
        ));

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->string('payee', 200);
            $table->decimal('amount', 16, 2);
            $table->date('spent_on');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('kind', 4);
            $table->decimal('opening_balance', 16, 2);
            $table->date('opened_on');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('money_operations', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('from_account_id')->nullable()->index()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('to_account_id')->nullable()->index()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->decimal('amount', 16, 2);
            $table->date('happened_on')->index();
            $table->string('document', 100)->nullable();
            $table->string('reason', 300)->nullable();
            // One operation can be turned back only once.
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('money_operations')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamp('created_at');
        });

        // What a payment is for. Neither an invoice nor an expense: an advance to the supplier.
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->index()->constrained('money_operations')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('expense_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->decimal('amount', 16, 2);
        });
    }

    public function down(): void
    {
        foreach (['payment_allocations', 'money_operations', 'accounts', 'expenses', 'expense_categories', 'invoice_lines', 'invoices'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
