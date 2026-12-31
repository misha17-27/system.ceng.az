<?php

namespace App\Http\Controllers;

use App\Models\MoneyOperation;
use App\Models\Notice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\Supplier;
use App\Support\Money\InvoiceRows;
use App\Support\Money\Money;
use App\Support\Money\SupplierDebt;
use App\Support\Notices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->word($request, 'q');

        return view('suppliers.index', ['suppliers' => Supplier::matching($query)->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString(), 'query' => $query]);
    }

    public function show(Request $request, int $id)
    {
        $mine = $request->user()->visibleProjects()->select('projects.id');

        return view('suppliers.show', [
            'supplier' => Supplier::findOrFail($id), ...$request->user()->seesMoney() ? $this->money($request, $id) : [],
            'orders' => PurchaseOrder::with(['project', 'lines'])->where('supplier_id', $id)->whereNotNull('ordered_at')->whereIn('project_id', $mine)->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'sifaris')->withQueryString()->fragment('sifarisler'),
            'receipts' => Receipt::with('project')->withMaterials()->where('supplier_id', $id)->whereNotNull('posted_at')->whereIn('project_id', $mine)->orderByDesc('id')->simplePaginate(self::PAGE, pageName: 'qebul')->withQueryString()->fragment('qebullar'),
        ]);
    }

    /** What the supplier was invoiced for and paid, project by project. */
    private function money(Request $request, int $id): array
    {
        $projects = $request->user()->visibleProjects()->orderBy('code')->get()->keyBy('id');
        $rows = new InvoiceRows($request->user());
        $all = $rows->debts([$id]);
        $invoices = $rows->query()->with('supplier')->where('supplier_id', $id)->simplePaginate(self::PAGE, pageName: 'invoys')->withQueryString()->fragment('invoyslar');
        $debts = collect($request->user()->seesOrderPrices() ? $all : [])
            ->reject(fn (SupplierDebt $debt) => $debt->invoiced->isZero() && $debt->paid->isZero())
            ->sortBy(fn (SupplierDebt $debt) => $projects[$debt->projectId]->code);
        $paid = fn (array $kinds, array $with, string $page) => MoneyOperation::paymentsFor($request->user(), $kinds)->with($with)->where('supplier_id', $id)
            ->orderByDesc('happened_on')->orderByDesc('id')->simplePaginate(self::PAGE, pageName: $page)->withQueryString()->fragment('odenisler');

        return [
            'debts' => $debts->mapWithKeys(fn (SupplierDebt $debt) => [$projects[$debt->projectId]->title() => $debt]), 'late' => InvoiceRows::late($debts->all()), 'mine' => $projects->keys()->all(),
            'invoices' => $invoices->setCollection($rows->of($invoices->getCollection(), $all)),
            'payments' => $paid(MoneyOperation::PAYMENTS, PaymentController::FULL, 'odenis'),
            // They are taken off what was paid, so whoever adds up this page has to see them.
            'refunds' => $paid(['supplier_refund'], ['allocations.project', 'toAccount', 'reversal'], 'qaytarma'),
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
        if ($supplier->exists) {
            all_or_nothing(function () use ($request, $supplier, $data) {
                $this->hold($supplier);
                $this->guardVersion($request, $supplier->refresh(), $data);
                $supplier->update($data);
                if ($supplier->wasChanged('name')) {
                    // It is named in the reminders of what it has to bring, see Project::exclusively(), of what is too much of that, and of what it has to be paid.
                    DB::table('projects')->whereIn('id', PurchaseOrder::where('supplier_id', $supplier->id)->select('project_id'))->update(['reminded_on' => null]);
                    Project::findMany(Notice::where('type', 'surplus')->whereNull('read_at')->whereIn('subject', PurchaseOrder::where('supplier_id', $supplier->id)->selectRaw("'order:' || id"))->distinct()->pluck('project_id'))->each(fn (Project $project) => Notices::surplus($project));
                    Money::exclusively(fn () => Notices::payments($supplier->id));
                }
            });
        } elseif (! ($supplier = Supplier::createOrFirst(['form_key' => $data['form_key']], $data))->wasRecentlyCreated) {
            return redirect()->route('suppliers.show', $supplier->id)->with('warning', 'Bu təchizatçı artıq saxlanılıb, təkrar yazılmadı. Məlumatları “Düzəliş et” ilə dəyişmək olar.');
        }
        if ($supplier->wasRecentlyCreated || $supplier->wasChanged()) {
            journal("Təchizatçı saxlanıldı: {$supplier->name}");
        }

        return redirect()->route('suppliers.show', $supplier->id)->with('success', 'Təchizatçı saxlanıldı.');
    }
}
