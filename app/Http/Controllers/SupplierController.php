<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Supplier master data: contact and address details, category and
 * ABN (normalised to bare digits on save). Plain CRUD plus the
 * per-supplier transactions listing (bills and payments — see
 * supplierTransactions()); no ledger involvement — deletion cascades
 * to the supplier's bills and payments at the database level.
 * quickStore() is the JSON quick-add for the bill forms, validating
 * manually so fetch callers get a 422 instead of the redirect a
 * validation exception renders.
 */
class SupplierController extends Controller
{
    /**
     * Alphabetical by name — the list is a lookup surface, not a
     * recency feed.
     */
    public function index()
    {
        $suppliers = Supplier::withCount('documents')
            ->orderBy('name')
            ->paginate(15);

        return view('suppliers.index', compact('suppliers'));
    }

    public function create()
    {
        return view('suppliers.create');
    }

    public function store(Request $request)
    {
        $validated = $this->validatedSupplier($request);

        Supplier::create($validated);

        return redirect()->route('suppliers.index')->with('success', 'Supplier created successfully.');
    }

    /**
     * Quick-add from the bill create/edit forms: creates the supplier and
     * returns it as JSON so the caller can drop it into its select.
     */
    public function quickStore(Request $request)
    {
        // The app only renders validation exceptions as JSON for api/*
        // paths (bootstrap/app.php), so validate manually to give the
        // fetch caller a 422 instead of a redirect.
        $validator = Validator::make($request->all(), $this->supplierRules());

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $supplier = Supplier::create($validator->validated());

        return response()->json(['id' => $supplier->id, 'name' => $supplier->name]);
    }

    private function validatedSupplier(Request $request): array
    {
        return $request->validate($this->supplierRules());
    }

    private function supplierRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'postcode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'abn' => 'nullable|string|max:20',
            'category' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ];
    }

    /**
     * Contact details plus the ten most recent AP documents (bills
     * and payments, newest first) for the transactions panel.
     */
    public function show(Supplier $supplier)
    {
        $supplier->load('documents');
        $transactions = $this->supplierTransactions($supplier)
            ->orderByDesc('date')
            ->orderByDesc('number')
            ->limit(10)
            ->get();

        return view('suppliers.show', compact('supplier', 'transactions'));
    }

    /**
     * The supplier's full transaction history — bills and payments
     * merged, newest first. Bills never post to the IFRS ledger (cash
     * basis) and the ledger carries no supplier key, so the AP
     * documents are the supplier's complete money trail; each row
     * links to the bill's or payment's own screen.
     */
    public function transactions(Supplier $supplier)
    {
        $transactions = $this->supplierTransactions($supplier)
            ->orderByDesc('date')
            ->orderByDesc('number')
            ->paginate(15);

        return view('suppliers.transactions', compact('supplier', 'transactions'));
    }

    /**
     * Bills and bill payments for the supplier, unioned into one
     * normalised shape (kind, id, date, number, amount, status) so
     * the money trail can be ordered and paginated as a single
     * stream. Raw ids only — the views build the per-kind links.
     * Callers order by date with the unique number as tie-breaker so
     * equal dates never shuffle across page boundaries.
     */
    private function supplierTransactions(Supplier $supplier): Builder
    {
        $bills = DB::table('bills')
            ->selectRaw("'bill' as kind, id, bill_date as date, bill_number as number, total as amount, status")
            ->where('supplier_id', $supplier->id);

        return DB::table('bill_payments')
            ->selectRaw("'payment' as kind, id, payment_date as date, payment_number as number, amount, status")
            ->where('supplier_id', $supplier->id)
            ->unionAll($bills);
    }

    public function edit(Supplier $supplier)
    {
        $supplier->load('documents');

        return view('suppliers.edit', compact('supplier'));
    }

    public function update(Request $request, Supplier $supplier)
    {
        $validated = $this->validatedSupplier($request);

        $supplier->update($validated);

        return redirect()->route('suppliers.index')->with('success', 'Supplier updated successfully.');
    }

    public function destroy(Supplier $supplier)
    {
        $supplier->delete();

        return redirect()->route('suppliers.index')->with('success', 'Supplier deleted successfully.');
    }
}
