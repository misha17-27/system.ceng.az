<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * An invoice gives its price to a receipt that has none. It is looked up and not copied:
 * once the invoice is cancelled, the price is unknown again.
 */
class InvoicePrices
{
    /** @var array<int, mixed> by receipt line */
    private array $linked = [];

    /** @var array<string, mixed> the latest one by "supplier.position" */
    private array $latest = [];

    public function __construct(int $projectId)
    {
        $rows = DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.status', 'posted')->where('invoice_lines.project_id', $projectId)
            ->orderBy('invoices.dated_on')->orderBy('invoices.id')->orderBy('invoice_lines.id')
            ->get(['supplier_id', 'receipt_line_id', 'estimate_line_id', 'extra_material_id', 'price']);
        foreach ($rows as $row) {
            $this->latest["{$row->supplier_id}.".Supply::ref($row)] = $row->price;
            if ($row->receipt_line_id !== null) {
                $this->linked[$row->receipt_line_id] = $row->price;
            }
        }
    }

    /** Null if no invoice has it either. The customer's own material has no supplier and gets no price. */
    public function of(?int $receiptLineId, ?int $supplierId, string $ref): mixed
    {
        return $supplierId === null ? null : $this->linked[$receiptLineId] ?? $this->latest["{$supplierId}.{$ref}"] ?? null;
    }
}
