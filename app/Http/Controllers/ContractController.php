<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Attachment;
use App\Models\Contract;
use App\Models\Estimate;
use App\Models\Project;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Change\Changes;
use App\Support\Control\Panel;
use App\Support\Estimate\Totals;
use App\Support\Money\Debts;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Tender\Contracts;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContractController extends Controller
{
    use TakesFiles;

    private const FILE = ['file.max' => 'Fayl 10 MB-dan böyükdür.', 'file.uploaded' => 'Fayl yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.'];

    public function __construct(private Contracts $contracts) {}

    private function contract(Request $request, int $id): Contract
    {
        return Contract::with(['project', 'offer', 'manager', 'user', 'attachments.user', 'approvedChanges'])->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id'))->where('project_id', $id)->firstOrFail();
    }

    public function show(Request $request, int $id)
    {
        $contract = $this->contract($request, $id);
        Notices::seen($request->user(), "contract:{$id}");
        $came = $request->user()->seesCash() ? Debts::sum(Panel::incomes($contract->project)->pluck('amount')) : null;

        return view('contracts.show', [
            'contract' => $contract, 'project' => $contract->project, 'came' => $came, 'rest' => $came ? $contract->sum()->minus($came) : null, 'total' => Totals::of($contract->project),
            'waiting' => Changes::waiting([$id])[$id] ?? null,
        ]);
    }

    /** From a tender only once the customer has accepted an offer, from an ordinary project at any time. */
    private function unsigned(Request $request, int $id): Project
    {
        $project = $this->mustBeOpen($this->project($request, $id, tenders: true))->load(['tender.offer', 'customer']);
        if ($project->contract()->exists()) {
            throw new HttpResponseException(redirect()->route('contracts.show', $id)->with('warning', 'Bu layihənin müqaviləsi artıq yazılıb.'));
        }
        if ($project->isTender() && $project->tender->outcome !== 'accepted') {
            throw new HttpResponseException(redirect()->route('tenders.show', $id)->with('warning', 'Müqavilə yazmaq üçün əvvəlcə tenderin nəticəsini yazın: hansı versiya qəbul edilib.'));
        }

        return $project;
    }

    public function create(Request $request, int $id)
    {
        $project = $this->unsigned($request, $id);
        [$expected, $customer] = [Contracts::expected($project), $project->customer];
        $contract = new Contract([
            'amount' => $expected?->__toString(), 'vat' => $project->estimates()->value('vat'), 'starts_on' => $project->starts_on, 'ends_on' => $project->ends_on,
            'customer_name' => $customer->name, 'customer_voen' => $customer->voen, 'customer_address' => $customer->address, 'representative' => $project->tender?->representative ?? $customer->contact,
            'manager_id' => (Contracts::managers()->whereIn('id', $project->members()->pluck('users.id'))->first(fn (User $person) => $person->hasRole(Role::Manager)) ?? $request->user())->id,
        ]);

        return $this->form($project, $contract, $expected?->__toString());
    }

    public function edit(Request $request, int $id)
    {
        $contract = $this->contract($request, $id);
        $this->mustBeOpen($contract->project);

        return $this->form($contract->project, $contract, $contract->estimate_amount);
    }

    private function form(Project $project, Contract $contract, ?string $expected)
    {
        return view('contracts.form', ['project' => $project, 'contract' => $contract, 'expected' => $expected, 'managers' => Contracts::managers(), 'version' => self::version($contract->withoutRelations())]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'number' => 'required|string|max:60',
            'dated_on' => 'required|'.self::DAY.'|before_or_equal:today',
            'amount' => ['required', new Amount(scale: 2)],
            'vat' => ['required', Rule::in(Estimate::VAT)],
            'difference_reason' => 'nullable|string|max:300',
            'starts_on' => 'required|'.self::DAY,
            'ends_on' => 'required|'.self::DAY.'|after_or_equal:starts_on',
            'payment_terms' => 'nullable|string|max:1000',
            'advance' => ['nullable', new Amount(allowZero: true, scale: 2)],
            'retention' => ['nullable', new Amount(allowZero: true, scale: 2, below: '100')],
            'customer_name' => 'required|string|max:200',
            'customer_voen' => 'nullable|string|max:20',
            'customer_address' => 'nullable|string|max:250',
            'representative' => 'nullable|string|max:200',
            'manager_id' => ['required', 'integer', Rule::in(Contracts::managers()->modelKeys())],
        ]);
        foreach (['amount', 'advance', 'retention'] as $key) {
            $data[$key] = isset($data[$key]) ? (string) Amount::parse($data[$key]) : null;
        }
        if ($data['advance'] !== null && Amount::parse($data['advance'])->isGreaterThan($data['amount'])) {
            throw ValidationException::withMessages(['advance' => 'Avans müqavilənin məbləğindən çox ola bilməz.']);
        }

        return $data;
    }

    public function store(Request $request, int $id)
    {
        $project = $this->unsigned($request, $id);
        $key = $request->validate(['form_key' => 'required|uuid', 'file' => Attachment::RULES], self::FILE)['form_key'];
        $contract = $this->contracts->sign($project, $request->user(), [...$this->validated($request), 'form_key' => $key], $request->file('file'));

        return redirect()->route('contracts.show', $id)->with(...$contract->wasRecentlyCreated ? ['success', 'Müqavilə yazıldı. İş artıq layihələrin siyahısındadır.'] : ['warning', 'Bu müqavilə artıq yazılıb, təkrar yazılmadı.']);
    }

    public function update(Request $request, int $id)
    {
        $contract = $this->contract($request, $id);
        $this->mustBeOpen($contract->project);
        $data = $this->validated($request);
        $reason = $request->validate(['reason' => 'required|string|max:300'], ['reason.required' => 'Nəyi və niyə düzəltdiyinizi yazın.'])['reason'];
        $moved = $this->contracts->correct($contract, $data, $reason, fn () => $this->guardVersion($request, $contract->withoutRelations(), $data));

        return redirect()->route('contracts.show', $id)->with('success', 'Müqavilə düzəldildi.'.($moved ? ' Layihənin tarixləri də dəyişdi.' : ''));
    }

    public function attach(Request $request, int $id)
    {
        $contract = $this->contract($request, $id);
        $this->mustBeOpen($contract->project);
        $added = $this->contracts->attach($contract, $this->paper($request), $request->user());

        return redirect()->route('contracts.show', $id)->with(...$added ? ['success', 'Fayl əlavə edildi.'] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    /** The scan of another contract, or a page too many. */
    public function detach(Request $request, int $id, int $line)
    {
        $contract = $this->contract($request, $id);
        $this->mustBeOpen($contract->project);
        $this->contracts->detach($contract, $line, $this->reason($request, "sil{$line}"));

        return redirect()->route('contracts.show', $id)->with('success', 'Fayl silindi.');
    }
}
