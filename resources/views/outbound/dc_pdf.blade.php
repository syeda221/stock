<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans; font-size: 12px }
        table { width: 100%; border-collapse: collapse }
        th, td { border: 1px solid #000; padding: 6px }
        th { background: #eee }
        .text-end { text-align: right }
        .text-center { text-align: center }
    </style>
</head>
<body>

@if(file_exists(public_path('logo.png')))
<div style="text-align:center; margin-bottom: 8px;">
    <img src="{{ 'data:image/png;base64,' . base64_encode(file_get_contents(public_path('logo.png'))) }}" alt="SPC Logo" style="max-height: 70px;">
</div>
@endif

<h3 style="text-align:center">DISPATCH CHALLAN</h3>

<p>
<strong>DC No:</strong> {{ $stockOut->dispatched_invoice_no }} <br>
<strong>Date:</strong> {{ $stockOut->created_at->format('d.m.Y') }} <br>
<strong>From:</strong> {{ $stockOut->warehouse->name }} <br>
<strong>To:</strong>
{{ $stockOut->customer->name ?? $stockOut->toWarehouse->name ?? '-' }}
</p>

<table>
    <thead>
        <tr>
            <th>#</th>
            <th>Product</th>
            <th>Batch</th>
            <th>Pack</th>
            <th>Units</th>
            <th>Qty</th>
        </tr>
    </thead>
    <tbody>
        @php
            $groupedDcItems = $stockOut->items->groupBy(function ($item) {
                return implode('|', [
                    $item->product_id ?? optional($item->product)->item_code ?? '-',
                    trim((string) ($item->sap_batch ?? '-')),
                    trim((string) ($item->vendor_batch ?? '-')),
                    (string) ($item->pack_size_snapshot ?? ''),
                ]);
            })->map(function ($group) {
                $first = $group->first();
                return (object) [
                    'item_code' => optional($first->product)->item_code ?? '-',
                    'name' => optional($first->product)->name ?? '-',
                    'sap_batch' => $first->sap_batch ?? '-',
                    'pack_size_snapshot' => $first->pack_size_snapshot,
                    'units_dispatch' => $group->sum('units_dispatch'),
                    'dispatch_quantity' => $group->sum('dispatch_quantity'),
                ];
            })->values();
        @endphp
        @foreach($groupedDcItems as $i => $item)
        <tr>
            <td class="text-center">{{ $i+1 }}</td>
            <td>{{ $item->item_code }} - {{ $item->name }}</td>
            <td>{{ $item->sap_batch }}</td>
            <td class="text-end">{{ $item->pack_size_snapshot }}</td>
            <td class="text-end">{{ $item->units_dispatch }}</td>
            <td class="text-end">{{ $item->dispatch_quantity }}</td>
        </tr>
        @endforeach
    </tbody>
</table>

<p style="margin-top:40px">
<strong>Vehicle:</strong> {{ $stockOut->vehicle_no }} <br>
<strong>Driver:</strong> {{ $stockOut->driver_name }} <br>
<strong>Remarks:</strong> {{ $stockOut->remarks }}
</p>

</body>
</html>
