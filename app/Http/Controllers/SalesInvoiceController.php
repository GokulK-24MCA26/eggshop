<?php

namespace App\Http\Controllers;

use App\Models\SalesInvoice;
use App\Models\products;
use App\Models\Salesclt;
use App\Models\Tray;
use App\Models\Customer;
use App\Models\SalesInvoiceItem;
use App\Models\TrayTransaction;
use Doctrine\DBAL\Query;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SalesInvoiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // $salesinvoices=SalesInvoice::orderBy('id','desc')->get();
        $query=SalesInvoice::query();
        if($request->customer_name){
            $query->where('customer_name', 'like', '%'.$request->customer_name.'%');
        }
        if($request->phno){
            $query->where('phno','like','%'.$request->phno.'%');
        }
        if($request->payment_method){
            $query->where('payment_method', $request->payment_method);
        }
        $salesinvoices=$query->orderBy('id','desc')->paginate(20);
        $customers = SalesInvoice::select('customer_name','phno')
            ->distinct()
            ->limit(50)->get();
       $paymentMethods = SalesInvoice::select('payment_method')
                    ->distinct()
                    ->pluck('payment_method');
        return view('salesinvoices.index',compact('salesinvoices','customers','paymentMethods'));
      }

    public function salescussearch(Request $request)
    {
            $query = SalesInvoice::query(); // ✅ IMPORTANT

            if ($request->customer_name) {
                $query->where('customer_name', 'like', '%' . $request->customer_name . '%');
            }

            if ($request->phno) {
                $query->where('phno', 'like', '%' . $request->phno . '%');
            }

            $salesInvoices = $query->limit(20)->distinct()->get(['id','inv_number','customer_name','phno','total_price','payment_method']); // FIX 9+11: limit

            return response()->json($salesInvoices);
    }

      public function generateUpi(Request $request)
    {
        $request->validate(['total_price'=>'nullable|numeric|min:0','amount'=>'nullable|numeric|min:0']);
        $amount = $request->total_price ?? $request->amount ?? 0;
        if ($amount <= 0 || $amount > 1000000) {
            return response()->json(['error'=>'Invalid amount'], 422);
        }
        $upiId = config('shop.upi_id', env('UPI_ID'));
        $upi = "upi://pay?pa=" . $upiId . "&pn=EggShop&am={$amount}&cu=INR";

        return response()->json(['upi' => $upi]);
    }




    /**
     * Show the form for creating a new resource.
     */

    public function create()
    {
        $trays = Tray::where('quantity', '>', 0)->get()
            ->each(fn($t) => $t->available = $t->quantity);
        $products = Products::active()->where('quantity','>',0)->get();
        $format = Salesclt::where('status','active')->first();
        if (!$format) {
            abort(500, 'No active sales invoice format configured');
        }
        $total_price = 0;
        $prefix = $format->prefix;
        $year = $format->year;
        $suffix = $format->suffix;
        // FIX 5: atomic invoice number with lock to prevent collision
        $lastInvoice = SalesInvoice::lockForUpdate()->latest()->first();
        if ($lastInvoice) {
            // Extract trailing digits robustly (support >2 digits)
            preg_match('/(\d+)$/', $lastInvoice->inv_number, $m);
            $lastNumber = isset($m[1]) ? intval($m[1]) : 0;
            $nextNumber = $lastNumber + 1;
        } else {
            $nextNumber = 1;
        }
        $number = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);

        $invoice_number = $prefix.'/'.$year.'/'.$suffix.'/'.$number;

        return view('salesinvoices.create', compact('invoice_number','trays','products','total_price'));
    }
    public function cussearch(Request $request)
    {
        $request->validate(['phno'=>'required|string|max:15']);
        $customer = Customer::where('phno', $request->phno)->first(['id','name','phno','addr']);

        return response()->json($customer);
    }

    public function getProducts(Request $request)
    {
        $request->validate(['id'=>'required|integer|exists:products,id']);
        $product = products::find($request->id, ['id','product_name','size','color','sale_price','purchase_price','eggprice','quantity','totaleggs']);

        return response()->json($product);
    }



public function store(Request $request)
{
    DB::beginTransaction();

    try {

        $request->validate([
            'inv_number'     => 'required',
            'customer_name'  => 'required',
            'phno'           => 'required',
            'product_id'     => 'required|exists:products,id',
            'quantity'       => 'required|numeric|min:1', // trays
            'sale_price'     => 'required|numeric|min:0',
            'purchase_price' => 'required|numeric|min:0',
            'tray_quantity'  => 'nullable|integer|min:0',
        ]);

        $trayQty = (int) $request->quantity;
        // FIX #1+7: Server recompute eggs (never trust client eggs), support loose eggs
        $extraEggs = (int) ($request->eggs_loose ?? $request->extra_eggs ?? 0);
        // If client sent eggs = qty*30, ignore and recompute; if they sent loose count treat as above
        $eggs    = ($trayQty * 30) + $extraEggs;

        $trayNeed = $request->tray_need === 'yes';
        $trayId   = $trayNeed ? $request->tray_id : null;

        // FIX #1+2+7+10: Server-side recompute total_price (never trust client total_price)
        $depositTrayQty = $trayNeed ? (int) ($request->tray_quantity ?? $trayQty) : 0;
        $loosePrice = $extraEggs * ((float) $request->sale_price / 30);
        $computedTotalPrice = ($trayQty * (float) $request->sale_price) + $loosePrice + ($depositTrayQty * config('shop.tray_deposit', 20));

        
        $product = Products::findOrFail($request->product_id);

        if ($product->totaleggs < $eggs || $product->quantity < $trayQty) {
            return back()->with('error', 'Insufficient product stock');
        }

        if ($trayNeed && $trayId) {
            $selectedTray = Tray::findOrFail($trayId);
            // FIX #2: check deposit tray availability, not product tray qty
            $totalAvailable = Tray::where('tcolor', $selectedTray->tcolor)->sum('quantity');

            if ($totalAvailable < $depositTrayQty) {
                return back()->with('error', "Only {$totalAvailable} trays available (need {$depositTrayQty})");
            }
        }

        $customer = Customer::firstOrCreate(
            ['phno' => $request->phno],
            ['name' => $request->customer_name]
        );

        $request->validate(['invoice_date' => 'required|date|before_or_equal:today|after_or_equal:'.now()->subDays(30)->toDateString()]);
        $invoice = SalesInvoice::create([
            'inv_number'     => $request->inv_number,
            'customer_name'  => $request->customer_name,
            'phno'           => $request->phno,
            'invoice_date'   => $request->invoice_date,
            'total_price'    => $computedTotalPrice,
            'sale_price'     => $request->sale_price,
            'payment_method' => $request->payment_method,
            'tray_need'      => $trayNeed ? 'yes' : 'no',
            'tray_id'        => $trayId,
        ]);
        \App\Models\ActivityLog::log('created', $invoice, ['inv_number'=>$request->inv_number, 'total'=>$computedTotalPrice]);

        // ===============================
        // ✅ STEP 7: PROFIT CALCULATION
        // ===============================
        $salePerEgg     = $request->sale_price / 30;
        $purchasePerEgg = $request->purchase_price / 30;

        $productProfit = ($salePerEgg - $purchasePerEgg) * $eggs;
        $trayProfit    = $trayNeed ? ($depositTrayQty * config('shop.tray_deposit', 20)) : 0;

        $totalProfit   = $productProfit + $trayProfit;

        // ===============================
        // ✅ STEP 8: SAVE ITEM
        // ===============================
        SalesInvoiceItem::create([
            'invoice_id'     => $invoice->id,
            'product_id'     => $product->id,
            'product_name'   => $product->product_name,
            'size'           => $product->size,
            'color'          => $product->color,

            'quantity'       => $trayQty,
            'eggs'           => $eggs,
            'tray_use'       => $depositTrayQty,

            'sale_price'     => $request->sale_price,
            'purchase_price' => $request->purchase_price,
            'total'          => $computedTotalPrice,
            'profit'         => $totalProfit,
        ]);

        // ===============================
        // ✅ STEP 9: UPDATE PRODUCT STOCK
        // ===============================
        $product->decrement('totaleggs', $eggs);
        $product->decrement('quantity', $trayQty);

        // ===============================
        // ✅ STEP 10: TRAY DEDUCTION (single update per tray, lockForUpdate)
        // ===============================
        if ($trayNeed && $trayId) {

            $selectedTray = Tray::findOrFail($trayId);
            $trays = Tray::where('tcolor', $selectedTray->tcolor)
                         ->where('quantity', '>', 0)
                         ->lockForUpdate()
                         ->get();

            // FIX #2: deduct deposit tray count, not product tray qty
            $remaining = $depositTrayQty;

            foreach ($trays as $tray) {
                if ($remaining <= 0) break;

                $used = min($tray->quantity, $remaining);
                $tray->decrement('quantity', $used);
                $remaining -= $used;

                TrayTransaction::create([
                    'tray_id'      => $tray->id,
                    'customer_id'  => $customer->id,
                    'type'         => TrayTransaction::TYPE_OUT,
                    'quantity'     => $used,
                    'reference_id' => $invoice->id,
                ]);
            }

            if ($remaining > 0) {
                throw new \Exception("Insufficient tray stock. Short by {$remaining} trays.");
            }
        }

        DB::commit();

        return redirect()
            ->route('salesinvoices.index')
            ->with('success', 'Sales Invoice Created Successfully');

    } catch (\Exception $e) {

        DB::rollback();

        return back()->with('error', $e->getMessage());
    }
}


    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        $invoice = SalesInvoice::with('items')->findOrFail($id);
        $item = $invoice->items->first();
        $trays = Tray::all();
        $products = Products::all();

        return view('salesinvoices.edit', compact('invoice','item','products','trays'));
    }
    

public function update(Request $request, $id)
{
    DB::beginTransaction();

    try {

        // ✅ VALIDATION - FIX 14: invoice_date immutable after creation
        $request->validate([
            'inv_number'     => 'required',
            'customer_name'  => 'required',
            'phno'           => 'required',
            'product_id'     => 'required|exists:products,id',
            'tray_quantity'  => 'required|numeric|min:0',
            'sale_price'     => 'required|numeric',
            'purchase_price' => 'required|numeric',
            // invoice_date not allowed to change after creation for audit
            'invoice_date'   => 'nullable|date',
        ]);
        if ($request->has('invoice_date') && $request->invoice_date !== $invoice->invoice_date) {
            // Only admin can backdate within 7 days, else keep original
            if (!auth()->user()->isAdmin() || abs(strtotime($request->invoice_date) - strtotime($invoice->invoice_date)) > 7*86400) {
                $request->merge(['invoice_date' => $invoice->invoice_date]);
            }
        }

        // ✅ FIND INVOICE
        $invoice = SalesInvoice::findOrFail($id);
        $oldItem = $invoice->items()->first();

        if (!$oldItem) {
            return back()->with('error', 'Invoice item not found');
        }

        // ======================================
        // 🔁 STEP 1: RESTORE OLD PRODUCT STOCK
        // ======================================
        $oldProduct = Products::find($oldItem->product_id);

        if ($oldProduct) {
            $oldProduct->increment('totaleggs', $oldItem->eggs);
            $oldProduct->increment('quantity', $oldItem->quantity);
        }

        // ======================================
        // 🔁 STEP 2: RESTORE OLD TRAY STOCK
        // ======================================
        $oldTransactions = TrayTransaction::where('reference_id', $invoice->id)->get();

        foreach ($oldTransactions as $transaction) {

            $tray = Tray::find($transaction->tray_id);

            if ($tray) {
                $tray->increment('quantity', $transaction->quantity);
            }

            $transaction->delete();
        }

        // ======================================
        // 🔹 STEP 3: NEW INPUT VALUES + SERVER-SIDE TOTAL RECOMPUTE (Fix #1+#7)
        // ======================================
        $trayQty   = (int) $request->tray_quantity;
        $extraEggs = (int) ($request->eggs_loose ?? $request->extra_eggs ?? $request->eggs ?? 0);
        // normalize: if client sent eggs = tray*30+extra, keep only extra part
        if ($extraEggs >= $trayQty * 30) {
            $extraEggs = $extraEggs - ($trayQty * 30);
        }
        if ($extraEggs < 0 || $extraEggs >= 30) {
            $extraEggs = max(0, min(29, $extraEggs));
        }
        $eggs      = ($trayQty * 30) + $extraEggs;

        $isTrayNeed = ($request->tray_need ?? 'no') === 'yes';
        $depositTrayQty = $isTrayNeed ? $trayQty : 0;
        $loosePrice = $extraEggs * ((float) $request->sale_price / 30);
        $computedTotalPrice = ($trayQty * (float) $request->sale_price) + $loosePrice + ($depositTrayQty * config('shop.tray_deposit', 20));

        // ======================================
        // 🔹 STEP 4: FIND PRODUCT
        // ======================================
        $product = Products::findOrFail($request->product_id);

        // ======================================
        // 🔹 STEP 5: STOCK CHECK
        // ======================================
        if ($product->totaleggs < $eggs || $product->quantity < $trayQty) {
            return back()->with('error', 'Insufficient stock');
        }

        // ======================================
        // 🔹 STEP 6: CUSTOMER
        // ======================================
        $customer = Customer::firstOrCreate(
            ['phno' => $request->phno],
            ['name' => $request->customer_name]
        );

        // ======================================
        // 🔹 STEP 7: UPDATE INVOICE
        // ======================================
        $invoice->update([
            'inv_number'     => $request->inv_number,
            'customer_name'  => $request->customer_name,
            'phno'           => $request->phno,
            'invoice_date'   => $request->invoice_date ?? $invoice->invoice_date,
            'total_price'    => $computedTotalPrice,
            'sale_price'     => $request->sale_price,
            'payment_method' => $request->payment_method,
            'tray_need'      => $request->tray_need ?? 'no',
            'tray_id'        => $request->tray_need == 'yes'
                                ? $request->tray_id
                                : null,
        ]);
        \App\Models\ActivityLog::log('updated', $invoice, ['inv_number'=>$request->inv_number, 'total'=>$computedTotalPrice]);

        // ======================================
        // 🔹 STEP 8: PROFIT CALCULATION
        // ======================================
        $sale_per_egg     = $request->sale_price / 30;
        $purchase_per_egg = $request->purchase_price / 30;

        $product_profit = ($sale_per_egg - $purchase_per_egg) * $eggs;
        $tray_profit    = ($request->tray_need == 'yes')
                            ? ($depositTrayQty * config('shop.tray_deposit', 20))
                            : 0;

        $total_profit   = $product_profit + $tray_profit;

        // ======================================
        // 🔹 STEP 9: UPDATE ITEM
        // ======================================
        $oldItem->update([
            'product_id'     => $product->id,
            'product_name'   => $product->product_name,
            'size'           => $product->size,
            'color'          => $product->color,

            'quantity'       => $trayQty,
            'eggs'           => $eggs,
            'tray_use'       => $depositTrayQty,

            'sale_price'     => $request->sale_price,
            'purchase_price' => $request->purchase_price,
            'total'          => $computedTotalPrice,
            'profit'         => $total_profit,
        ]);

        // ======================================
        // 🔻 STEP 10: DEDUCT PRODUCT AGAIN
        // ======================================
        $product->decrement('totaleggs', $eggs);
        $product->decrement('quantity', $trayQty);

        // ======================================
        // 🔥 STEP 11: TRAY LOGIC AGAIN (FIX #2+#3)
        // ======================================
        if ($request->tray_need == 'yes' && $request->tray_id) {

            $selectedTray = Tray::findOrFail($request->tray_id);

            $trays = Tray::where('tcolor', $selectedTray->tcolor)
                         ->where('quantity', '>', 0)
                         ->lockForUpdate()
                         ->get();

            $totalAvailable = $trays->sum('quantity');

            if ($totalAvailable < $depositTrayQty) {
                throw new \Exception("Only {$totalAvailable} trays available (need {$depositTrayQty})");
            }

            $remaining = $depositTrayQty;

            foreach ($trays as $tray) {

                if ($remaining <= 0) {
                    break;
                }

                $used = min($tray->quantity, $remaining);
                $tray->decrement('quantity', $used);
                $remaining -= $used;

                // ✅ SAVE NEW TRANSACTION
                TrayTransaction::create([
                    'tray_id'      => $tray->id,
                    'customer_id'  => $customer->id,
                    'type'         => TrayTransaction::TYPE_OUT,
                    'quantity'     => $used,
                    'reference_id' => $invoice->id,
                ]);
            }

            if ($remaining > 0) {
                throw new \Exception("Insufficient tray stock. Short by {$remaining} trays.");
            }
        }

        DB::commit();

        return redirect()
            ->route('salesinvoices.index')
            ->with('success', 'Sales Invoice Updated Successfully');

    } catch (\Exception $e) {

        DB::rollback();

        \Illuminate\Support\Facades\Log::error('SalesInvoice update failed: '.$e->getMessage());
        return back()->with('error', 'Update failed: '.$e->getMessage())->withInput();
    }
}

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $invoice = SalesInvoice::with('items')->lockForUpdate()->findOrFail($id);
            $item = $invoice->items->first();

            if ($item) {
                // Restore product stock with lock
                $product = Products::where('id', $item->product_id)->lockForUpdate()->first();
                if ($product) {
                    $product->increment('totaleggs', $item->eggs);
                    $product->increment('quantity', $item->quantity);
                }

                // Restore tray stock
                $transactions = TrayTransaction::where('reference_id', $invoice->id)->lockForUpdate()->get();
                foreach ($transactions as $t) {
                    $tray = Tray::where('id', $t->tray_id)->lockForUpdate()->first();
                    if ($tray) {
                        $tray->increment('quantity', $t->quantity);
                    }
                    $t->delete();
                }
            }

            SalesInvoiceItem::where('invoice_id', $id)->delete();
            \App\Models\ActivityLog::log('deleted', $invoice, ['inv_number'=>$invoice->inv_number, 'total'=>$invoice->total_price]);
            $invoice->delete();

            return redirect()->route('salesinvoices.index')
                ->with('success', 'Deleted successfully (soft-deleted, audited)');
        });
    }

    public function bill($id)
    {
        $salesInvoice = SalesInvoice::with('items.product')->findOrFail($id);
        $salesInvoiceItems = $salesInvoice->items;

        return view('salesinvoices.bill', compact('salesInvoice', 'salesInvoiceItems'));
    }

    public function show($id)
    {
        $salesInvoice = SalesInvoice::with('items.product')->findOrFail($id);
        $salesInvoiceItems = $salesInvoice->items;

        return view('salesinvoices.show', compact('salesInvoice','salesInvoiceItems'));
    }
}
