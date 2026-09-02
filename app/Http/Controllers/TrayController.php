<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Tray;
use App\Models\TrayTransaction;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;

class TrayController extends Controller
{
   public function index(Request $request)
{
     $query = Tray::query();

     if ($request->tray_color) {
         $query->where('tcolor', 'like', '%' . $request->tray_color . '%');
     }

     $trays = $query->paginate(20);

     return view('trays.index', compact('trays'));
}

    public function search(Request $request)
    {
        $trays = Tray::when($request->tcolor, fn($q) =>
            $q->where('tcolor', 'like', '%' . $request->tcolor . '%')
        )->limit(5)->get();

        return response()->json($trays);
    }

    public function create()
    {
        return view('trays.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'tcolor'   => 'required|string|max:255',
            'quantity' => 'required|integer|min:1|max:10000',
            'type'     => 'required|in:return,damage',
        ]);
        $validated['tcolor'] = strtolower(trim($validated['tcolor']));

        return DB::transaction(function () use ($validated) {
            $tray = Tray::whereRaw('LOWER(tcolor)=?', [$validated['tcolor']])->lockForUpdate()->first();
            if (!$tray) {
                $tray = Tray::create(['tcolor' => $validated['tcolor'], 'quantity' => 0]);
                $tray = Tray::where('id', $tray->id)->lockForUpdate()->first();
            }

            if ($validated['type'] === TrayTransaction::TYPE_RETURN) {
                $tray->increment('quantity', $validated['quantity']);
            } else {
                if ($tray->quantity < $validated['quantity']) {
                    throw new \Illuminate\Validation\ValidationException(validator([],[]), back()->withErrors(['quantity' => 'Not enough stock to mark as damage.'])->withInput());
                }
                $tray->decrement('quantity', $validated['quantity']);
            }

            TrayTransaction::create([
                'tray_id'  => $tray->id,
                'type'     => $validated['type'],
                'quantity' => $validated['quantity'],
            ]);

            return redirect()->route('trays.index')->with('success', 'Tray saved successfully');
        });
    }

    public function show(Tray $tray)
    {
        return view('trays.show', compact('tray'));
    }

    public function edit($id)
    {
        $tray = Tray::findOrFail($id);
        return view('trays.edit', compact('tray'));
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'tcolor'   => 'required|string|max:255',
            'quantity' => 'required|integer|min:0|max:100000',
        ]);
        $validated['tcolor'] = strtolower(trim($validated['tcolor']));

        return DB::transaction(function () use ($request, $validated, $id) {
            $tray    = Tray::where('id',$id)->lockForUpdate()->firstOrFail();
            $oldQty  = $tray->quantity;
            $newQty  = $validated['quantity'];
            $diff    = $newQty - $oldQty;

            $tray->update([
                'tcolor'   => $validated['tcolor'],
                'quantity' => $newQty,
            ]);

            if ($diff !== 0) {
                TrayTransaction::create([
                    'tray_id'  => $tray->id,
                    'type'     => $diff > 0 ? TrayTransaction::TYPE_IN : TrayTransaction::TYPE_DAMAGE,
                    'quantity' => abs($diff),
                ]);
            }

            return redirect()->route('trays.index')->with('success', 'Tray updated successfully');
        });
    }

    public function destroy($id)
    {
        $tray = Tray::findOrFail($id);
        if (TrayTransaction::where('tray_id', $tray->id)->exists()) {
            return back()->with('error','Cannot delete tray with transaction history. Set quantity to 0 instead.');
        }
        $tray->delete();

        return redirect()->route('trays.index')->with('success', 'Tray deleted successfully');
    }

     public function returnForm()
    {
        $customers     = Customer::all();
        $trays         = Tray::where('quantity', '>', 0)->get();
        // FIX #4: show owed per color aggregated
        $customer_list = TrayTransaction::with('customer', 'tray')
            ->selectRaw('customer_id, trays.tcolor as tcolor, SUM(tray_transactions.quantity) as total_quantity')
            ->join('trays','trays.id','=','tray_transactions.tray_id')
            ->where('tray_transactions.type', TrayTransaction::TYPE_OUT)
            ->whereNotNull('customer_id')
            ->groupBy('customer_id', 'trays.tcolor')
            ->get();

        return view('trays.return', compact('customers', 'trays', 'customer_list'));
    }

        public function storeReturn(Request $request)
        {
            $request->validate([
                'customer_id' => 'required|exists:customers,id',
                'tray_id'     => 'required|exists:trays,id',
                'quantity'    => 'required|integer|min:1',
            ]);

            $tray   = Tray::findOrFail($request->tray_id);
            $refund = $request->quantity * config('shop.tray_deposit', 20);

            // FIX #4: balance per COLOR not per tray_id (sale distributes across multiple ids same color)
            $trayIdsSameColor = Tray::where('tcolor', $tray->tcolor)->pluck('id');
            $out = TrayTransaction::where('customer_id', $request->customer_id)
                ->whereIn('tray_id', $trayIdsSameColor)
                ->where('type', TrayTransaction::TYPE_OUT)
                ->sum('quantity');

            $returned = TrayTransaction::where('customer_id', $request->customer_id)
                ->whereIn('tray_id', $trayIdsSameColor)
                ->where('type', TrayTransaction::TYPE_RETURN)
                ->sum('quantity');

            $balance = $out - $returned;

            if ($request->quantity > $balance) {
                return back()->withErrors(['quantity' => "Return exceeds balance. Customer owes {$balance} {$tray->tcolor} trays (color total)."]);
            }

            $customer = Customer::findOrFail($request->customer_id);

            DB::transaction(function () use ($request) {
                $tray = Tray::lockForUpdate()->findOrFail($request->tray_id);

                TrayTransaction::create([
                    'tray_id'     => $tray->id,
                    'customer_id' => $request->customer_id,
                    'type'        => TrayTransaction::TYPE_RETURN,
                    'quantity'    => $request->quantity,
                ]);

                $tray->increment('quantity', $request->quantity);
            });

            return redirect()->route('trays.return')
                ->with('success', "₹ $refund refunded to $customer->name, Tray returned successfully");
        }

}
