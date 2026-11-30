@extends('layouts.app')

@section('page_title', 'Office reimbursement')

@section('content')
    <div style="max-width: 920px; margin: 0 auto;">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1rem;">
            <div>
                <h1 style="font-size: 1.4rem; color: var(--primary-navy); margin: 0 0 0.25rem;">Office reimbursement</h1>
                <p style="margin: 0; color: var(--text-muted); font-size: 0.9rem; line-height: 1.45; max-width: 40rem;">
                    Home office utilities, August 2026 – November 2026. 20 sqm of 100 sqm, so 20% of each bill.
                    Input VAT reclaimed is 0%. The company pays the director €{{ number_format($total, 2) }}, not the household total of €{{ number_format($gross, 2) }}.
                </p>
                <p style="margin: 0.55rem 0 0; color: var(--text-muted); font-size: 0.85rem; line-height: 1.45;">
                    This page is only that sheet. The next reimbursement is the
                    <a href="/company/expenses/director-reimbursement" style="color: var(--primary-cerulean); font-weight: 600;">blank director reimbursement</a>.
                </p>
            </div>
            <a href="/company/expenses" style="color: var(--text-muted); font-weight: 600; font-size: 0.85rem; text-decoration: none;">Back to expenses</a>
        </div>

        @if($errors->any())
            <div style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: var(--radius-lg); padding: 0.85rem 1.1rem; margin-bottom: 1rem; font-size: 0.9rem;">
                @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
        @endif

        <div style="background: white; border: 1px solid var(--border-light); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); padding: 1rem 1.1rem; margin-bottom: 1rem;">
            <div style="font-size: 0.75rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 0.6rem;">Summary on the sheet</div>
            <table style="width: 100%; border-collapse: collapse; font-size: 0.88rem;">
                <thead>
                    <tr>
                        <th style="text-align: left; padding: 0.4rem 0; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Category</th>
                        <th style="text-align: right; padding: 0.4rem 0; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Gross bills</th>
                        <th style="text-align: right; padding: 0.4rem 0; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">20%</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($summaries as $row)
                        <tr>
                            <td style="padding: 0.45rem 0; border-bottom: 1px solid #f1f5f9;">{{ $row['label'] }}</td>
                            <td style="padding: 0.45rem 0; border-bottom: 1px solid #f1f5f9; text-align: right;">€{{ number_format($row['gross'], 2) }}</td>
                            <td style="padding: 0.45rem 0; border-bottom: 1px solid #f1f5f9; text-align: right; font-weight: 700; color: var(--primary-navy);">€{{ number_format($row['reimbursable'], 2) }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td style="padding: 0.55rem 0; font-weight: 700; color: var(--primary-navy);">Total reimbursable to the director</td>
                        <td style="padding: 0.55rem 0; text-align: right;">€{{ number_format($gross, 2) }}</td>
                        <td style="padding: 0.55rem 0; text-align: right; font-weight: 700; color: var(--primary-navy); border-bottom: 1px dotted var(--primary-navy);">€{{ number_format($total, 2) }}</td>
                    </tr>
                </tbody>
            </table>
            <p style="margin: 0.75rem 0 0; font-size: 0.8rem; color: var(--text-muted); line-height: 1.45;">
                VAT treatment on the sheet: 0% (no VAT reclaim). The suggested journal is debit utilities €{{ number_format($total, 2) }}, credit the bank or the director loan €{{ number_format($total, 2) }}.
                Saving posts each bill below as an office cost the director paid, then one director refund for the total.
                Bank reference: {{ $reference }}.
            </p>
        </div>

        <div style="background: white; border: 1px solid var(--border-light); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); padding: 1rem 1.1rem; margin-bottom: 1rem; overflow-x: auto;">
            <div style="font-size: 0.75rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 0.6rem;">Bills on the sheet</div>
            <table style="width: 100%; border-collapse: collapse; font-size: 0.82rem; min-width: 36rem;">
                <thead>
                    <tr>
                        <th style="text-align: left; padding: 0.35rem 0.4rem 0.35rem 0; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Date</th>
                        <th style="text-align: left; padding: 0.35rem 0.4rem; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Description</th>
                        <th style="text-align: left; padding: 0.35rem 0.4rem; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Invoice</th>
                        <th style="text-align: right; padding: 0.35rem 0.4rem; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Gross</th>
                        <th style="text-align: right; padding: 0.35rem 0 0.35rem 0.4rem; border-bottom: 1px solid var(--border-light); color: var(--text-muted); font-weight: 600;">Reimbursable</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($lines as $line)
                        <tr>
                            <td style="padding: 0.45rem 0.4rem 0.45rem 0; border-bottom: 1px solid #f1f5f9; white-space: nowrap;">{{ \Illuminate\Support\Carbon::parse($line['expense_date'])->format('d M Y') }}</td>
                            <td style="padding: 0.45rem 0.4rem; border-bottom: 1px solid #f1f5f9;">
                                {{ $line['description'] }}
                                @if($line['note'])
                                    <div style="color: var(--text-muted); font-size: 0.75rem;">{{ $line['note'] }}</div>
                                @endif
                            </td>
                            <td style="padding: 0.45rem 0.4rem; border-bottom: 1px solid #f1f5f9; white-space: nowrap;">{{ $line['invoice_number'] }}</td>
                            <td style="padding: 0.45rem 0.4rem; border-bottom: 1px solid #f1f5f9; text-align: right;">€{{ number_format($line['gross'], 2) }}</td>
                            <td style="padding: 0.45rem 0 0.45rem 0.4rem; border-bottom: 1px solid #f1f5f9; text-align: right; font-weight: 700; color: var(--primary-navy);">€{{ number_format($line['reimbursable'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <form method="POST" action="/company/expenses/office-reimbursement" enctype="multipart/form-data" style="background: white; border: 1px solid var(--border-light); border-radius: var(--radius-lg); box-shadow: var(--shadow-sm); padding: 1rem 1.1rem;">
            @csrf
            <div style="margin-bottom: 1rem;">
                <label for="reimbursementDate" style="display: block; font-weight: 600; margin-bottom: 0.4rem; font-size: 0.9rem;">Date the company pays the director</label>
                <input id="reimbursementDate" type="date" name="paid_on" value="{{ old('paid_on', date('Y-m-d')) }}" max="{{ $dateMax }}" required style="padding: 0.65rem 0.75rem; border: 1px solid var(--border-light); border-radius: var(--radius-md);">
                <p style="margin: 0.4rem 0 0; font-size: 0.78rem; color: var(--text-muted); line-height: 1.4;">Not after today, and not before the last bill (2 November 2026). A closed year or locked books refuses the save.</p>
            </div>
            <div style="margin-bottom: 1rem;">
                <label for="reimbursementPdf" style="display: block; font-weight: 600; margin-bottom: 0.4rem; font-size: 0.9rem;">Reimbursement PDF <span style="font-weight: 500; color: var(--text-muted);">(optional)</span></label>
                <input id="reimbursementPdf" type="file" name="receipt" accept=".pdf,application/pdf" style="width: 100%; padding: 0.4rem 0;">
                <p style="margin: 0.35rem 0 0; font-size: 0.78rem; color: var(--text-muted); line-height: 1.4;">Attach the August–November 2026 office reimbursement sheet if you have it. The same file is kept on each bill. The expense can be saved without one.</p>
            </div>
            <button type="submit" style="background: var(--primary-cerulean); color: white; border: none; padding: 0.7rem 1.15rem; border-radius: var(--radius-md); font-weight: 700; cursor: pointer;">Post reimbursement</button>
        </form>
    </div>
@endsection
