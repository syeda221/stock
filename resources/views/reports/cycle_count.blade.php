@extends('layouts.app')

@section('content')

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-1">
                <li class="breadcrumb-item">
                    <a href="{{ route('dashboard') }}" class="text-decoration-none">Dashboard</a>
                </li>
                <li class="breadcrumb-item">Reports</li>
                <li class="breadcrumb-item active" aria-current="page">Cycle Count</li>
            </ol>
        </nav>
        <h5 class="mb-0 fw-bold">Cycle Count Report</h5>
        <small class="text-muted">Picked / dispatched locations with remaining balance (including zero-balance locations)</small>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-secondary" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print
        </button>
        <button type="button" class="btn btn-success" onclick="exportCycleCount()">
            <i class="bi bi-file-earmark-excel me-1"></i>Export to Excel
        </button>
    </div>
</div>

{{-- Summary Cards --}}
<div class="row g-3 mb-4">
    <div class="col-md-3 col-sm-6">
        <div class="card border-0 shadow-sm h-100 bg-primary bg-opacity-10">
            <div class="card-body text-center py-3">
                <i class="bi bi-geo-alt text-primary fs-4"></i>
                <h6 class="text-muted mb-1 small">Picked Locations</h6>
                <h4 class="mb-0 fw-bold text-primary" id="summaryLocations">{{ $summary['total_locations'] }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="card border-0 shadow-sm h-100 bg-info bg-opacity-10">
            <div class="card-body text-center py-3">
                <i class="bi bi-box-seam text-info fs-4"></i>
                <h6 class="text-muted mb-1 small">Items</h6>
                <h4 class="mb-0 fw-bold text-info" id="summaryProducts">{{ $summary['total_products'] }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="card border-0 shadow-sm h-100 bg-success bg-opacity-10">
            <div class="card-body text-center py-3">
                <i class="bi bi-boxes text-success fs-4"></i>
                <h6 class="text-muted mb-1 small">Remaining Units / CTN</h6>
                <h4 class="mb-0 fw-bold text-success" id="summaryRemainingUnits">{{ number_format($summary['total_remaining_units']) }}</h4>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-sm-6">
        <div class="card border-0 shadow-sm h-100 bg-danger bg-opacity-10">
            <div class="card-body text-center py-3">
                <i class="bi bi-0-circle text-danger fs-4"></i>
                <h6 class="text-muted mb-1 small">Zero-Balance Locations</h6>
                <h4 class="mb-0 fw-bold text-danger" id="summaryZeroCount">{{ $summary['zero_locations'] }}</h4>
            </div>
        </div>
    </div>
</div>

{{-- Filter Section --}}
<div class="card border-0 shadow-sm rounded-4 mb-3 no-print">
    <div class="card-body p-3">
        <form id="cycleCountFilterForm" class="mb-0">
            <div class="row g-2">
                <div class="col-md-3">
                    <label class="form-label fw-semibold small">Search</label>
                    <input type="text" name="search" id="filter_search" class="form-control form-control-sm" value="{{ request('search') }}" placeholder="Item code, description, batch, location...">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold small">Warehouse</label>
                    <select name="warehouse_id" id="filter_warehouse" class="form-select form-select-sm filter-field">
                        <option value="">All Warehouses</option>
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" {{ request('warehouse_id') == $warehouse->id ? 'selected' : '' }}>{{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold small">Pick Date From</label>
                    <input type="date" name="date_from" id="filter_date_from" class="form-control form-control-sm filter-field" value="{{ request('date_from') }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold small">Pick Date To</label>
                    <input type="date" name="date_to" id="filter_date_to" class="form-control form-control-sm filter-field" value="{{ request('date_to') }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold small">&nbsp;</label>
                    <div class="d-flex gap-2">
                        <button type="button" id="applyFilters" class="btn btn-sm btn-primary">
                            <i class="bi bi-search"></i> Filter
                        </button>
                        <button type="button" id="resetFilters" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-arrow-counterclockwise"></i> Reset
                        </button>
                    </div>
                </div>
            </div>
            <div class="mt-2">
                <span class="text-muted small">Total: <strong id="totalCount">{{ count($cycleRows) }}</strong> picked location(s)</span>
            </div>
        </form>
    </div>
</div>

{{-- Data Table --}}
<div class="card border-0 shadow-lg rounded-4 overflow-hidden">
    <div class="card-body p-0">
        <div id="filterLoadingOverlay" style="display: none; position: relative;">
            <div class="text-center py-5">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="mt-2 text-muted">Loading cycle count data...</p>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        <th style="width:50px;">#</th>
                        <th>Item Code</th>
                        <th>Description</th>
                        <th>Location</th>
                        <th>Vendor Batch</th>
                        <th class="text-center">MFG Date</th>
                        <th class="text-center">Expiry Date</th>
                        <th class="text-end">Dispatched</th>
                        <th class="text-end bg-success bg-opacity-75">Quantity (Remaining)</th>
                        <th class="text-center">Last Picked</th>
                    </tr>
                </thead>

                <tbody id="cycleTableBody">
                    @forelse($cycleRows as $index => $row)
                        <tr class="{{ $row['remaining_units'] <= 0 ? 'table-light' : '' }}">
                            <td class="text-muted fw-semibold">{{ $index + 1 }}</td>
                            <td>
                                <span class="badge bg-light text-dark border fw-semibold">{{ $row['item_code'] }}</span>
                            </td>
                            <td>
                                <div class="fw-semibold text-dark">{{ $row['description'] }}</div>
                                <small class="text-muted">{{ $row['warehouse_name'] }}</small>
                            </td>
                            <td>
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 fw-semibold">
                                    <i class="bi bi-geo-alt me-1"></i>{{ $row['location'] }}
                                </span>
                            </td>
                            <td>
                                <span class="badge bg-light text-dark border">{{ $row['vendor_batch'] ?: '—' }}</span>
                            </td>
                            <td class="text-center">
                                <small>{{ $row['mfg_date'] ? \Carbon\Carbon::parse($row['mfg_date'])->format('d.m.Y') : '—' }}</small>
                            </td>
                            <td class="text-center">
                                @if($row['expiry_date'])
                                    <span class="badge {{ \Carbon\Carbon::parse($row['expiry_date'])->isPast() ? 'bg-danger' : 'bg-success' }} bg-opacity-10 text-dark">
                                        {{ \Carbon\Carbon::parse($row['expiry_date'])->format('d.m.Y') }}
                                    </span>
                                @else
                                    <small class="text-muted">—</small>
                                @endif
                            </td>
                            <td class="text-end text-warning fw-semibold">
                                {{ number_format($row['dispatched_units']) }}
                                <div class="text-muted" style="font-size:11px;">{{ number_format($row['dispatched_qty'], 2) }}</div>
                            </td>
                            <td class="text-end">
                                @if($row['remaining_units'] <= 0)
                                    <span class="badge bg-danger fs-6 px-2">0</span>
                                    <div class="text-muted" style="font-size:11px;">0.00 (Empty)</div>
                                @else
                                    <span class="fw-bold text-success fs-6">{{ number_format($row['remaining_units']) }}</span>
                                    <div class="text-muted" style="font-size:11px;">{{ number_format($row['remaining_qty'], 2) }}</div>
                                @endif
                            </td>
                            <td class="text-center">
                                <small class="text-muted">{{ $row['last_picked_at'] ? \Carbon\Carbon::parse($row['last_picked_at'])->format('d.m.Y') : '—' }}</small>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="text-center py-5">
                                <div class="text-muted">
                                    <i class="bi bi-clipboard2-check fs-1 d-block mb-2"></i>
                                    No picked locations found for cycle count
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>

                @if(count($cycleRows) > 0)
                <tfoot class="table-light">
                    <tr class="fw-bold">
                        <td colspan="7" class="text-end">Totals:</td>
                        <td class="text-end text-warning" id="footerDispatched">{{ number_format($summary['total_dispatched_units']) }}</td>
                        <td class="text-end text-success" id="footerRemaining">{{ number_format($summary['total_remaining_units']) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<script>
$(document).ready(function() {
    $('#applyFilters').on('click', function() { applyFilters(); });

    $('#resetFilters').on('click', function() {
        $('#cycleCountFilterForm')[0].reset();
        applyFilters();
    });

    $('.filter-field').on('change', function() { applyFilters(); });

    $('#filter_search').on('keyup', function() {
        clearTimeout(window.cycleFilterTimeout);
        window.cycleFilterTimeout = setTimeout(applyFilters, 500);
    });

    function applyFilters() {
        const formData = {
            search: $('#filter_search').val(),
            warehouse_id: $('#filter_warehouse').val(),
            date_from: $('#filter_date_from').val(),
            date_to: $('#filter_date_to').val()
        };

        $('#filterLoadingOverlay').show();

        $.ajax({
            url: '{{ route("reports.cycle-count") }}',
            type: 'GET',
            data: formData,
            success: function(response) {
                const parser = new DOMParser();
                const doc = parser.parseFromString(response, 'text/html');

                const newBody = doc.querySelector('#cycleTableBody');
                if (newBody) $('#cycleTableBody').html(newBody.innerHTML);

                const newFoot = doc.querySelector('tfoot');
                const oldFoot = document.querySelector('tfoot');
                if (newFoot && oldFoot) {
                    oldFoot.replaceWith(newFoot);
                } else if (newFoot && !oldFoot) {
                    document.querySelector('table').appendChild(newFoot);
                } else if (!newFoot && oldFoot) {
                    oldFoot.remove();
                }

                ['#summaryLocations', '#summaryProducts', '#summaryRemainingUnits', '#summaryZeroCount', '#totalCount'].forEach(sel => {
                    const el = doc.querySelector(sel);
                    if (el) $(sel).text(el.textContent);
                });

                $('#filterLoadingOverlay').hide();
            },
            error: function(xhr, status, error) {
                console.error('Cycle count filter error:', error);
                alert('An error occurred while filtering. Please try again.');
                $('#filterLoadingOverlay').hide();
            }
        });
    }
});

function exportCycleCount() {
    const params = new URLSearchParams({
        search: $('#filter_search').val(),
        warehouse_id: $('#filter_warehouse').val(),
        date_from: $('#filter_date_from').val(),
        date_to: $('#filter_date_to').val()
    });
    window.location.href = '{{ route("reports.cycle-count.export") }}?' + params.toString();
}
</script>
@endpush
