<?php

namespace App\Http\Controllers;
use App\Models\supplier;
use App\Models\Tray;
use App\Models\TrayTransaction;
use App\Models\purchasecon;
use App\Models\products;
use App\Models\purchase_invoices_items;
use App\Models\PurchaseInvoice;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseInvoiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query=PurchaseInvoice::query();
        if($request->supplier_name){
            $query->where('supplier_name','LIKE','%'.$request->supplier_name.'%');
        }
        if($request->phno){
            $query->where('phno','LIKE','%'.$request->phno.'%');
        }
        if($request->payment_method){
            $query->where('payment_method',$request->payment_method);
        }
        $purchaseInvoices=$query->orderBy('id', 'DESC')->paginate(20);
        $suppliers=PurchaseInvoice::select('supplier_name')
                    ->distinct()->limit(50)->get();
        $paymentMethods=PurchaseInvoice::select('payment_method')
                    ->distinct()->pluck('payment_method');
        return view('purchaseInvoices.index',compact('purchaseInvoices','suppliers','paymentMethods'));
    }

    public function supsearch(Request $request){
        $request->validate(['phno'=>'required|string|max:15']);
        $supplier_name=supplier::where('phno',$request->phno)->first(['id','name','phno','company_name']);
        return response()->json($supplier_name);
    }

    public function purchasesupserarch(Request $request){
        $query=supplier::query();
        if($request->supplier_name){
            $query->where('name', 'LIKE', '%'.$request->supplier_name.'%');
        }
        if($request->phno){
            $query->where('phno', 'LIKE', '%'.$request->phno.'%');
        }
        $purchaseInvoices = $query->distinct()->get();
        return response()->json($purchaseInvoices);
    }
      public function generateUpi(Request $request)
{
    $request->validate(['amount'=>'required|numeric|min:0|max:1000000']);
    $amount = $request->amount;

    $upi = "upi://pay?pa=" . config('shop.upi_id', env('UPI_ID')) . "&pn=EggShop&am={$amount}&cu=INR";

    return response()->json(['upi' => $upi]);
}
    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $trays = Tray::all();
        $products = products::all();
        $format = purchasecon::where('status','active')->first();
        if (!$format) {
            abort(500, 'No active purchase invoice format configured');
        }
        $total_price = 0;
        $prefix = $format->prefix;
        $year = $format->year;
        $suffix = $format->suffix;
        // FIX 5: atomic invoice number with lock to prevent collision
        $lastInvoice = PurchaseInvoice::lockForUpdate()->latest()->first();
        if($lastInvoice){
            preg_match('/(\d+)$/', $lastInvoice->inv_number, $m);
            $lastNumber = isset($m[1]) ? intval($m[1]) : 0;
            $nextNumber = $lastNumber+1;
        }
        else{
            $nextNumber = 1;
        }
        $number = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
        $invoice_number = $prefix.'/'.$year.'/'.$suffix.'/'.$number;
        return view('purchaseInvoices.create',compact('invoice_number','trays','products','total_price'));
    }

    /**
     * Store a newly created resource in storage.
     */
            public function store(Request $request)
        {
            
            $request->validate([
                'inv_number'     => 'required',
                'supplier_name'  => 'required',
                'phno'           => 'required',
                'product_id'     => 'required',
                'quantity'       => 'required|numeric|min:1',
                'purchase_price' => 'required|numeric',
                'tray_quantity'  => 'nullable|integer|min:0',
                'invoice_date'   => 'required|date|before_or_equal:today|after_or_equal:'.now()->subDays(30)->toDateString(),
            ]);

            return DB::transaction(function () use ($request) {

                $trayQty   = (int) $request->quantity;
                $eggs      = $trayQty * 30;
                // FIX Problem-1: Server-side recompute total_price (never trust client total_price)
                $trayQtyUsed = (int) ($request->tray_quantity ?? 0);
                $computedTotal = ($trayQty * (float) $request->purchase_price) + ($trayQtyUsed * config('shop.tray_purchase_deposit', 10));

                $invoice = PurchaseInvoice::create([
                    'inv_number'     => $request->inv_number,
                    'supplier_name'  => $request->supplier_name,
                    'phno'           => $request->phno,
                    'invoice_date'   => $request->invoice_date,
                    'purchase_price' => $request->purchase_price,
                    'total_price'    => $computedTotal,
                    'payment_method' => $request->payment_method,
                    'tray_need'      => $request->tray_need ?? 'no',
                    'tray_id'        => $request->tray_need == 'yes' ? $request->tray_id : null,
                ]);
                \App\Models\ActivityLog::log('created', $invoice, ['inv_number'=>$request->inv_number, 'total'=>$computedTotal]);

                $product = Products::findOrFail($request->product_id);

                purchase_invoices_items::create([
                    'invoice_id'     => $invoice->id,
                    'product_id'     => $request->product_id,
                    'quantity'       => $trayQty,
                    'tray_use'       => $trayQtyUsed,
                    'eggs'           => $eggs,
                    'purchase_price' => $request->purchase_price,
                    'total'          => $computedTotal,
                    'per_egg_price'  => (float) $request->purchase_price / 30,
                ]);

                $product->increment('totaleggs', $eggs);
                $product->increment('quantity', $trayQty);

                // ✅ TRAY LOGIC: supplier brings trays = stock IN
                if ($request->tray_need == 'yes' && $request->tray_id) {

                    $trayQtyUsed = (int) ($request->tray_quantity ?? 0);

                    if ($trayQtyUsed > 0) {
                        $tray = Tray::lockForUpdate()->findOrFail($request->tray_id);
                        $tray->increment('quantity', $trayQtyUsed);

                        TrayTransaction::create([
                            'tray_id'      => $tray->id,
                            'supplier_id'  => supplier::where('phno', $request->phno)->value('id'),
                            'type'         => TrayTransaction::TYPE_IN,
                            'quantity'     => $trayQtyUsed,
                            'reference_id' => $invoice->id,
                        ]);
                    }
                }

                return redirect()->route('purchaseinvoices.index')
                    ->with('success', 'Purchase Invoice Created Successfully');
            });
        }

    /**
     * Display the specified resource.
     */
  public function show($id)
{
    $invoice = PurchaseInvoice::with(['items.product', 'tray'])
        ->findOrFail($id);

    return view('purchaseInvoices.show', compact('invoice'));
}

    /**
     * Show the form for editing the specified resource.
     */
  public function edit($id)
{
    $purchaseInvoice = PurchaseInvoice::findOrFail($id);

    $purchaseInvoice->load('items.product');
    $products = Products::all();
    $trays = Tray::all();
    $item = $purchaseInvoice->items->first();

    return view('purchaseInvoices.edit', compact(
        'purchaseInvoice',
        'products',
        'trays',
        'item'
    ));
}

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $purchaseInvoice = PurchaseInvoice::findOrFail($id);
        $request->validate([
            'inv_number'     => 'required',
            'supplier_name'  => 'required',
            'phno'           => 'required',
            'product_id'     => 'required',
            'quantity'       => 'required|numeric|min:1',
            'purchase_price' => 'required|numeric',
            'tray_quantity'  => 'nullable|integer|min:0',
            'invoice_date'   => 'nullable|date',
        ]);
        // FIX 14: invoice_date immutable
        if ($request->has('invoice_date') && $request->invoice_date !== $purchaseInvoice->invoice_date) {
            if (!auth()->user()->isAdmin() || abs(strtotime($request->invoice_date) - strtotime($purchaseInvoice->invoice_date)) > 7*86400) {
                $request->merge(['invoice_date' => $purchaseInvoice->invoice_date]);
            }
        }
        $oldItem = $purchaseInvoice->items->first();

        if (!$oldItem) {
            return back()->with('error', 'Invoice item not found');
        }

        // ✅ OLD PRODUCT REVERT
        $oldProduct = Products::find($oldItem->product_id);
        if ($oldProduct) {
            $oldProduct->increment('totaleggs', $oldItem->eggs);
            $oldProduct->increment('quantity', $oldItem->quantity);
        }

        // ✅ OLD TRAY REVERT
        $oldTransactions = TrayTransaction::where('reference_id', $purchaseInvoice->id)->get();
        foreach ($oldTransactions as $t) {
            $tray = Tray::find($t->tray_id);
            if ($tray) {
                $tray->decrement('quantity', $t->quantity);
            }
            $t->delete();
        }

        // ✅ NEW VALUES + SERVER-SIDE TOTAL RECOMPUTE (Fix Problem-1)
        $trayQty = (int) $request->quantity;
        $eggs    = $trayQty * 30;
        $trayQtyUsedForCalc = (int) ($request->tray_quantity ?? 0);

        $product = Products::find($request->product_id);
        if (!$product) {
            return back()->with('error', 'Product not found');
        }

        // ✅ PRICE CALC (server-side, ignore client total_price)
        $computedTotal = ($trayQty * (float) $request->purchase_price) + ($trayQtyUsedForCalc * config('shop.tray_purchase_deposit', 10));
        $perEgg = (float) $request->purchase_price / 30;

        // ✅ UPDATE INVOICE - FIX 14: keep original date if not allowed
        $purchaseInvoice->update([
            'inv_number'     => $request->inv_number,
            'supplier_name'  => $request->supplier_name,
            'phno'           => $request->phno,
            'invoice_date'   => $request->invoice_date ?? $purchaseInvoice->invoice_date,
            'purchase_price' => $request->purchase_price,
            'total_price'    => $computedTotal,
            'payment_method' => $request->payment_method,
            'tray_need'      => $request->tray_need ?? 'no',
            'tray_id'        => $request->tray_need == 'yes' ? $request->tray_id : null,
        ]);
        \App\Models\ActivityLog::log('updated', $purchaseInvoice, ['inv_number'=>$request->inv_number, 'total'=>$computedTotal]);

        // ✅ UPDATE ITEM
        $oldItem->update([
            'product_id'     => $request->product_id,
            'quantity'       => $trayQty,
            'tray_use'       => $trayQtyUsedForCalc,
            'eggs'           => $eggs,
            'purchase_price' => $request->purchase_price,
            'total'          => $computedTotal,
            'per_egg_price'  => $perEgg,
        ]);

        // ✅ ADD NEW STOCK
        $product->increment('totaleggs', $eggs);
        $product->increment('quantity', $trayQty);

        // ✅ TRAY UPDATE
        if ($request->tray_need == 'yes' && $request->tray_id) {

            $trayQtyUsed = (int) ($request->tray_quantity ?? 0);

            if ($trayQtyUsed > 0) {
                $tray = Tray::lockForUpdate()->findOrFail($request->tray_id);
                $tray->increment('quantity', $trayQtyUsed);

                TrayTransaction::create([
                    'tray_id'      => $tray->id,
                    'supplier_id'  => supplier::where('phno', $request->phno)->value('id'),
                    'type'         => TrayTransaction::TYPE_IN,
                    'quantity'     => $trayQtyUsed,
                    'reference_id' => $purchaseInvoice->id,
                ]);
            }
        }

        return redirect()->route('purchaseinvoices.index')
            ->with('success', 'Updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $invoice = PurchaseInvoice::with('items')->lockForUpdate()->findOrFail($id);
            $item = $invoice->items->first();

            if ($item) {
                $product = Products::where('id', $item->product_id)->lockForUpdate()->first();
                if ($product) {
                    // Prevent negative stock on delete
                    if ($product->quantity < $item->quantity || $product->totaleggs < $item->eggs) {
                        throw new \Exception('Cannot delete: insufficient product stock to revert. Manually adjust stock first.');
                    }
                    $product->decrement('totaleggs', $item->eggs);
                    $product->decrement('quantity', $item->quantity);
                }

                $transactions = TrayTransaction::where('reference_id', $invoice->id)->lockForUpdate()->get();
                foreach ($transactions as $t) {
                    $tray = Tray::where('id', $t->tray_id)->lockForUpdate()->first();
                    if ($tray) {
                        if ($tray->quantity < $t->quantity) {
                            throw new \Exception('Cannot delete: insufficient tray stock to revert.');
                        }
                        $tray->decrement('quantity', $t->quantity);
                    }
                    $t->delete();
                }
            }

            purchase_invoices_items::where('invoice_id', $id)->delete();
            \App\Models\ActivityLog::log('deleted', $invoice, ['inv_number'=>$invoice->inv_number]);
            $invoice->delete();

            return redirect()->route('purchaseinvoices.index')
                ->with('success', 'Deleted successfully (soft-deleted, audited)');
        });
    }
     public function bill($id){
        $purchaseinvoice = PurchaseInvoice::with('items.product')->findOrFail($id);
        $item = $purchaseinvoice->items->first();
        return view('purchaseInvoices.bill', compact('purchaseinvoice', 'item'));
     }

}
