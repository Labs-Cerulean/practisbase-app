@extends('layouts.app')

@section('page_title', 'Director reimbursement')

@section('content')
    <div style="max-width: 720px; margin: 0 auto;">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1rem;">
            <div>
                <h1 style="font-size: 1.4rem; color: var(--primary-navy); margin: 0 0 0.25rem;">Director reimbursement</h1>
                <p style="margin: 0; color: var(--text-muted); font-size: 0.9rem; line-height: 1.45; max-width: 40rem;">
                    Attach the PDF. Type a short description, the date the company pays the director, and the amount.
                    The PDF holds the bill detail, so you do not retype it. This posts one general cost the director paid, with no VAT split, then one refund for that amount.
                </p>
                <p style="margin: 0.55rem 0 0; color: var(--text-muted); font-size: 0.85rem; line-height: 1.45;">
                    The August–November 2026 office sheet stays on
                    <a href="/company/expenses/office-reimbursement" style="color: var(--primary-cerulean); font-weight: 600;">Office reimbursement</a>.
                </p>
            </div>
            <a href="/company/expenses" style="color: var(--text-muted); font-weight: 600; font-size: 0.85rem; text-decoration: none;">Back to expenses</a>
        </div>

        @if($errors->any())
            <div style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: var(--radius-lg); padding: 0.85rem 1.1rem; margin-bottom: 1rem; font-size: 0.9rem;">
                @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
        @endif

        <form id="directorReimbursementForm" method="POST" action="/company/expenses/director-reimbursement" enctype="multipart/form-data" style="background: white; border: 1px solid var(--border-light); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); padding: 1rem 1.1rem;">
            @csrf
            <div style="margin-bottom: 1rem;">
                <label for="reimbursementDescription" style="display: block; font-weight: 600; margin-bottom: 0.4rem; font-size: 0.9rem;">Description</label>
                <input id="reimbursementDescription" type="text" name="description" value="{{ old('description') }}" maxlength="1000" required style="width: 100%; padding: 0.65rem 0.75rem; border: 1px solid var(--border-light); border-radius: var(--radius-md);">
            </div>
            <div style="margin-bottom: 1rem;">
                <label for="reimbursementDate" style="display: block; font-weight: 600; margin-bottom: 0.4rem; font-size: 0.9rem;">Date the company pays the director</label>
                <input id="reimbursementDate" type="date" name="paid_on" value="{{ old('paid_on', date('Y-m-d')) }}" max="{{ $dateMax }}" required style="padding: 0.65rem 0.75rem; border: 1px solid var(--border-light); border-radius: var(--radius-md);">
                <p style="margin: 0.4rem 0 0; font-size: 0.78rem; color: var(--text-muted); line-height: 1.4;">Not after today. A closed year or locked books refuses the save.</p>
            </div>
            <div style="margin-bottom: 1rem;">
                <label for="reimbursementAmount" style="display: block; font-weight: 600; margin-bottom: 0.4rem; font-size: 0.9rem;">Amount</label>
                <input id="reimbursementAmount" type="number" name="amount" value="{{ old('amount') }}" step="0.01" min="0.01" inputmode="decimal" required style="width: 100%; max-width: 12rem; padding: 0.65rem 0.75rem; border: 1px solid var(--border-light); border-radius: var(--radius-md);">
                <p style="margin: 0.45rem 0 0; font-size: 0.78rem; color: var(--text-muted); line-height: 1.4;">The company pays the director</p>
                <div id="reimbursementTotal" style="display: inline-block; margin-top: 0.2rem; font-size: 1.4rem; font-weight: 700; color: var(--primary-navy); border-bottom: 1px dotted var(--primary-navy); cursor: pointer;">—</div>
            </div>
            <div style="margin-bottom: 1rem;">
                <label for="reimbursementFile" style="display: block; font-weight: 600; margin-bottom: 0.4rem; font-size: 0.9rem;">PDF</label>
                <input id="reimbursementFile" type="file" name="receipt" accept=".pdf,application/pdf" required style="width: 100%; padding: 0.4rem 0;">
                <p style="margin: 0.35rem 0 0; font-size: 0.78rem; color: var(--text-muted); line-height: 1.4;">Required. This file is the detail. It is kept on the expense.</p>
            </div>
            <button type="submit" id="reimbursementSubmit" style="background: var(--primary-cerulean); color: white; border: none; padding: 0.7rem 1.15rem; border-radius: var(--radius-md); font-weight: 700; cursor: pointer;">Post reimbursement</button>
        </form>
    </div>

    <script>
        (function () {
            var form = document.getElementById('directorReimbursementForm');
            var amount = document.getElementById('reimbursementAmount');
            var total = document.getElementById('reimbursementTotal');
            if (!form || !amount || !total) return;

            function refresh() {
                var raw = String(amount.value).trim();
                if (raw === '') {
                    total.textContent = '—';
                    return;
                }
                var value = Number(raw);
                if (!isFinite(value)) {
                    total.textContent = '—';
                    return;
                }
                total.textContent = '€' + (Math.round(value * 100) / 100).toFixed(2);
            }

            amount.addEventListener('input', refresh);
            total.addEventListener('click', function () { amount.focus(); });
            form.addEventListener('submit', function (event) {
                if (form.getAttribute('data-pb-submitting') === '1') {
                    event.preventDefault();
                    return;
                }
                form.setAttribute('data-pb-submitting', '1');
                var button = document.getElementById('reimbursementSubmit');
                if (button) {
                    button.textContent = 'Posting…';
                    setTimeout(function () { button.disabled = true; }, 0);
                }
            });
            refresh();
        })();
    </script>
@endsection
