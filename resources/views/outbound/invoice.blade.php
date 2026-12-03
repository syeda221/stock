@extends('layouts.app')

<style>
    .signature-table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 40px;
}

.signature-table td {
    border: 1px solid #000;
    text-align: center;
    padding: 20px 10px;
    height: 110px;
    vertical-align: bottom;
    font-size: 13px;
}

.signature-title {
    font-weight: bold;
    margin-bottom: 30px;
    display: block;
}
</style>
@section('content')
<div class="card shadow-sm print-area">

    {{-- HEADER --}}
    <div class="card-header d-flex justify-content-between align-items-center no-print">
        <strong>Pick List</strong>
        <button onclick="window.print()" class="btn btn-sm btn-secondary">Print</button>
    </div>

    <div class="card-body">

        {{-- COMPANY --}}
        <table class="table table-borderless mb-2">
            <tr>
                <td width="60%">
                    <img src="{{ file_exists(public_path('logo.png')) ? 'data:image/png;base64,' . base64_encode(file_get_contents(public_path('logo.png'))) : asset('logo.png') }}" alt="Company Logo" style="max-height: 150px;" class="mb-2"><br>
                    <h5 class="mb-1 fw-bold" style="color: #333;">SPC WARE HOUSE</h5>
                    <p class="mb-0" style="font-size: 14px; color: #555;">
                        KACHA SADIQ ABAD ROAD NEAR ZOO RYK
                    </p>
                    <!-- Dispatch Location: {{ $stockOut->warehouse->name }} -->
                </td>
                <td width="40%" class="text-end">
                    <div class="picklist-title" style="font-size: 24px; font-weight: 700; line-height: 1.2;">Pick List</div>
                    <div class="picklist-date" style="font-size: 14px; font-weight: 600; margin-top: 4px;">Date: {{ $stockOut->created_at->format('d.m.Y h:i A') }}</div>
                </td>
            </tr>
        </table>

        {{-- HEADER DETAILS --}}
        <table class="table table-bordered table-sm mb-3">
            <tr>
                <th>Date</th>
                <td>{{ $stockOut->created_at->format('d.m.Y h:i A') }}</td>

                <th>Dispatched Invoice #</th>
                <td>{{ $stockOut->dispatched_invoice_no ?? '-' }}</td>
            </tr>

            <tr>
                <th>Dispatch To</th>
                <td>{{ optional($stockOut->customer)->name ?? optional($stockOut->toWarehouse)->name ?? '-' }}</td>

                <th>Vehicle #</th>
                <td>{{ $stockOut->vehicle_no ?? '-' }}</td>
            </tr>

            <tr>
                <th>Seal #</th>
                <td>{{ $stockOut->seal_no ?? '-' }}</td>

                <th>Remarks</th>
                <td>{{ $stockOut->remarks ?? '-' }}</td>
            </tr>
        </table>

        {{-- ITEMS --}}
        <table class="table table-bordered table-sm">
            <thead class="table-light text-center">
                <tr>
                    <th>Item Code</th>
                    <th>Description</th>
                    <th>Vendor Batch</th>
                    <th>PO #</th>
                    <th>Packing</th>
                    <th>Pack Size</th>
                    <th>UOM</th>
                    <th>Location</th>
                    <th>Units Dispatched</th>
                    <th>Dispatch Qty</th>
                    <th>MFG Date</th>
                    <th>Expiry Date</th>
                </tr>
            </thead>
            <tbody>
                @php 
                    $totalQty = 0; 
                    $totalUnits = 0;
                    $totalPallets = 0;
                @endphp
                @foreach($stockOut->items as $item)
                    @php 
                        $totalQty += $item->dispatch_quantity; 
                        $totalUnits += $item->units_dispatch;
                        $totalPallets += (int) ($item->pallets_returned ?? 0);
                    @endphp
                    <tr>
                        <td>{{ optional($item->product)->item_code ?? '-' }}</td>
                        <td>{{ optional($item->product)->name ?? '-' }}</td>
                        <td>{{ $item->vendor_batch ?? $item->sap_batch ?? '-' }}</td>
                        <td>{{ $item->po_resolved ?? '-' }}</td>
                        <td class="text-center">{{ optional(optional($item->product)->packingType)->name ?? '-' }}</td>
                        <td class="text-end">{{ $item->pack_size_snapshot }}</td>
                        <td class="text-center">{{ $item->uom_resolved ?? '-' }}</td>
                        <td class="text-center">
                            @php
                                $whFull = optional(optional($item->sourceStockInItem)->warehouse)->name ?? optional($stockOut->warehouse)->name ?? 'WH';
                                $whShort = preg_replace('/^warehouse\s*/i', 'WH', $whFull);
                            @endphp
                            <strong>{{ $whShort }}</strong>
                            {{ $item->specific_pallet }}
                        </td>
                        <td class="text-end">{{ $item->units_dispatch }}</td>
                        <td class="text-end fw-bold">{{ $item->dispatch_quantity }}</td>
                        <td>{{ optional($item->mfg_date)->format('d.m.Y') ?? '-' }}</td>
                        <td>{{ optional($item->expiry_date)->format('d.m.Y') ?? '-' }}</td>
                    </tr>
                @endforeach

                <tr class="fw-bold">
                    <td colspan="8" class="text-end">TOTAL</td>
                    <td class="text-end">{{ $totalUnits }}</td>
                    <td class="text-end">{{ number_format($totalQty, 3) }}</td>
                    <td colspan="2" class="text-center">Total Pallets: {{ $totalPallets }}</td>
                </tr>
            </tbody>
        </table>

        {{-- SIGNATURES --}}
        <div class="row mt-5">
            <div class="col-6">
                <b>PICKER NAME & SIG:</b><br><br>
                ______________________________
            </div>
            <div class="col-6 text-end">
                <b>PICKING CREATOR NAME & SIG:</b><br><br>
                ______________________________
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    header, nav, .top-header, #notificationBar, #sidebar, .sidebar, #sidebarBackdrop,
    .sidebar-backdrop, .no-print, .btn, .breadcrumb, .alert-banner,
    .alert, .dropdown, button, .card-header {
        display: none !important;
        visibility: hidden !important;
        height: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
        border: none !important;
    }

    body, html {
        background: #ffffff !important;
        color: #000000 !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }

    .main-area, .layout-wrapper {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }

    .card {
        border: none !important;
        box-shadow: none !important;
        margin: 0 !important;
    }

    .card-body {
        padding: 0 !important;
    }

    table { font-size: 11px !important; }

    .picklist-title {
        font-size: 24px !important;
        font-weight: 700 !important;
    }

    .picklist-date {
        font-size: 13px !important;
        font-weight: 600 !important;
    }

    @page {
        margin: 0.4cm 0.6cm 0.6cm 0.6cm;
        size: auto;
    }
}
</style>
@endsection
