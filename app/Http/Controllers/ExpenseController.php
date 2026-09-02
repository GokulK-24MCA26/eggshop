<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Expense; 

class ExpenseController extends Controller
{
    public function index()
    {
        $expenses = Expense::latest()->paginate(20);
        return view('expenses.index', compact('expenses'));
    }

    public function create()
    {
        return view('expenses.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'expense_date' => 'required|date',
            'expense_type' => 'required|string|max:255',
            'description'  => 'nullable|string|max:1000',
            'amount' => 'required|numeric|min:0.01|max:9999999'
        ]);

        $exp = Expense::create($validated);
        \App\Models\ActivityLog::log('created', $exp, $validated);

        return redirect()->route('expenses.index')
            ->with('success', 'Expense Added Successfully');
    }

    public function edit(Expense $expense)
    {
        
        return view('expenses.edit', compact('expense'));
    }

    public function update(Request $request, Expense $expense)
    {
        $validated = $request->validate([
            'expense_date' => 'required|date',
            'expense_type' => 'required|string|max:255',
            'description'  => 'nullable|string|max:1000',
            'amount' => 'required|numeric|min:0.01|max:9999999'
        ]);

        $expense->update($validated);
        \App\Models\ActivityLog::log('updated', $expense, $validated);

        return redirect()->route('expenses.index')
            ->with('success', 'Expense Updated Successfully');
    }

    public function destroy(Expense $expense)
    {
        \App\Models\ActivityLog::log('deleted', $expense, ['amount'=>$expense->amount]);
        $expense->delete();

        return redirect()->route('expenses.index')
            ->with('success', 'Expense Deleted Successfully (soft-deleted, audited)');
    }
}
