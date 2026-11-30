@php
    $receiptKind = null;
    $receiptUrl = null;
    $receiptPath = ($linkedReceipts[$expense->id] ?? null)
        ?: \App\Support\CompanyStoredFile::owned($expense->receipt_path, \App\Support\TenantStorage::companyReceiptsPath((int) $expense->user_id));
    if ($receiptPath !== null) {
        $receiptKind = \App\Support\CompanyStoredFile::previewKind($receiptPath);
        $receiptUrl = '/company/expenses/'.$expense->id.'/receipt';
    }
    $proofKind = null;
    $proofUrl = null;
    $paidWithProof = $expense->payment
        && filled($expense->payment->proof_path)
        && ! $expense->isReversed()
        && (
            ($expense->funded_by === 'director' && $expense->director_refunded_at)
            || $expense->funded_by === 'payable'
        );
    $proofPath = $paidWithProof
        ? \App\Support\CompanyStoredFile::owned($expense->payment->proof_path, \App\Support\TenantStorage::companyPaymentsPath((int) $expense->user_id))
        : null;
    if ($proofPath !== null) {
        $proofKind = \App\Support\CompanyStoredFile::previewKind($proofPath);
        $proofUrl = '/company/expenses/payments/'.$expense->payment->id.'/proof';
    }
    $hasFile = $receiptUrl || $proofUrl;
    $partyName = \App\Support\DirectorReimbursement::partyName($expense, $directorName ?? '');
    $missingSupplier = \App\Support\DirectorReimbursement::warnsMissingSupplier($expense);
@endphp
<details class="expense-fold" data-expense-line data-drop-url="/company/expenses/{{ $expense->id }}/receipt" style="background: {{ $expense->isReversed() ? '#f8fafc' : 'white' }}; border: 1px solid var(--border-light); border-radius: var(--radius-md);">
    <summary style="display: flex; justify-content: space-between; gap: 0.75rem; align-items: center; padding: 0.7rem 0.85rem; cursor: pointer;">
        <span class="fold-mark" aria-hidden="true" style="color: var(--text-muted); font-size: 0.75rem; flex: 0 0 auto;">▸</span>
        <span style="min-width: 0; flex: 1;">
            <span style="display: block; font-weight: 700; color: var(--primary-navy); font-size: 0.92rem;">
                {{ $partyName }}
                @if($expense->isOwedToDirector())
                    <span style="margin-left: 0.3rem; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 0.1rem 0.35rem; vertical-align: middle;">Owed</span>
                @endif
                @if($expense->isAwaitingSupplierPayment())
                    <span style="margin-left: 0.3rem; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 0.1rem 0.35rem; vertical-align: middle;">To pay</span>
                @endif
                @if($missingSupplier)
                    <span style="margin-left: 0.3rem; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 0.1rem 0.35rem; vertical-align: middle;">No supplier</span>
                @endif
                @if($expense->isReversed())
                    <span style="margin-left: 0.3rem; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: #991b1b; background: #fef2f2; border: 1px solid #fecaca; border-radius: var(--radius-md); padding: 0.1rem 0.35rem; vertical-align: middle;">Reversed</span>
                @endif
                @if($expense->is_reverse_charge)
                    <span style="margin-left: 0.3rem; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 0.1rem 0.35rem; vertical-align: middle;">Reverse charge</span>
                @endif
                @if(!$hasFile)
                    <span class="expense-missing-file" style="margin-left: 0.3rem; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 0.1rem 0.35rem; vertical-align: middle;">No file</span>
                @endif
            </span>
            <span style="display: block; margin-top: 0.15rem; font-size: 0.78rem; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                {{ $expense->expense_date->format('d M Y') }}
                · {{ $expense->description }}
            </span>
        </span>
        <span style="text-align: right; flex: 0 0 auto;">
            <span style="display: block; font-weight: 700; color: var(--primary-navy);">€{{ number_format($expense->cashTotal(), 2) }}</span>
        </span>
    </summary>
    <div style="padding: 0.75rem 0.9rem 0.9rem; border-top: 1px solid var(--border-light);">
        <div class="expense-audit{{ $hasFile ? ' has-file' : '' }}">
            <div>
                <div style="font-size: 0.85rem; color: var(--primary-navy); line-height: 1.45;">{{ $expense->description }}</div>
                <div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 0.25rem; line-height: 1.45;">
                    {{ $expense->expense_date->format('d M Y') }}
                    @if($expense->supplier_invoice_number)
                        · {{ $expense->supplier_invoice_number }}
                    @endif
                    · {{ $categories[$expense->category] ?? $expense->category }}
                    · {{ $expense->fundingLabel() }}
                    @if($expense->is_pre_incorporation) · pre-incorporation @endif
                    <br>
                    ex-VAT €{{ number_format((float) $expense->amount, 2) }}
                    @if($expense->is_reverse_charge)
                        · RC VAT €{{ number_format((float) $expense->vat_amount, 2) }} (out=in)
                    @elseif($expense->category === 'meals')
                        · VAT €{{ number_format((float) $expense->vat_amount, 2) }} blocked, in the cost
                    @else
                        · VAT €{{ number_format((float) $expense->vat_amount, 2) }}
                    @endif
                    @if($expense->category === 'computer' && !$expense->isReversed())
                        <br>Wear and tear
                        @foreach($expense->computerWearAndTear() as $slice)
                            €{{ number_format($slice['amount'], 2) }} on {{ \Illuminate\Support\Carbon::parse($slice['date'])->format('j M Y') }}@if(!$loop->last), @endif
                        @endforeach
                    @endif
                    @if($expense->isReversed())
                        <br>Reversed {{ $expense->reversed_at->format('d M Y') }}@if($expense->reversal_note) · {{ $expense->reversal_note }}@endif
                    @endif
                    @if($expense->funded_by === 'director' && $expense->director_refunded_at && !$expense->isReversed())
                        <br><span style="color: #059669;">Refunded {{ $expense->director_refunded_at->format('d M Y') }}</span>
                        @if($proofUrl)
                            · <a href="#expense-proof-{{ $expense->id }}" style="color: var(--primary-cerulean); font-weight: 600; text-decoration: none;">Payment proof</a>
                        @endif
                    @endif
                    @if($expense->funded_by === 'payable' && $expense->payment && !$expense->isReversed())
                        <br><span style="color: #059669;">Paid {{ $expense->payment->paid_on->format('d M Y') }}</span>
                        @if($proofUrl)
                            · <a href="#expense-proof-{{ $expense->id }}" style="color: var(--primary-cerulean); font-weight: 600; text-decoration: none;">Payment proof</a>
                        @endif
                    @endif
                </div>
            </div>
            @if($hasFile)
                <div class="expense-files">
                    @if($receiptUrl)
                        @include('company._expense-file', [
                            'anchor' => 'expense-receipt-'.$expense->id,
                            'label' => 'Receipt',
                            'title' => 'Receipt for '.$expense->description,
                            'url' => $receiptUrl,
                            'kind' => $receiptKind,
                        ])
                    @endif
                    @if($proofUrl)
                        @include('company._expense-file', [
                            'anchor' => 'expense-proof-'.$expense->id,
                            'label' => 'Payment proof',
                            'title' => 'Payment proof for '.$expense->description,
                            'url' => $proofUrl,
                            'kind' => $proofKind,
                        ])
                    @endif
                </div>
            @endif
        </div>
        @if(!$hasFile)
            <p data-drop-hint style="margin: 0.65rem 0 0; font-size: 0.8rem; color: var(--text-muted);">Drop a PDF here to attach it. The expense can be saved without one.</p>
        @endif
        <div style="display: flex; flex-wrap: wrap; gap: 0.5rem; margin-top: 0.75rem; align-items: center;">
            @php
                $correctingExpense = (string) old('expense_id') === (string) $expense->id;
                $dateMax = date('Y-m-d');
                $periodEnd = isset($profile) && $profile->first_period_end
                    ? $profile->first_period_end->format('Y-m-d')
                    : \App\Support\CompanyBooks::FIRST_PERIOD_END;
                if ($dateMax > $periodEnd) {
                    $dateMax = $periodEnd;
                }
                $dateValue = $correctingExpense
                    ? old('expense_date', $expense->expense_date->format('Y-m-d'))
                    : $expense->expense_date->format('Y-m-d');
                $descriptionValue = $correctingExpense
                    ? old('description', $expense->description)
                    : $expense->description;
                $categoryValue = $correctingExpense
                    ? old('category', $expense->category)
                    : $expense->category;
            @endphp
            <form method="POST" action="/company/expenses/{{ $expense->id }}/correct" data-correct-date data-period-end="{{ $periodEnd }}" style="display: flex; flex-wrap: wrap; gap: 0.35rem; align-items: center; width: 100%;">
                @csrf
                <input type="hidden" name="expense_id" value="{{ $expense->id }}">
                <input type="date" name="expense_date" value="{{ $dateValue }}" max="{{ $dateMax }}" required aria-label="Expense date" style="padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem;">
                <select name="category" aria-label="Expense category" @disabled($expense->category === 'computer') style="padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem; background: white;">
                    @foreach($categories as $key => $label)
                        @if($key === 'computer' && $expense->category !== 'computer')
                            @continue
                        @endif
                        <option value="{{ $key }}" @selected($categoryValue === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <input type="text" name="description" value="{{ $descriptionValue }}" maxlength="1000" required aria-label="Expense description" style="flex: 1; min-width: 10rem; padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem;">
                <button type="submit" style="font-size: 0.8rem; font-weight: 600; background: var(--primary-navy); color: white; border: none; border-radius: var(--radius-md); padding: 0.4rem 0.7rem; cursor: pointer;">Save correction</button>
                <span data-date-note style="flex-basis: 100%; font-size: 0.75rem; color: var(--text-muted);">A locked year cannot be changed. The date cannot be after today or after 31 December 2026. Changing the category rewrites this expense's account. A meal keeps the VAT in the cost. The amount, who paid, and the receipt stay.</span>
            </form>
            @if($missingSupplier && $suppliers->isNotEmpty())
                <form method="POST" action="/company/expenses/{{ $expense->id }}/supplier" style="display: flex; flex-wrap: wrap; gap: 0.35rem; align-items: center;">
                    @csrf
                    <select name="company_supplier_id" required style="padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem; background: white;">
                        <option value="">Assign supplier</option>
                        @foreach($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" @selected(($suggestions[$expense->id] ?? null) === $supplier->id)>{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" style="font-size: 0.8rem; font-weight: 600; background: var(--primary-navy); color: white; border: none; border-radius: var(--radius-md); padding: 0.4rem 0.7rem; cursor: pointer;">Save supplier</button>
                </form>
            @endif
            @if($expense->isAwaitingSupplierPayment())
                <a href="/company/expenses/pay?kind=supplier&supplier={{ $expense->company_supplier_id }}" style="font-size: 0.8rem; font-weight: 600; color: var(--primary-cerulean); text-decoration: none;">Record payment</a>
            @endif
            @if($expense->isOwedToDirector())
                <form method="POST" action="/company/expenses/{{ $expense->id }}/refund" style="display: flex; flex-wrap: wrap; gap: 0.35rem; align-items: center;">
                    @csrf
                    <input type="date" name="director_refunded_at" value="{{ date('Y-m-d') }}" max="{{ date('Y-m-d') }}" required style="padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem;">
                    <input type="text" name="refund_reference" placeholder="BOV ref (optional)" style="width: 8rem; padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem;">
                    <button type="submit" style="font-size: 0.8rem; font-weight: 600; background: #059669; color: white; border: none; border-radius: var(--radius-md); padding: 0.4rem 0.7rem; cursor: pointer;">Mark refunded</button>
                </form>
            @endif
            @if(!$expense->isReversed())
                <form method="POST" action="/company/expenses/{{ $expense->id }}/reverse" style="display: flex; flex-wrap: wrap; gap: 0.35rem; align-items: center; width: 100%;" onsubmit="return confirm('Reverse this expense? The original journal stays, and an opposite entry removes it from the totals. You can then log the correct amount.');">
                    @csrf
                    <input type="date" name="reversed_at" value="{{ date('Y-m-d') }}" min="{{ $expense->expense_date->format('Y-m-d') }}" max="{{ date('Y-m-d') }}" required style="padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem;">
                    <input type="text" name="reversal_note" placeholder="Why (optional)" maxlength="500" style="flex: 1; min-width: 8rem; padding: 0.35rem 0.5rem; border: 1px solid var(--border-light); border-radius: var(--radius-md); font-size: 0.8rem;">
                    <button type="submit" style="font-size: 0.8rem; font-weight: 600; background: white; color: #991b1b; border: 1px solid #fecaca; border-radius: var(--radius-md); padding: 0.4rem 0.7rem; cursor: pointer;">Reverse</button>
                </form>
            @endif
            @if($expense->isReversed() && !$expense->company_expense_payment_id)
                @php
                    $removeConfirm = 'Remove '.$expense->description.' and its reversal? Both lines leave the books. They already cancel, so the totals stay the same.';
                @endphp
                <form method="POST" action="/company/expenses/{{ $expense->id }}/remove" onsubmit="return confirm(@js($removeConfirm));">
                    @csrf
                    <button type="submit" style="font-size: 0.8rem; font-weight: 600; background: white; color: #991b1b; border: 1px solid #fecaca; border-radius: var(--radius-md); padding: 0.4rem 0.7rem; cursor: pointer;">Remove mistaken entry</button>
                </form>
            @endif
        </div>
    </div>
</details>
