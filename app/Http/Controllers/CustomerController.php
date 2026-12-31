<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\LogEntry;
use App\Models\Project;
use App\Models\User;
use App\Support\Money\Settled;
use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    /** Of other teams' work nobody learns here even how much of it there is. */
    public function index(Request $request)
    {
        $visible = fn (Builder $query) => $query->whereIn('projects.id', $request->user()->visibleProjects(tenders: true)->select('projects.id'));
        $early = array_keys(Project::TENDERS);

        return view('customers.index', ['customers' => Customer::withCount([
            'projects' => fn (Builder $query) => $visible($query)->whereNotIn('status', $early), 'projects as tenders_count' => fn (Builder $query) => $visible($query)->whereIn('status', $early),
        ])->orderBy('name')->get()]);
    }

    public function create()
    {
        return view('customers.form', ['customer' => new Customer, 'projects' => collect()]);
    }

    /** With all that has been done for this customer, as far as the person may see it. */
    public function edit(Request $request, Customer $customer)
    {
        $projects = $request->user()->visibleProjects(tenders: true)->where('customer_id', $customer->id)->with(['tender', 'contract', 'offers', 'estimates'])->orderByDesc('id')->get();
        $here = fn (Builder|BelongsToMany $query) => $query->whereKey($projects->modelKeys());

        $signed = $request->user()->seesSettlements() ? $projects->reject->isTender()->modelKeys() : [];

        return view('customers.form', [
            'customer' => $customer, 'projects' => $projects, 'settled' => $signed ? new Settled($signed) : null, 'signed' => $signed, 'version' => self::version($this->card($customer)),
            'guests' => User::whereHas('roles', fn (Builder $query) => $query->where('role', Role::Customer->value))->whereHas('memberProjects', $here)
                ->with(['roles', 'memberProjects' => fn (BelongsToMany $query) => $here($query)->withPivot('may_approve', 'may_agree')->orderBy('projects.id')])
                ->addSelect(['signed_in_at' => LogEntry::signIns()->selectRaw('max(created_at)')->whereColumn('user_id', 'users.id')])->withCasts(['signed_in_at' => 'datetime'])->orderBy('full_name')->get(),
        ]);
    }

    /** Only what stands in the form. Whatever else changes in the row is no reason to refuse. */
    private function card(Customer $customer): Customer
    {
        return Customer::findOrFail($customer->id, ['name', 'sector', 'voen', 'contact', 'phone', 'email', 'address']);
    }

    public function store(Request $request)
    {
        return $this->save($request, new Customer);
    }

    public function update(Request $request, Customer $customer)
    {
        return $this->save($request, $customer);
    }

    private function save(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'name' => 'required|string|max:200',
            'sector' => ['required', Rule::in(array_keys(Customer::SECTORS))],
            'voen' => 'nullable|string|max:20',
            'contact' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:250',
            'form_key' => $customer->exists ? 'exclude' : 'nullable|uuid',
        ]);
        if ($customer->exists) {
            all_or_nothing(function () use ($request, $customer, $data) {
                $this->hold($customer);
                $this->guardVersion($request, $this->card($customer), $data);
                $customer->refresh()->update($data);
            });
        } elseif (! ($customer = Customer::createOrFirst(['form_key' => $data['form_key'] ?? null], $data))->wasRecentlyCreated) {
            return redirect()->route('customers.edit', $customer)->with('warning', 'Bu sifarişçi artıq saxlanılıb, təkrar yazılmadı. Məlumatları bu səhifədə dəyişmək olar.');
        }
        if ($customer->wasRecentlyCreated || $customer->wasChanged()) {
            journal("Sifarişçi saxlanıldı: {$customer->name}");
        }
        $answer = redirect()->route('customers')->with('success', 'Sifarişçi saxlanıldı.');
        $twin = $this->twin($customer);

        return $twin ? $answer->with('warning', "Diqqət: eyni VÖEN ilə başqa sifarişçi var: {$twin->name}.") : $answer;
    }

    /** Another customer with the same tax number. Some write it with spaces, so only the digits are compared. */
    private function twin(Customer $customer): ?Customer
    {
        $digits = fn (Customer $one): string => preg_replace('/\D/', '', (string) $one->voen);

        return $digits($customer) === '' ? null : Customer::whereNotNull('voen')->whereKeyNot($customer->id)->orderBy('id')->get(['name', 'voen'])->first(fn (Customer $other) => $digits($other) === $digits($customer));
    }
}
