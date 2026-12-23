<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function index()
    {
        return view('customers.index', ['customers' => Customer::withCount('projects')->orderBy('name')->get()]);
    }

    public function create()
    {
        return view('customers.form', ['customer' => new Customer]);
    }

    public function edit(Customer $customer)
    {
        return view('customers.form', compact('customer'));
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
