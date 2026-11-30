@if(!($chequeJoin['ready'] ?? false))
    <p style="margin: 0 0 1rem; font-size: 0.8rem; color: #9a3412;">Cheque numbers are not on this database yet. Run database/manual/cheque_receipt_postgresql.sql on the live database.</p>
@elseif(count($chequeJoin['payments'] ?? []) >= 2)
    <form id="cheque-join-form" method="POST" action="{{ $chequeJoinUrl }}" style="background: #f8fafc; border: 1px solid var(--border-light); border-radius: var(--radius-md); padding: 0.9rem 1rem; margin-bottom: 1rem;">
        @csrf
        <div style="font-weight: 700; color: var(--primary-navy); margin-bottom: 0.35rem;">These were one cheque</div>
        <p style="margin: 0 0 0.75rem; font-size: 0.8rem; color: var(--text-muted); line-height: 1.45; max-width: 40rem;">
            Tick the payments that were a single cheque. The number was not kept, so it stays blank and is marked not retained. The amounts stay as they are.
        </p>
        @foreach($chequeJoin['payments'] as $payment)
            <label style="display: flex; gap: 0.5rem; align-items: center; font-size: 0.85rem; color: var(--primary-navy); margin: 0.3rem 0;">
                <input type="checkbox" name="payment_ids[]" value="{{ $payment['id'] }}" data-amount="{{ number_format($payment['amount'], 2, '.', '') }}" @disabled($payment['locked']) style="width: 1rem; height: 1rem;">
                <span>{{ \Illuminate\Support\Carbon::parse($payment['date'])->format('d M Y') }} · {{ $payment['label'] }} · €{{ number_format($payment['amount'], 2) }}@if($payment['locked']) · locked year @endif</span>
            </label>
        @endforeach
        <div id="cheque-join-total" style="margin: 0.65rem 0; font-size: 0.85rem; color: var(--primary-navy);"></div>
        <button type="submit" style="padding: 0.5rem 0.9rem; background: #059669; color: white; border: none; border-radius: var(--radius-md); font-weight: 600; font-size: 0.85rem; cursor: pointer;">Join as one cheque</button>
    </form>
    <script>
    (function () {
        var form = document.getElementById('cheque-join-form');
        var total = document.getElementById('cheque-join-total');
        if (!form || !total) return;
        function paint() {
            var sum = 0;
            var count = 0;
            var boxes = form.querySelectorAll('input[name="payment_ids[]"]');
            for (var i = 0; i < boxes.length; i++) {
                if (boxes[i].checked && !boxes[i].disabled) {
                    sum += parseFloat(boxes[i].getAttribute('data-amount')) || 0;
                    count += 1;
                }
            }
            sum = Math.round(sum * 100) / 100;
            total.textContent = count === 0
                ? 'Nothing selected. Joining does not change the amounts.'
                : 'Selected €' + sum.toFixed(2) + ' across ' + count + ' payments. Joining does not change this total.';
        }
        form.addEventListener('change', paint);
        paint();
    })();
    </script>
@endif
