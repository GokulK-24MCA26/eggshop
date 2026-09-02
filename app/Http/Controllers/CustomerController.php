<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
       $query=Customer::query();
       if($request->name){
        $query->where('name','like','%'.$request->name.'%');
       }
       if($request->phno){
        $query->where('phno','like','%'.$request->phno.'%');
       }
       if($request->status){
        $query->where('status',$request->status);
       }
       $customers=$query->orderBy('id','desc')->paginate(20);
        return view('customers.index',compact('customers'));
        
    }
    

    public function search(Request $request)
{
    $request->validate(['phno'=>'nullable|string|max:15','name'=>'nullable|string|max:255']);
    $query = Customer::query();

    if ($request->phno) {
        $query->where('phno', 'like', '%' . $request->phno . '%');
    }

    if ($request->name) {
        $query->where('name', 'like', '%' . $request->name . '%');
    }

    $customers = $query->limit(20)->get(['id','name','phno','status']);

    return response()->json($customers);
}

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('customers.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'cname'  => 'required|string|max:255',
            'phno'   => 'required|string|max:15|unique:customers,phno',
            'addr'   => 'nullable|string|max:500',
            'status' => 'required|in:active,inactive',
        ]);
        Customer::create([
            'name'=> $validated['cname'],
            'phno'=>$validated['phno'],
            'addr'=>$validated['addr'] ?? null,
            'status'=>$validated['status'],
        ]);
        return redirect()->route('customers.index')->with('success','Customer created successfully');
    }

    /**
     * Display the specified resource.
     */
    public function show(Customer $customer)
{
    return view('customers.show', compact('customer'));
}

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Customer $customer)
    {
        return view('customers.edit',compact('customer'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'cname'  => 'required|string|max:255',
            'phno'   => 'required|string|max:15|unique:customers,phno,'.$customer->id,
            'addr'   => 'nullable|string|max:500',
            'status' => 'required|in:active,inactive',
        ]);
        $customer->update([
        'name'   => $validated['cname'],
        'phno'   => $validated['phno'],
        'addr'   => $validated['addr'] ?? null,
        'status' => $validated['status'],
    ]);
        return redirect()->route('customers.index')->with('success', 'Customer updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Customer $customer)
    {
        if (\App\Models\SalesInvoice::where('phno', $customer->phno)->exists()) {
            return redirect()->route('customers.index')->with('error','Cannot delete customer with invoices. Deactivate instead.');
        }
        $name=$customer->name;
        $customer->delete();
        return redirect()->route('customers.index')->with('success',"$name customer is deleted");
    }
}
