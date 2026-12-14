@php
    $banks = $report['bank_accounts'];
    $bankCount = max(1, count($banks));
    $rows = $report['rows'];
    $totals = $report['totals'];
    $totalCols = 1 + (2 + (2 * $bankCount)) + 1 + (1 + $bankCount) + (1 + (2 * $bankCount));
@endphp
<table>
    <thead>
        <tr>
            <th colspan="{{ $totalCols }}">
                Daily Payment Reconciliation — {{ $report['date'] }}
            </th>
        </tr>
        <tr>
            <th colspan="{{ $totalCols }}">
                Department: {{ ucfirst($report['department']) }} | Cashier: {{ $cashierLabel }}
            </th>
        </tr>
        <tr>
            <th rowspan="3">Customer Name</th>
            <th colspan="{{ 2 + (2 * $bankCount) }}">Invoice Payments</th>
            <th rowspan="3">Credit (Credit Sales)</th>
            <th colspan="{{ 1 + $bankCount }}">Refund</th>
            <th colspan="{{ 1 + (2 * $bankCount) }}">Credit Payment</th>
        </tr>
        <tr>
            <th rowspan="2">Cash</th>
            <th colspan="{{ $bankCount }}">POS</th>
            <th rowspan="2">Cheque</th>
            <th colspan="{{ $bankCount }}">Transfer</th>

            <th rowspan="2">Cash</th>
            <th colspan="{{ $bankCount }}">Transfer</th>

            <th rowspan="2">Cash</th>
            <th colspan="{{ $bankCount }}">POS</th>
            <th colspan="{{ $bankCount }}">Transfer</th>
        </tr>
        <tr>
            @forelse($banks as $bank)
                <th>{{ $bank['label'] }}</th>
            @empty
                <th>No Bank</th>
            @endforelse

            @forelse($banks as $bank)
                <th>{{ $bank['label'] }}</th>
            @empty
                <th>No Bank</th>
            @endforelse

            @forelse($banks as $bank)
                <th>{{ $bank['label'] }}</th>
            @empty
                <th>No Bank</th>
            @endforelse

            @forelse($banks as $bank)
                <th>{{ $bank['label'] }}</th>
            @empty
                <th>No Bank</th>
            @endforelse

            @forelse($banks as $bank)
                <th>{{ $bank['label'] }}</th>
            @empty
                <th>No Bank</th>
            @endforelse
        </tr>
    </thead>
    <tbody>
        @foreach($rows as $row)
            <tr>
                <td>{{ $row['customer_name'] }}</td>
                <td>{{ round((float) $row['invoice']['cash'], 2) }}</td>
                @forelse($banks as $bank)
                    <td>{{ round((float) ($row['invoice']['pos'][$bank['key']] ?? 0), 2) }}</td>
                @empty
                    <td>0</td>
                @endforelse
                <td>{{ round((float) $row['invoice']['cheque'], 2) }}</td>
                @forelse($banks as $bank)
                    <td>{{ round((float) ($row['invoice']['transfers'][$bank['key']] ?? 0), 2) }}</td>
                @empty
                    <td>0</td>
                @endforelse

                <td>{{ round((float) $row['credit'], 2) }}</td>

                <td>{{ round((float) $row['refund']['cash'], 2) }}</td>
                @forelse($banks as $bank)
                    <td>{{ round((float) ($row['refund']['transfers'][$bank['key']] ?? 0), 2) }}</td>
                @empty
                    <td>0</td>
                @endforelse

                <td>{{ round((float) $row['credit_payment']['cash'], 2) }}</td>
                @forelse($banks as $bank)
                    <td>{{ round((float) ($row['credit_payment']['pos'][$bank['key']] ?? 0), 2) }}</td>
                @empty
                    <td>0</td>
                @endforelse
                @forelse($banks as $bank)
                    <td>{{ round((float) ($row['credit_payment']['transfers'][$bank['key']] ?? 0), 2) }}</td>
                @empty
                    <td>0</td>
                @endforelse
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td>TOTALS</td>
            <td>{{ round((float) $totals['invoice']['cash'], 2) }}</td>
            @forelse($banks as $bank)
                <td>{{ round((float) ($totals['invoice']['pos'][$bank['key']] ?? 0), 2) }}</td>
            @empty
                <td>0</td>
            @endforelse
            <td>{{ round((float) $totals['invoice']['cheque'], 2) }}</td>
            @forelse($banks as $bank)
                <td>{{ round((float) ($totals['invoice']['transfers'][$bank['key']] ?? 0), 2) }}</td>
            @empty
                <td>0</td>
            @endforelse

            <td>{{ round((float) $totals['credit'], 2) }}</td>

            <td>{{ round((float) $totals['refund']['cash'], 2) }}</td>
            @forelse($banks as $bank)
                <td>{{ round((float) ($totals['refund']['transfers'][$bank['key']] ?? 0), 2) }}</td>
            @empty
                <td>0</td>
            @endforelse

            <td>{{ round((float) $totals['credit_payment']['cash'], 2) }}</td>
            @forelse($banks as $bank)
                <td>{{ round((float) ($totals['credit_payment']['pos'][$bank['key']] ?? 0), 2) }}</td>
            @empty
                <td>0</td>
            @endforelse
            @forelse($banks as $bank)
                <td>{{ round((float) ($totals['credit_payment']['transfers'][$bank['key']] ?? 0), 2) }}</td>
            @empty
                <td>0</td>
            @endforelse
        </tr>
    </tfoot>
</table>
