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

    .dispatch-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 20px;
        border-bottom: 2px solid #333;
        padding-bottom: 15px;
    }

    .company-info {
        font-size: 14px;
    }

    .document-title {
        text-align: right;
    }
</style>

@section('content')
<div class="card shadow-sm print-area">
    <div class="card-header d-flex justify-content-between align-items-center no-print">
        <strong>Dispatch Details</strong>
        <button onclick="window.print()" class="btn btn-sm btn-secondary"><i class="bi bi-printer me-1"></i>Print</button>
    </div>

    <div class="card-body p-4">
        {{-- HEADER --}}
        <table class="table table-borderless mb-4">
            <tr>
                <td width="60%">
                    <img src="{{ file_exists(public_path('logo.png')) ? 'data:image/png;base64,' . base64_encode(file_get_contents(public_path('logo.png'))) : asset('logo.png') }}" alt="Company Logo" style="max-height: 150px;" class="mb-2"><br>
                    <h5 class="mb-1 fw-bold" style="color: #333;">SPC WARE HOUSE</h5>
                    <p class="mb-0" style="font-size: 14px; color: #555;">
                        KACHA SADIQ ABAD ROAD NEAR ZOO RYK<br>
                        CELL # 03008636277
                    </p>
                </td>
                <td width="40%" class="text-end align-bottom">
                    <h2 class="mb-1 fw-bold text-uppercase" style="color: #444;">Dispatch Details</h2>
                    <div>Date: {{ $stockOut->created_at->format('d.m.Y h:i A') }}</div>
                </td>
            </tr>
        </table>

        {{-- SUMMARY DETAILS --}}
        <div class="row mb-4">
            <div class="col-6">
                <table class="table table-sm table-borderless">
                    <tr>
                        <th style="width: 150px;">Dispatch To:</th>
                        <td>{{ optional($stockOut->customer)->name ?? optional($stockOut->toWarehouse)->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Vehicle #:</th>
                        <td>{{ $stockOut->vehicle_no ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Vehicle In Time:</th>
                        <td>{{ optional($stockOut->vehicle_in_time)->format('d.m.Y h:i A') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Vehicle Out Time:</th>
                        <td>{{ optional($stockOut->vehicle_out_time)->format('d.m.Y h:i A') ?? '-' }}</td>
                    </tr>
                </table>
            </div>
            <div class="col-6">
                <table class="table table-sm table-borderless text-end">
                    <tr>
                        <th>Date:</th>
                        <td>{{ $stockOut->created_at->format('d.m.Y h:i A') }}</td>
                    </tr>
                    <tr>
                        <th>Prepared By:</th>
                        <td><strong>{{ $stockOut->user->name ?? 'System' }}</strong></td>
                    </tr>
                    <tr>
                        <th>Dispatched Invoice #:</th>
                        <td>{{ $stockOut->dispatched_invoice_no ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Seal #:</th>
                        <td>{{ $stockOut->seal_no ?? '-' }}</td>
                    </tr>
                    <tr>
                        <th>Gatepass #:</th>
                        <td>{{ $stockOut->gatepass_no ?? '-' }}</td>
                    </tr>
                    @php
                        $stoNumbers = collect([$stockOut->sto_no])
                            ->merge($stockOut->items->map(fn($it) => $it->sto_no ?? optional($it->sourceStockInItem)->sto_no))
                            ->filter(fn($v) => $v !== null && trim((string)$v) !== '' && $v !== '-')
                            ->unique()
                            ->values();
                        $stoDisplay = $stoNumbers->isNotEmpty() ? $stoNumbers->implode(', ') : '-';
                    @endphp
                    <tr>
                        <th>STO #:</th>
                        <td>{{ $stoDisplay }}</td>
                    </tr>
                </table>
            </div>
        </div>

        {{-- ITEMS --}}
        <table class="table table-bordered table-sm" style="font-size: 11px;">
            <thead class="table-light text-center align-middle">
                <tr>
                    <th>Item Code</th>
                    <th>Description</th>
                    <th>Vendor Batch</th>
                    <th>SAP Batch</th>
                    <th>PO #</th>
                    <th>IBD #</th>
                    <th>STO #</th>
                    <th>Packing</th>
                    <th>Pack Size</th>
                    <th>UOM</th>
                    <th>Units Dispatched</th>
                    <th>Dispatch Qty</th>
                    <th>MFG Date</th>
                    <th>Expiry Date</th>
                </tr>
            </thead>
            <tbody>
                @php 
                    $totalUnits = 0;
                    $totalQty = 0; 
                    $totalPallets = 0;

                    $groupedItems = $stockOut->items->groupBy(function ($item) use ($stockOut) {
                        $po = $item->po_resolved ?? $item->po_no ?? optional($item->sourceStockInItem)->po_no ?? '-';
                        $ibd = $item->ibd_no ?? optional($item->sourceStockInItem)->ibd_no ?? '-';
                        $sto = $item->sto_no ?? optional($item->sourceStockInItem)->sto_no ?? $stockOut->sto_no ?? '-';
                        $mfg = optional($item->mfg_date)->format('Y-m-d') ?? '-';
                        $exp = optional($item->expiry_date)->format('Y-m-d') ?? '-';
                        $uom = $item->uom_resolved ?? optional(optional($item->product)->uom)->name ?? '-';
                        $packing = optional(optional($item->product)->packingType)->name ?? '-';

                        return implode('|', [
                            $item->product_id ?? optional($item->product)->item_code ?? '-',
                            trim((string) ($item->vendor_batch ?? '-')),
                            trim((string) ($item->sap_batch ?? '-')),
                            trim((string) $po),
                            trim((string) $ibd),
                            trim((string) $sto),
                            $packing,
                            (string) ($item->pack_size_snapshot ?? ''),
                            $uom,
                            $mfg,
                            $exp,
                        ]);
                    })->map(function ($group) use ($stockOut) {
                        $first = $group->first();
                        return (object) [
                            'item_code' => optional($first->product)->item_code ?? '-',
                            'description' => optional($first->product)->name ?? '-',
                            'vendor_batch' => $first->vendor_batch ?? '-',
                            'sap_batch' => $first->sap_batch ?? '-',
                            'po' => $first->po_resolved ?? $first->po_no ?? optional($first->sourceStockInItem)->po_no ?? '-',
                            'ibd' => $first->ibd_no ?? optional($first->sourceStockInItem)->ibd_no ?? '-',
                            'sto' => $first->sto_no ?? optional($first->sourceStockInItem)->sto_no ?? $stockOut->sto_no ?? '-',
                            'packing' => optional(optional($first->product)->packingType)->name ?? '-',
                            'pack_size' => $first->pack_size_snapshot,
                            'uom' => $first->uom_resolved ?? optional(optional($first->product)->uom)->name ?? '-',
                            'units_dispatch' => $group->sum('units_dispatch'),
                            'dispatch_quantity' => $group->sum('dispatch_quantity'),
                            'pallets_returned' => $group->sum(fn($it) => (int) ($it->pallets_returned ?? 0)),
                            'mfg_date' => optional($first->mfg_date)->format('d.m.Y') ?? '-',
                            'expiry_date' => optional($first->expiry_date)->format('d.m.Y') ?? '-',
                        ];
                    })->values();
                @endphp
                @foreach($groupedItems as $item)
                    @php 
                        $totalUnits += $item->units_dispatch;
                        $totalQty += $item->dispatch_quantity; 
                        $totalPallets += $item->pallets_returned;
                    @endphp
                    <tr>
                        <td>{{ $item->item_code }}</td>
                        <td>{{ $item->description }}</td>
                        <td>{{ $item->vendor_batch }}</td>
                        <td>{{ $item->sap_batch }}</td>
                        <td>{{ $item->po }}</td>
                        <td>{{ $item->ibd }}</td>
                        <td>{{ $item->sto }}</td>
                        <td class="text-center">{{ $item->packing }}</td>
                        <td class="text-end">{{ $item->pack_size }}</td>
                        <td class="text-center">{{ $item->uom }}</td>
                        <td class="text-end">{{ $item->units_dispatch }}</td>
                        <td class="text-end fw-bold">{{ number_format((float) $item->dispatch_quantity, 3, '.', '') }}</td>
                        <td>{{ $item->mfg_date }}</td>
                        <td>{{ $item->expiry_date }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="fw-bold table-light">
                    <td colspan="10" class="text-end">TOTAL:</td>
                    <td class="text-end">{{ $totalUnits }}</td>
                    <td class="text-end">{{ number_format($totalQty, 2) }}</td>
                    <td colspan="2" class="text-end">Total Pallets: {{ $totalPallets }}</td>
                </tr>
            </tfoot>
        </table>

        {{-- SIGNATURES --}}
        <div class="row mt-5 pt-4">
            <div class="col-4 text-center">
                ______________________________<br>
                <b>DISPATCHER NAME & SIG:</b>
            </div>
            <div class="col-4 text-center">
                ______________________________<br>
                <b>Driver Signature</b>
            </div>
            <div class="col-4 text-center">
                ______________________________<br>
                <b>Receiver Signature</b>
            </div>
        </div>

    </div>
</div>

<style>
@media print {
    header, nav, .top-header, .sidebar, #sidebar, #sidebarBackdrop,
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

    table { font-size: 10px !important; }

    @page {
        margin: 0.4cm 0.6cm 0.6cm 0.6cm;
        size: A4 landscape;
    }
}
</style>
@endsection
