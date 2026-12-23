<?php

namespace App\Http\Controllers;

use App\Models\MoneyOperation;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\Supplier;
use App\Support\Debts;
use App\Support\InvoiceRows;
use App\Support\SupplierDebt;
use App\Support\Text;
use Illuminate\Http\Request;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->word($request, 'q');
        $suppliers = Supplier::orderBy('name')->get();
        foreach (array_filter(explode(' ', Text::fold($query))) as $word) {
            $suppliers = $suppliers->filter(fn (Supplier $supplier) => str_contains(Text::fold("{$supplier->name} {$supplier->voen} {$supplier->categories}"), $word));
        }

        return view('suppliers.index', compact('suppliers', 'query'));
    }

    public function show(Request $request, int $id)
    {
        $mine = $request->user()->visibleProjects()->select('projects.id');

        return view('suppliers.show', [
            'supplier' => Supplier::findOrFail($id), ...$request->user()->seesMoney() ? $this->money($request, $id) : [],
            'orders' => PurchaseOrder::with(['project', 'lines'])->where('supplier_id', $id)->whereNotNull('ordered_at')->whereIn('project_id', $mine)->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sifaris')->withQueryString()->fragment('sifarisler'),
            'receipts' => Receipt::with('project')->withCount('lines')->where('supplier_id', $id)->whereNotNull('posted_at')->whereIn('project_id', $mine)->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'qebul')->withQueryString()->fragment('qebullar'),
        ]);
    }

    /** What the supplier was invoiced for and paid, project by project. */
    private function money(Request $request, int $id): array
    {
        $projects = $request->user()->visibleProjects()->orderBy('code')->get()->keyBy('id');
        $debts = collect($request->user()->seesOrderPrices() ? Debts::load($projects->keys()->all(), $id) : [])
            ->reject(fn (SupplierDebt $debt) => $debt->invoiced->isZero() && $debt->paid->isZero())
            ->sortBy(fn (SupplierDebt $debt) => $projects[$debt->projectId]->code);

        return [
            'debts' => $debts->mapWithKeys(fn (SupplierDebt $debt) => [$projects[$debt->projectId]->title() => $debt]), 'mine' => $projects->keys()->all(),
            'invoices' => $this->paged(InvoiceRows::of($request->user(), $id), 'invoys')->fragment('invoyslar'),
            'payments' => MoneyOperation::paymentsFor($request->user())->with(PaymentController::FULL)->where('supplier_id', $id)->orderByDesc('happened_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'odenis')->withQueryString()->fragment('odenisler'),
        ];
    }

    public function create()
    {
        return view('suppliers.form', ['supplier' => new Supplier]);
    }

    public function edit(int $id)
    {
        return view('suppliers.form', ['supplier' => Supplier::findOrFail($id)]);
    }

    public function store(Request $request)
    {
        return $this->save($request, new Supplier);
    }

    public function update(Request $request, int $id)
    {
        return $this->save($request, Supplier::findOrFail($id));
    }

    private function save(Request $request, Supplier $supplier)
    {
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'voen' => 'nullable|string|max:20',
            'contact' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:250',
            'categories' => 'nullable|string|max:300',
            'payment_days' => 'nullable|integer|min:0|max:365',
            'note' => 'nullable|string|max:300',
            'form_key' => $supplier->exists ? 'exclude' : 'required|uuid',
        ], ['payment_days.integer' => 'Günlərin sayını yazın. Məsələn: 30']);
        $this->guardVersion($request, $supplier);
        if ($supplier->exists) {
            $supplier->update($data);
        } elseif (! ($supplier = Supplier::createOrFirst(['form_key' => $data['form_key']], $data))->wasRecentlyCreated) {
            return redirect()->route('suppliers.show', $supplier->id)->with('warning', 'Bu təchizatçı artıq saxlanılıb, təkrar yazılmadı. Məlumatları “Düzəliş et” ilə dəyişmək olar.');
        }
        journal("Təchizatçı saxlanıldı: {$supplier->name}");

        return redirect()->route('suppliers.show', $supplier->id)->with('success', 'Təchizatçı saxlanıldı.');
    }
}
