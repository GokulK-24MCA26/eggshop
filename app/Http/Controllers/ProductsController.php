<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\products;
use App\Models\Tray;
use App\Models\TrayTransaction;
use Doctrine\DBAL\Query;
use Illuminate\Support\Facades\DB;

class ProductsController extends Controller
{
    public function index(Request $request)
    {
        $query = products::query();
        if($request->product_name){
            $query->where('product_name','like','%'.$request->product_name.'%');
        }
        if($request->size){
            $query->where('size','like','%'.$request->size.'%');
        }
        if($request->color){
            $query->where('color','like','%'.$request->color.'%');
        }
        $products=$query->orderBy('id','desc')->paginate(20);
        // P10: separate filter sources from paginated set
        $sizes = products::select('size')->distinct()->pluck('size');
        $colors = products::select('color')->distinct()->pluck('color');

        return view('products.index', compact('products','sizes','colors'));
    }

    public function productsearch(Request $request){
        $query=products::query();
        if($request->product_name){
             $query->where('product_name','like','%'.$request->product_name.'%');
        }
         if($request->size){
            $query->where('size','like','%'.$request->size.'%');
        }
         if($request->color){
            $query->where('color','like','%'.$request->color.'%');
        }
        $product=$query->limit(20)->distinct()->get(['id','product_name','size','color','sale_price','quantity']);
        return response()->json($product);
    }

    public function create()
    {
        $trays = Tray::where('quantity', '>', 0)->get();
        return view('products.create', compact('trays'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'product_name'   => 'required|string|max:255',
            'size'           => 'required|in:small,medium,large',
            'color'          => 'required|in:white,brown',
            'quantity'       => 'required|integer|min:1',
            'tray_color'     => 'required|string|max:255',
            'status'         => 'required|in:active,inactive',
            'purchase_price' => 'required|numeric|min:0',
            'sale_price'     => 'required|numeric|min:0|gte:purchase_price',
        ]);
        $validated['tray_color'] = strtolower(trim($validated['tray_color']));
        $validated['eggprice']  = $validated['sale_price'] / 30;
        $validated['totaleggs'] = $validated['quantity'] * 30;

        return DB::transaction(function () use ($validated) {
            // FIX P1+P8: case-insensitive lock
            $traysLocked = Tray::whereRaw('LOWER(tcolor)=?', [$validated['tray_color']])->where('quantity', '>', 0)->lockForUpdate()->get();
            $totalStock = $traysLocked->sum('quantity');

            if ($validated['quantity'] > $totalStock) {
                throw new \Illuminate\Validation\ValidationException(
                    validator([], []),
                    response()->redirectToRoute('products.create')->withErrors(['quantity' => 'Not enough trays available. Available: ' . $totalStock])->withInput()
                );
            }

            // Deduct from locked trays
            $remaining = $validated['quantity'];

            foreach ($traysLocked as $tray) {
                if ($remaining <= 0) break;

                $deduct = min($tray->quantity, $remaining);
                $tray->decrement('quantity', $deduct);
                $remaining -= $deduct;

                // Record transaction - FIX 8: use constant
                TrayTransaction::create([
                    'tray_id'  => $tray->id,
                    'type'     => TrayTransaction::TYPE_OUT,
                    'quantity' => $deduct,
                ]);
            }

            if ($remaining > 0) {
                throw new \Exception("Insufficient tray stock after deduction. Short by {$remaining} trays.");
            }

            products::create($validated);

            return redirect()->route('products.index')->with('success', 'Product created successfully');
        });
    }

    public function show(products $product)
    {
        return view('products.show', compact('product'));
    }

    public function edit(products $product)
    {
        $trays = Tray::all();
        return view('products.edit', compact('product', 'trays'));
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'product_name'   => 'required|string|max:255',
            'size'           => 'required|in:small,medium,large',
            'color'          => 'required|in:white,brown',
            'quantity'       => 'required|integer|min:1',
            'tray_color'     => 'required|string|max:255',
            'status'         => 'required|in:active,inactive',
            'purchase_price' => 'required|numeric|min:0',
            'sale_price'     => 'required|numeric|min:0|gte:purchase_price',
        ]);
        $validated['tray_color'] = strtolower(trim($validated['tray_color']));
        $validated['eggprice']  = $validated['sale_price'] / 30;
        $validated['totaleggs'] = $validated['quantity'] * 30;

        $product = products::findOrFail($id);

        return DB::transaction(function () use ($product, $validated) {
            $oldColor = strtolower(trim($product->tray_color ?? ''));
            $oldQty   = $product->quantity;
            $newColor = $validated['tray_color'];
            $newQty   = $validated['quantity'];

            // P3/P4: optimize same-color diff to avoid double history
            if ($oldColor === $newColor) {
                $diff = $newQty - $oldQty;
                if ($diff !== 0) {
                    if ($diff > 0) {
                        // Need more trays
                        $traysLocked = Tray::whereRaw('LOWER(tcolor)=?', [$newColor])->where('quantity', '>', 0)->lockForUpdate()->get();
                        $totalStock = $traysLocked->sum('quantity');
                        if ($diff > $totalStock) {
                            throw new \Illuminate\Validation\ValidationException(
                                validator([], []),
                                response()->redirectToRoute('products.edit', $product->id)->withErrors(['quantity' => 'Not enough trays available. Need '.$diff.' have '.$totalStock])->withInput()
                            );
                        }
                        $remaining = $diff;
                        foreach ($traysLocked as $tray) {
                            if ($remaining <= 0) break;
                            $deduct = min($tray->quantity, $remaining);
                            $tray->decrement('quantity', $deduct);
                            $remaining -= $deduct;
                            TrayTransaction::create(['tray_id'=>$tray->id,'type'=>TrayTransaction::TYPE_OUT,'quantity'=>$deduct]);
                        }
                    } else {
                        // Return surplus
                        $tray = Tray::whereRaw('LOWER(tcolor)=?', [$oldColor])->lockForUpdate()->first();
                        if (!$tray) { $tray = Tray::create(['tcolor'=>$oldColor,'quantity'=>0]); $tray = Tray::where('id',$tray->id)->lockForUpdate()->first(); }
                        $tray->increment('quantity', abs($diff));
                        TrayTransaction::create(['tray_id'=>$tray->id,'type'=>TrayTransaction::TYPE_RETURN,'quantity'=>abs($diff)]);
                    }
                }
            } else {
            // Different color: return old, deduct new
            if ($oldQty > 0) {
                $tray = Tray::whereRaw('LOWER(tcolor)=?', [$oldColor])->lockForUpdate()->first();
                if (!$tray) { $tray = Tray::create(['tcolor'=>$oldColor,'quantity'=>0]); $tray = Tray::where('id',$tray->id)->lockForUpdate()->first(); }
                $tray->increment('quantity', $oldQty);
                TrayTransaction::create(['tray_id'=>$tray->id,'type'=>TrayTransaction::TYPE_RETURN,'quantity'=>$oldQty]);
            }
            $traysLocked = Tray::whereRaw('LOWER(tcolor)=?', [$newColor])->where('quantity', '>', 0)->lockForUpdate()->get();
            $totalStock = $traysLocked->sum('quantity');
            if ($newQty > $totalStock) {
                throw new \Illuminate\Validation\ValidationException(
                    validator([], []),
                    response()->redirectToRoute('products.edit', $product->id)->withErrors(['quantity' => 'Not enough trays available. Available: ' . $totalStock])->withInput()
                );
            }
            $remaining = $newQty;
            foreach ($traysLocked as $tray) {
                if ($remaining <= 0) break;
                $deduct = min($tray->quantity, $remaining);
                $tray->decrement('quantity', $deduct);
                $remaining -= $deduct;
                TrayTransaction::create(['tray_id'=>$tray->id,'type'=>TrayTransaction::TYPE_OUT,'quantity'=>$deduct]);
            }
            if ($remaining > 0) { throw new \Exception("Insufficient tray stock. Short by {$remaining}"); }
            }

            $product->update($validated);

            return redirect()->route('products.index')->with('success', 'Product updated successfully');
        });
    }

    public function destroy(products $product)
    {
        // FIX 7: Prevent orphan invoice items
        if (\App\Models\SalesInvoiceItem::where('product_id', $product->id)->exists() || \App\Models\purchase_invoices_items::where('product_id', $product->id)->exists()) {
            return redirect()->route('products.index')->with('error', 'Cannot delete product with existing invoices. Deactivate instead.');
        }
        return DB::transaction(function () use ($product) {
            if ($product->tray_color && $product->quantity > 0) {
                $norm = strtolower(trim($product->tray_color));
                $tray = Tray::whereRaw('LOWER(tcolor)=?', [$norm])->lockForUpdate()->first();
                if (!$tray) { $tray = Tray::create(['tcolor'=>$norm,'quantity'=>0]); $tray = Tray::where('id',$tray->id)->lockForUpdate()->first(); }
                $tray->increment('quantity', $product->quantity);

                TrayTransaction::create([
                    'tray_id'  => $tray->id,
                    'type'     => TrayTransaction::TYPE_RETURN,
                    'quantity' => $product->quantity,
                ]);
            }

            $product->delete();

            return redirect()->route('products.index')->with('success', 'Product deleted successfully');
        });
    }
}
