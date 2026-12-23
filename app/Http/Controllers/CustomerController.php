<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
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

        return view('customers.form', ['customer' => $customer, 'projects' => $projects]);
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
        $customer->fill($request->validate([
            'name' => 'required|string|max:200',
            'sector' => ['required', Rule::in(array_keys(Customer::SECTORS))],
            'voen' => 'nullable|string|max:20',
            'contact' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:250',
        ]))->save();
        journal("Sifarişçi saxlanıldı: {$customer->name}");
        $answer = redirect()->route('customers')->with('success', 'Sifarişçi saxlanıldı.');
        $twin = $customer->voen ? Customer::where('voen', $customer->voen)->whereKeyNot($customer->id)->value('name') : null;

        return $twin ? $answer->with('warning', "Diqqət: eyni VÖEN ilə başqa sifarişçi var: {$twin}.") : $answer;
    }
}
