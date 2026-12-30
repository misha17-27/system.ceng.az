<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What of the material in the store is kept for a building or a request, what moves from one building to another, and what is used up the moment it arrives. */
return new class extends Migration
{
    /** Links that are nearly always empty, by table: the column and the table that it leads to. */
    private const LINKS = ['stock_movements' => ['for_site_id' => 'sites', 'transfer_id' => 'transfers'], 'material_request_lines' => ['for_site_id' => 'sites']];

    /** An index of only the rows that have something, see 2026_12_24_000004. */
    private const INDEXES = [
        // What was handed out for the buildings and used up in them is counted from this index alone, see Handed::of().
        'stock_movements_for_site_index' => 'stock_movements (project_id, estimate_line_id, extra_material_id, owner, for_site_id, kind, from_place, to_place, quantity) where for_site_id is not null',
        'stock_movements_transfer_id_index' => 'stock_movements (transfer_id) where transfer_id is not null',
        'material_request_lines_for_site_id_index' => 'material_request_lines (for_site_id) where for_site_id is not null',
        'stock_reserves_extra_material_id_index' => 'stock_reserves (extra_material_id) where extra_material_id is not null',
        'stock_reserves_request_line_id_index' => 'stock_reserves (request_line_id) where request_line_id is not null',
        'stock_reserves_movement_id_index' => 'stock_reserves (movement_id) where movement_id is not null',
        'transfers_estimate_line_id_index' => 'transfers (estimate_line_id) where estimate_line_id is not null',
        'transfers_extra_material_id_index' => 'transfers (extra_material_id) where extra_material_id is not null',
        'transfers_to_line_id_index' => 'transfers (to_line_id) where to_line_id is not null',
        'transfers_to_extra_id_index' => 'transfers (to_extra_id) where to_extra_id is not null',
    ];

    public function up(): void
    {
        // In SQLite a migration has no transaction of its own: stopped halfway it could never be run again, and start.bat would not go on.
        DB::transaction(function () {
            // From the store of one building to the store of another: what leaves, what arrives, and who has allowed it.
            Schema::create('transfers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained()->restrictOnDelete();
                $table->unsignedInteger('number');
                $table->foreignId('site_id')->constrained()->restrictOnDelete();
                $table->foreignId('estimate_line_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('extra_material_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('to_site_id')->constrained('sites')->restrictOnDelete();
                $table->foreignId('to_line_id')->nullable()->constrained('estimate_lines')->restrictOnDelete();
                $table->foreignId('to_extra_id')->nullable()->constrained('extra_materials')->restrictOnDelete();
                $table->string('owner', 10);
                $table->decimal('quantity', 16, 4);
                $table->date('happened_on');
                $table->string('reason', 300);
                $table->string('status', 12);
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->string('decide_reason', 300)->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 300)->nullable();
                $table->uuid('form_key')->unique();
                $table->timestamps();
                $table->unique(['project_id', 'number']);
            });

            // In the words of the database: for a link Laravel would rebuild the whole table in SQLite, and the indexes with conditions would lose them.
            foreach (self::LINKS as $name => $columns) {
                foreach ($columns as $column => $of) {
                    DB::statement("alter table {$name} add column {$column} bigint null references {$of} (id) on delete restrict");
                }
            }

            // Like the stock itself it is never stored as a number: every row puts something aside or takes it back, and their sum is what is kept.
            Schema::create('stock_reserves', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained()->restrictOnDelete();
                $table->foreignId('site_id')->constrained()->restrictOnDelete();
                $table->foreignId('estimate_line_id')->nullable()->index()->constrained()->restrictOnDelete();
                $table->foreignId('extra_material_id')->nullable()->constrained()->restrictOnDelete();
                // The building it is kept for. NULL: it was taken for a request that does not know the building yet.
                $table->foreignId('for_site_id')->nullable()->constrained('sites')->restrictOnDelete();
                $table->string('owner', 10);
                $table->decimal('quantity', 16, 4);
                // Taken for this line of a request. "is_claim" tells it from what this line has taken out of the part that was set aside by hand.
                $table->foreignId('request_line_id')->nullable()->constrained('material_request_lines')->restrictOnDelete();
                $table->boolean('is_claim')->default(false);
                $table->foreignId('movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
                // "cut": the buyer had wanted to take it from the store, and since this movement it is to be bought. "free": somebody has let it go, because it was not needed there any more. "before": the request had had it before anything was kept, see letGo().
                $table->string('cause', 10)->nullable();
                // How much more was ordered for the line than it needed until it was cut. That was not ordered instead of what is lost.
                $table->decimal('spare', 16, 4)->nullable();
                $table->string('reason', 300)->nullable();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->uuid('form_key')->nullable()->unique();
                $table->timestamp('created_at')->nullable();
                $table->index(['project_id', 'estimate_line_id', 'extra_material_id', 'owner', 'for_site_id', 'is_claim', 'request_line_id', 'quantity'], 'stock_reserves_kept_index');
            });

            // Concrete and the like never lie in the store: how much of a received line was used up at once, and in which building.
            Schema::create('receipt_uses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('receipt_line_id')->constrained()->cascadeOnDelete();
                $table->foreignId('site_id')->constrained()->restrictOnDelete();
                $table->decimal('quantity', 16, 4);
                $table->unique(['receipt_line_id', 'site_id']);
            });
            // All of it, however much it will be, in the building of its own position.
            Schema::table('receipt_lines', fn (Blueprint $table) => $table->boolean('used_up')->default(false));

            // When somebody decided that nothing more will be done of a work: it was called finished, or it left the schedule or the estimate. What its building asks for later is for something else.
            Schema::table('schedule_tasks', fn (Blueprint $table) => $table->timestamp('over_at')->nullable());

            foreach (self::INDEXES as $name => $definition) {
                DB::statement("create index {$name} on {$definition}");
            }

            // What the reports have used of the general material belongs to the buildings of these reports.
            DB::statement("update stock_movements set for_site_id = (select daily_reports.site_id from report_materials join daily_reports on daily_reports.id = report_materials.report_id where report_materials.id = stock_movements.report_material_id)
                where kind = 'use' and report_material_id is not null and site_id in (select id from sites where code = 'UM')");
            $this->rememberEnds();
            $this->letGo();
        });
    }

    /** The works that somebody has ended before. A work of which everything was done by then had ended with its last report. */
    private function rememberEnds(): void
    {
        $isLeft = "quantity > (select coalesce(sum(report_works.quantity + extra_quantity), 0) from report_works join daily_reports on daily_reports.id = report_works.report_id where report_works.estimate_line_id = schedule_tasks.estimate_line_id and daily_reports.status = 'approved'
            and not exists (select 1 from daily_reports as newer where newer.corrects_id = daily_reports.id and newer.status = 'approved'))";
        DB::statement("update schedule_tasks set over_at = (select estimate_versions.created_at from estimate_lines join estimate_versions on estimate_versions.estimate_id = estimate_lines.estimate_id and estimate_versions.version = estimate_lines.removed_in - 1
            where estimate_lines.id = schedule_tasks.estimate_line_id) where quantity is not null and estimate_line_id in (select id from estimate_lines where removed_in is not null) and {$isLeft}");
        DB::statement("update schedule_tasks set over_at = (select created_at from schedule_versions where schedule_versions.project_id = schedule_tasks.project_id and number = schedule_tasks.removed_in) where quantity is not null and removed_in is not null and over_at is null and {$isLeft}");
        foreach (DB::table('schedule_versions')->where('reason', 'like', 'İş bitib. %')->orderBy('id')->get(['changes', 'created_at']) as $version) {
            DB::table('schedule_tasks')->whereIntegerInRaw('id', array_column(json_decode($version->changes, true), 'id'))->whereNull('removed_in')->update(['over_at' => $version->created_at]);
        }
    }

    /** Until now nothing was kept for a request, neither of what the buyer wanted to take from the store nor of what came for it. It has had all that, so only what it still lacks will be kept when the next lorry comes. */
    private function letGo(): void
    {
        $came = "(select coalesce(sum(case when to_place is null then -stock_movements.quantity else stock_movements.quantity end), 0) from purchase_order_lines join receipt_lines on receipt_lines.order_line_id = purchase_order_lines.id
            join stock_movements on stock_movements.receipt_line_id = receipt_lines.id where purchase_order_lines.request_line_id = material_request_lines.id and stock_movements.kind in ('receipt', 'supplier_return'))";
        $lines = DB::table('material_request_lines')->join('material_requests', 'material_requests.id', '=', 'request_id')->leftJoin('estimate_lines', 'estimate_lines.id', '=', 'estimate_line_id')->leftJoin('extra_materials', 'extra_materials.id', '=', 'extra_material_id')
            ->whereNotNull('stock_quantity')->where('material_request_lines.status', '!=', 'cancelled')
            // A closed request may wait for more than it has asked for.
            ->where(fn ($query) => $query->whereIn('material_requests.status', ['sent', 'partial'])->orWhereExists(fn ($order) => $order->from('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'order_id')->whereColumn('request_line_id', 'material_request_lines.id')->whereIn('purchase_orders.status', ['ordered', 'partial'])))
            ->selectRaw("material_requests.project_id, coalesce(estimate_lines.site_id, extra_materials.site_id) as site_id, estimate_line_id, extra_material_id, material_request_lines.id as line, material_requests.user_id, material_request_lines.created_at, stock_quantity + {$came} as had");
        foreach (['had' => 'null', '-had' => "'before'"] as $quantity => $cause) {
            DB::table('stock_reserves')->insertUsing(['project_id', 'site_id', 'estimate_line_id', 'extra_material_id', 'owner', 'quantity', 'request_line_id', 'is_claim', 'cause', 'user_id', 'created_at'],
                DB::query()->fromSub($lines, 'served')->where('had', '>', 0)->selectRaw("project_id, site_id, estimate_line_id, extra_material_id, 'company', {$quantity}, line, true, {$cause}, user_id, created_at"));
        }
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::table('notifications')->whereIn('type', ['handout', 'reserve', 'transfer_ask', 'transfer_answer', 'order_check'])->delete();
            foreach (array_keys(self::INDEXES) as $name) {
                DB::statement("drop index {$name}");
            }
            Schema::dropIfExists('receipt_uses');
            Schema::table('receipt_lines', fn (Blueprint $table) => $table->dropColumn('used_up'));
            Schema::table('schedule_tasks', fn (Blueprint $table) => $table->dropColumn('over_at'));
            Schema::dropIfExists('stock_reserves');
            foreach (self::LINKS as $name => $columns) {
                foreach (array_keys($columns) as $column) {
                    DB::statement("alter table {$name} drop column {$column}");
                }
            }
            Schema::dropIfExists('transfers');
        });
    }
};
