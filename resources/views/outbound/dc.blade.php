@extends('layouts.app')

@section('content')
<div class="card shadow-sm print-container">
    <div class="card-header d-flex justify-content-between">
        <strong>Gate Pass Outbound</strong>
        <button onclick="window.print()" class="btn btn-sm btn-secondary">Print</button>
    </div>

    <div class="card-body">

        <!-- Header: Logo and Company Info -->
        <div class="row mb-4 align-items-center">
            <div class="col-sm-6">
                <img src="{{ file_exists(public_path('logo.png')) ? 'data:image/png;base64,' . base64_encode(file_get_contents(public_path('logo.png'))) : asset('logo.png') }}" alt="Company Logo" style="max-height: 80px;">
            </div>
            <div class="col-sm-6 text-end">
                <h5 class="mb-1 fw-bold" style="color: #333;">SPC WARE HOUSE</h5>
                <p class="mb-0" style="font-size: 14px; color: #555;">
                    KACHA SADIQ ABAD ROAD NEAR ZOO RYK<br>
                    <strong>Cell #:</strong> 03008636277
                </p>
            </div>
        </div>

        <h4 class="text-center fw-bold text-uppercase mb-3" style="font-size: 20px; letter-spacing: 0.5px;">Gate Pass Outbound</h4>

        <hr class="mb-4" style="border-top: 2px solid #eee;">

        <!-- DC Details -->
        <div class="row mb-4">
            <div class="col-sm-6">
                <table class="table table-sm table-borderless mb-0" style="font-size: 14px;">
                    <tr>
                        <td style="width: 140px; font-weight: 600; color: #555;">Date & Time:</td>
                        <td>{{ $stockOut->created_at->format('d-m-Y h:i A') }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Prepared By:</td>
                        <td><strong>{{ $stockOut->user->name ?? 'System' }}</strong></td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Outbound Invoice #:</td>
                        <td><span class="badge bg-light text-dark border">{{ $stockOut->dispatched_invoice_no ?? '-' }}</span></td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Source Type:</td>
                        <td>{{ strtoupper($stockOut->source_type ?? '-') }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Dispatch To:</td>
                        <td>{{ optional($stockOut->customer)->name ?? optional($stockOut->toWarehouse)->name ?? '-' }}</td>
                    </tr>

                    <tr>
                        <td style="font-weight: 600; color: #555;">Vendor:</td>
                        <td>{{ optional($stockOut->vendor)->name ?? '-' }}</td>
                    </tr>
                </table>
            </div>
            <div class="col-sm-6">
                <table class="table table-sm table-borderless mb-0" style="font-size: 14px;">
                    <tr>
                        <td style="width: 140px; font-weight: 600; color: #555;">Transporter:</td>
                        <td>{{ optional($stockOut->transporter)->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Vehicle #:</td>
                        <td>{{ $stockOut->vehicle_no ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Vehicle Size:</td>
                        <td>{{ $stockOut->vehicle_size ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Driver Name:</td>
                        <td>{{ $stockOut->driver_name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Driver Mobile:</td>
                        <td>{{ $stockOut->driver_mobile ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Seal #:</td>
                        <td>{{ $stockOut->seal_no ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td style="font-weight: 600; color: #555;">Gate Pass No.:</td>
                        <td>{{ $stockOut->gatepass_no ?? '-' }}</td>
                    </tr>
                </table>
            </div>
        </div>

        <table class="table table-bordered table-sm align-middle">
            <thead class="table-light">
                <tr>
                    <th style="width: 5%; text-align: center;">#</th>
                    <th style="width: 14%; text-align: left;">Item Code</th>
                    <th style="width: 31%; text-align: left;">Description</th>
                    <th style="width: 14%; text-align: left;">Vendor Batch</th>
                    <th style="width: 12%; text-align: left;">PO #</th>
                    <th style="width: 12%; text-align: left;">Unit Dispatch</th>
                    <th style="width: 12%; text-align: right;">Total Qty</th>
                </tr>
            </thead>
            <tbody>
                @php 
                    $totalUnits = 0;
                    $totalQty = 0;
                    $groupedItems = $stockOut->items->groupBy('product_id')->map(function ($group) use ($stockOut) {
                        $first = $group->first();
                        $vendorBatches = $group->map(fn($it) => $it->vendor_batch ?? $it->sap_batch)
                            ->filter(fn($v) => $v !== null && trim((string) $v) !== '' && $v !== '-')
                            ->unique()
                            ->values();
                        $poNumbers = $group->map(fn($it) => $it->po_resolved ?? $stockOut->po_no)
                            ->filter(fn($v) => $v !== null && trim((string) $v) !== '' && $v !== '-')
                            ->unique()
                            ->values();
                        return (object) [
                            'item_code'         => optional($first->product)->item_code ?? '-',
                            'description'       => optional($first->product)->name ?? '-',
                            'vendor_batch'      => $vendorBatches->isNotEmpty() ? $vendorBatches->implode(', ') : '-',
                            'po_no'             => $poNumbers->isNotEmpty() ? $poNumbers->implode(', ') : '-',
                            'units_dispatch'    => $group->sum('units_dispatch'),
                            'dispatch_quantity' => $group->sum('dispatch_quantity'),
                        ];
                    })->values();
                @endphp
                @foreach($groupedItems as $i => $item)
                @php 
                    $totalUnits += (float) ($item->units_dispatch ?? 0);
                    $totalQty += (float) ($item->dispatch_quantity ?? 0);
                @endphp
                <tr>
                    <td style="text-align: center;">{{ $i+1 }}</td>
                    <td style="text-align: left;">{{ $item->item_code }}</td>
                    <td style="text-align: left;">{{ $item->description }}</td>
                    <td style="text-align: left;">{{ $item->vendor_batch }}</td>
                    <td style="text-align: left;">{{ $item->po_no }}</td>
                    <td style="text-align: left;">{{ $item->units_dispatch }}</td>
                    <td style="text-align: right;">{{ number_format($item->dispatch_quantity, 3) }}</td>
                </tr>
                @endforeach
                <tr class="fw-bold">
                    <td colspan="5" style="text-align: right;">TOTAL</td>
                    <td style="text-align: left;">{{ $totalUnits }}</td>
                    <td style="text-align: right;">{{ number_format($totalQty, 3) }}</td>
                </tr>
            </tbody>
        </table>

        <div class="row mt-5">
            <div class="col-4">
                <b>DRIVER NAME, CNIC # & SIG:</b><br><br>
                ______________________________
            </div>
            <div class="col-4 text-center">
                <b>SECURITY GUARD SIG:</b><br><br>
                ______________________________
            </div>
            <div class="col-4 text-end">
                <b>DISPATCHER NAME & SIG:</b><br><br>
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

    @page { margin: 0.8cm; }
}
.print-container {
    width: 100%;
    margin: 0 auto;
}
.table td, .table th {
    vertical-align: middle;
}
</style>
@endsection
