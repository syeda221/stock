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
        <strong>Put Away</strong>
        <div class="d-flex gap-2">
        <button onclick="window.print()" class="btn btn-sm btn-secondary">Print</button>

        </div>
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
                </td>
                <td width="40%" class="text-end">
                    <div class="putaway-title" style="font-size: 24px; font-weight: 700; line-height: 1.2;">Put Away</div>
                    <div class="putaway-date" style="font-size: 14px; font-weight: 600; margin-top: 4px;">Date: {{ optional($stockIn->created_at)->format('d.m.Y h:i A') ?? '-' }}</div>
                </td>
            </tr>
        </table>

        {{-- HEADER DETAILS --}}
        <table class="table table-bordered table-sm mb-3 header-details">
            <tr>
                <th>Inbound Invoice No</th>
                <td>{{ $stockIn->inbound_invoice_no ?? '-' }}</td>
                <th>Gatepass</th>
                <td>{{ $stockIn->gatepass_no ?? '-' }}</td>
            </tr>
            <tr>
                <th>Vehicle In Date & Time</th>
                <td>{{ $stockIn->vehicle_in_time ? \Illuminate\Support\Carbon::parse($stockIn->vehicle_in_time)->format('d.m.Y h:i A') : '-' }}</td>
                <th>Delivery No</th>
                <td>{{ $stockIn->delivery_no ?? '-' }}</td>
            </tr>
            <tr>
                <th>Vehicle Out Date & Time</th>
                <td>{{ $stockIn->vehicle_out_time ? \Illuminate\Support\Carbon::parse($stockIn->vehicle_out_time)->format('d.m.Y h:i A') : '-' }}</td>
                <th>Remarks</th>
                <td>{{ $stockIn->remarks ?? '-' }}</td>
            </tr>
            <tr>
                <th>Vehicle #</th>
                <td>{{ $stockIn->vehicle_no ?? '-' }}</td>
                <th>Seal #</th>
                <td>{{ $stockIn->seal_no ?? '-' }}</td>
            </tr>
        </table>

        {{-- ITEMS --}}
        <table class="table table-bordered table-sm">
            <thead class="table-light text-center">
                <tr>
                    <th>Item Code</th>
                    <th>Description</th>
                    <th>Group</th>
                    <th>Vendor Batch</th>
                    <th>Delivery No</th>
                    <th>Shipment</th>
                    <th>PO #</th>
                    <th>IBD</th>
                    <th>MFG / EXP</th>
                    <th>Packing</th>
                    <th>Pack Size</th>
                    <th>Location</th>
                    <th>Received Qty</th>
                    <th>Total Qty</th>
                    <th>QC</th>
                    <th>UOM</th>
                </tr>
            </thead>
            <tbody>
                @php 
                    $totalQty = 0; 
                    $totalReceived = 0;
                    $totalPallets = 0;
                @endphp
                @foreach($stockIn->items as $item)
                    @foreach($item->getOriginalPallets() as $pIdx => $palletData)
                        @php 
                            $totalQty += (float) ($palletData['qty'] ?? 0); 
                            $totalReceived += (float) ($palletData['units'] ?? 0);
                            $totalPallets++;
                        @endphp
                        <tr>
                            <td>{{ $item->product->item_code ?? '-' }}</td>
                            <td>{{ $item->product->name ?? '-' }}</td>
                            <td>{{ optional($item->product->group)->name ?? '-' }}</td>
                            <td>{{ $item->vendor_batch ?? '-' }}</td>
                            <td>{{ $stockIn->delivery_no ?? '-' }}</td>
                            <td>{{ $stockIn->shipment_no ?? '-' }}</td>
                            <td>{{ $item->po_no ?? $stockIn->po_no ?? '-' }}</td>
                            <td>{{ $item->ibd_no ?? $stockIn->ibd_no ?? '-' }}</td>
                            <td>{{ optional($item->mfg_date)->format('d.m.Y') }} / {{ optional($item->expiry_date)->format('d.m.Y') }}</td>
                            <td class="text-end">{{ optional($item->product->packingType)->name ?? '-' }}</td>
                            <td class="text-end">{{ $item->pack_size_snapshot }}</td>
                            <td class="text-center">
                                @php
                                    $whFull = $item->warehouse->name ?? ($stockIn->warehouse->name ?? 'WH');
                                    $whShort = preg_replace('/^warehouse\s*/i', 'WH', $whFull);
                                @endphp
                                <strong>{{ $whShort }}</strong>
                                {{ $item->getPalletName($pIdx) }}
                            </td>
                            <td class="text-end">{{ $palletData['units'] ?? 0 }}</td>
                            <td class="text-end fw-bold">{{ $palletData['qty'] ?? 0 }}</td>
                            <td class="text-center">{{ strtoupper($item->quality_clearance ?? 'PENDING') }}</td>
                            <td class="text-center">{{ $item->product->uom->name ?? '-' }}</td>
                        </tr>
                    @endforeach
                @endforeach

                <tr class="fw-bold">
                    <td colspan="11" class="text-end">TOTAL</td>
                    <td class="text-center">{{ $totalPallets }} {{ $totalPallets === 1 ? 'Pallet' : 'Pallets' }}</td>
                    <td class="text-end">{{ $totalReceived }}</td>
                    <td class="text-end">{{ $totalQty }}</td>
                    <td colspan="2"></td>
                </tr>
            </tbody>
        </table>

        {{-- SIGNATURES --}}
        <div class="row mt-5">
            <div class="col-6">
                <b>RECEIVER NAME & SIG:</b><br><br>
                ______________________________
            </div>
            <div class="col-6 text-end">
                <b>SYSTEM RECEIVER NAME & SIG:</b><br><br>
                ______________________________
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    header, nav, .top-header, #notificationBar, #sidebar, .sidebar, #sidebarBackdrop,
    .sidebar-backdrop, .no-print, .print-hidden, .btn, .breadcrumb, .alert-banner,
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

    .putaway-title {
        font-size: 24px !important;
        font-weight: 700 !important;
    }

    .putaway-date {
        font-size: 13px !important;
        font-weight: 600 !important;
    }

    @page {
        margin: 0.8cm 0.8cm 1.3cm 0.8cm;
        size: auto;
        @bottom-center {
            content: "Page " counter(page) " of " counter(pages);
            font-family: Arial, sans-serif;
            font-size: 11px;
            color: #333;
        }
    }
}
</style>

@if(request('print'))
<script>window.onload = function() { window.print(); }</script>
@endif
@endsection
