<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\CompanyExpense;
use App\Models\CompanyExpensePayment;
use App\Models\CompanySupplier;
use App\Support\CompanyBooks;
use App\Support\CompanyCorrectionGuard;
use App\Support\DirectorReimbursement;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $profile = CompanyBooks::ensureProfile($user);
        $year = (int) $request->input('year', $profile->first_period_end->format('Y'));

        DirectorReimbursement::allocateOutstanding((int) $user->id, (string) $user->name);

        $suppliers = CompanySupplier::where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        $expenses = CompanyExpense::where('user_id', $user->id)
            ->whereYear('expense_date', $year)
            ->get();

        $paymentIds = $expenses->pluck('company_expense_payment_id')->filter()->unique()->values();
        $payments = $paymentIds->isEmpty()
            ? collect()
            : CompanyExpensePayment::where('user_id', $user->id)
                ->whereIn('id', $paymentIds->all())
                ->get()
                ->keyBy('id');

        $spend = [];
        $unassignedCount = 0;
        $unassignedCash = 0.0;
        foreach ($expenses as $expense) {
            if ($expense->isReversed()) {
                continue;
            }
            $expense->setRelation(
                'payment',
                $expense->company_expense_payment_id ? $payments->get($expense->company_expense_payment_id) : null
            );
            if (! $expense->company_supplier_id) {
                if (DirectorReimbursement::isUnassignedReimbursement($expense)) {
                    continue;
                }
                $unassignedCount++;
                $unassignedCash += $expense->cashTotal();

                continue;
            }
            $id = (int) $expense->company_supplier_id;
            if (! isset($spend[$id])) {
                $spend[$id] = ['count' => 0, 'net' => 0.0, 'cash' => 0.0];
            }
            $spend[$id]['count']++;
            $spend[$id]['net'] += (float) $expense->amount;
            $spend[$id]['cash'] += $expense->cashTotal();
        }

        $ranked = $suppliers->sortByDesc(fn (CompanySupplier $supplier) => $spend[$supplier->id]['cash'] ?? 0)->values();

        return view('company.suppliers-index', [
            'suppliers' => $ranked,
            'spend' => $spend,
            'year' => $year,
            'categories' => CompanyExpense::CATEGORIES,
            'unassignedCount' => $unassignedCount,
            'unassignedCash' => $unassignedCash,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'vat_number' => 'nullable|string|max:64',
            'email' => 'nullable|email|max:255',
            'country' => 'nullable|string|max:80',
            'address' => 'nullable|string|max:1000',
            'default_category' => 'nullable|in:'.implode(',', array_keys(CompanyExpense::CATEGORIES)),
        ]);

        $supplier = CompanySupplier::resolveForUser($user->id, $validated['name'], [
            'vat_number' => $validated['vat_number'] ?? null,
            'email' => $validated['email'] ?? null,
            'country' => $validated['country'] ?? null,
            'address' => $validated['address'] ?? null,
            'default_category' => $validated['default_category'] ?? null,
        ]);

        return redirect('/company/suppliers')->with('success', 'Supplier saved: '.$supplier->name.'.');
    }

    public function updateName(Request $request, int $supplier)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $name = trim(preg_replace('/\s+/', ' ', $validated['name']) ?? '');
        if ($name === '') {
            return back()->withErrors([
                'name' => 'Enter the supplier name.',
            ])->withInput();
        }

        try {
            DB::transaction(function () use ($user, $supplier, $name) {
                $model = CompanySupplier::where('user_id', $user->id)
                    ->where('id', $supplier)
                    ->lockForUpdate()
                    ->first();

                if (! $model) {
                    abort(404);
                }

                $duplicate = CompanySupplier::where('user_id', $user->id)
                    ->where('id', '!=', $model->id)
                    ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'name' => 'A supplier with that name is already saved.',
                    ]);
                }

                $dates = CompanyExpense::where('user_id', $user->id)
                    ->where('company_supplier_id', $model->id)
                    ->pluck('expense_date')
                    ->all();
                CompanyCorrectionGuard::assertDatesMutable($user->id, $dates);

                if ($model->name !== $name) {
                    $model->update(['name' => $name]);
                }
            });
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (QueryException) {
            return back()->withErrors([
                'name' => 'A supplier with that name is already saved.',
            ])->withInput();
        }

        return redirect('/company/suppliers')->with('success', 'Supplier name saved: '.$name.'.');
    }
}
