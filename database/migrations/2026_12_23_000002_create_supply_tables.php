<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A position is a line of the estimate or a material outside it: exactly one of the two is filled. */
    private function item(Blueprint $table): void
    {
        $table->foreignId('site_id')->constrained()->restrictOnDelete();
        $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
        $table->foreignId('extra_material_id')->nullable()->constrained()->restrictOnDelete();
    }

    public function up(): void
    {
        // form_key comes with the form: pressing the button twice finds what is already made.
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('voen', 20)->nullable();
            $table->string('contact', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address', 250)->nullable();
            $table->string('categories', 300)->nullable();
            $table->unsignedSmallInteger('payment_days')->nullable();
            $table->string('note', 300)->nullable();
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('extra_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('site_id')->constrained()->restrictOnDelete();
            $table->string('name', 300);
            $table->string('unit', 20);
            $table->foreignId('parent_line_id')->nullable()->constrained('estimate_lines')->restrictOnDelete();
            $table->string('reason', 300);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('material_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 12);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
        });

        Schema::create('material_request_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->index()->constrained('material_requests')->cascadeOnDelete();
            $this->item($table);
            $table->decimal('quantity', 16, 4);
            $table->date('needed_on');
            $table->string('note', 300)->nullable();
            $table->string('excess_reason', 300)->nullable();
            $table->string('status', 12);
            // NULL until the buyer decides. What is not taken from the store is to be bought.
            $table->decimal('stock_quantity', 16, 4)->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->index('estimate_line_id');
            $table->index('extra_material_id');
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->index()->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('expected_on')->nullable();
            $table->decimal('delivery_cost', 16, 2)->nullable();
            $table->string('terms', 300)->nullable();
            $table->string('status', 12);
            $table->timestamp('ordered_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
            $table->unique(['project_id', 'number']);
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('request_line_id')->index()->constrained('material_request_lines')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->decimal('price', 16, 4)->nullable();
            $table->string('excess_reason', 300)->nullable();
            $table->unique(['order_id', 'request_line_id']);
        });

        // A receipt without posted_at is a draft: it has no movements and changes no balance.
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->index()->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('waybill_number', 60)->nullable();
            $table->date('received_on');
            $table->string('source', 10);
            $table->timestamp('posted_at')->nullable();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('order_line_id')->nullable()->index()->constrained('purchase_order_lines')->restrictOnDelete();
            $this->item($table);
            $table->decimal('quantity', 16, 4);
            // NULL means "not known yet" and must never be read as zero.
            $table->decimal('price', 16, 4)->nullable();
            $table->uuid('form_key')->nullable()->unique();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $this->item($table);
            $table->string('owner', 10);
            $table->string('kind', 20);
            $table->string('from_place', 10)->nullable();
            $table->string('to_place', 10)->nullable();
            $table->decimal('quantity', 16, 4);
            $table->decimal('unit_price', 16, 4)->nullable();
            $table->foreignId('receipt_line_id')->nullable()->index()->constrained()->restrictOnDelete();
            // One movement can be turned back only once.
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('given_by', 150)->nullable();
            $table->string('taken_by', 150)->nullable();
            $table->string('reason', 300)->nullable();
            $table->date('happened_on');
            $table->uuid('form_key')->nullable()->unique();
            $table->timestamp('created_at');
            $table->index(['project_id', 'estimate_line_id']);
            $table->index(['project_id', 'extra_material_id']);
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->string('attachable_type', 40);
            $table->unsignedBigInteger('attachable_id');
            $table->string('path');
            $table->string('original_name', 200);
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->boolean('visible_to_customer')->default(false);
            $table->timestamps();
            $table->index(['attachable_type', 'attachable_id']);
        });
    }

    public function down(): void
    {
        foreach (['attachments', 'stock_movements', 'receipt_lines', 'receipts', 'purchase_order_lines', 'purchase_orders', 'material_request_lines', 'material_requests', 'extra_materials', 'suppliers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
