@extends('layouts.app')

@section('content')

<style>
    .product-autocomplete-wrapper .autocomplete-results {
        position: absolute;
        top: 100%;
        left: 0;
        z-index: 1060;
        background-color: #fff;
        border: 1px solid #ced4da;
        border-radius: 0.25rem;
        box-shadow: 0 4px 8px rgba(0,0,0,0.1);
    }
    .product-autocomplete-wrapper .dropdown-item {
        width: 100%;
        text-align: left;
        background: none;
        border: none;
        padding: 0.375rem 0.75rem;
        cursor: pointer;
    }
    .product-autocomplete-wrapper .dropdown-item:hover {
        background-color: #f8f9fa;
        color: #1e2125;
    }
    .select-autocomplete-product.highlighted {
        background-color: #0d6efd !important;
        color: white !important;
    }
</style>

<form method="POST"
      action="{{ route('inbound.store') }}"
      id="inboundForm"
      autocomplete="off">
@csrf

{{-- ================= HEADER ================= --}}
<div class="card shadow-sm mb-3">
    <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center py-2">
        <h6 class="mb-0 fw-bold"><i class="bi bi-box-arrow-in-down me-1"></i> Inbound Stock Entry</h6>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-white text-primary border font-monospace fs-6 px-2 py-1 shadow-sm">
                <i class="bi bi-receipt me-1"></i> Invoice No: {{ $nextDispatchedInvoiceNo ?? 'SPC-IBD-000' }}
            </span>
            <input type="hidden" name="dispatched_invoice_no" value="{{ $nextDispatchedInvoiceNo ?? '' }}">
        </div>
    </div>
    <div class="card-body py-2">
        <div class="row g-2">
            <!-- Row 1 -->
            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Vendor</label>
                <select name="vendor_id" class="form-select form-select-sm">
                    <option value="">Select Vendor</option>
                    @foreach ($vendors as $v)
                        <option value="{{ $v->id }}">{{ $v->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Arrived From</label>
                <select name="arrived_from_id" class="form-select form-select-sm">
                    <option value="">Select Arrived From</option>
                    @foreach ($arrivedFroms as $a)
                        <option value="{{ $a->id }}">{{ $a->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Transporter</label>
                <select name="transporter_id" class="form-select form-select-sm">
                    <option value="">Select Transporter</option>
                    @foreach ($transporters as $t)
                        <option value="{{ $t->id }}">{{ $t->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Shipment Type</label>
                <select name="shipment_type" class="form-select form-select-sm">
                    <option value="manual">Manual</option>
                    <option value="auto">Auto</option>
                </select>
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Gate Pass</label>
                <input name="gatepass_no" class="form-control form-control-sm" placeholder="Gate Pass No">
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Receiver</label>
                <input name="picker" class="form-control form-control-sm" placeholder="Receiver Name">
            </div>

            <!-- Row 2 -->
            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Seal #</label>
                <input name="seal_no" class="form-control form-control-sm" placeholder="Seal No">
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Vehicle No</label>
                <input name="vehicle_no" class="form-control form-control-sm" placeholder="Vehicle No">
            </div>

            <div class="col-md-1 mb-1">
                <label class="form-label fw-semibold small mb-1">Size</label>
                <input name="vehicle_size" class="form-control form-control-sm" placeholder="Size">
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Driver Name</label>
                <input name="driver_name" class="form-control form-control-sm" placeholder="Driver Name">
            </div>

            <div class="col-md-1 mb-1">
                <label class="form-label fw-semibold small mb-1">Driver Mobile</label>
                <input name="driver_mobile" class="form-control form-control-sm" placeholder="Mobile No">
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Vehicle In</label>
                <input type="datetime-local" name="vehicle_in_time" class="form-control form-control-sm">
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Vehicle Out</label>
                <input type="datetime-local" name="vehicle_out_time" class="form-control form-control-sm">
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">
                    Entry Date
                    @cannot('inbound-backdate')
                        <i class="bi bi-lock-fill text-muted ms-1" title="Only authorized users can change the entry date"></i>
                    @endcannot
                </label>
                @can('inbound-backdate')
                    <input type="date" name="entry_date" class="form-control form-control-sm"
                           value="{{ old('entry_date', now()->format('Y-m-d')) }}"
                           max="{{ now()->format('Y-m-d') }}">
                @else
                    <input type="date" class="form-control form-control-sm bg-light"
                           value="{{ now()->format('Y-m-d') }}" readonly disabled>
                @endcan
            </div>

            <div class="col-md-2 mb-1">
                <label class="form-label fw-semibold small mb-1">Remarks</label>
                <input name="remarks" class="form-control form-control-sm" placeholder="Remarks">
            </div>
        </div>
    </div>
</div>

{{-- ================= ITEMS ================= --}}
<div class="card shadow-sm">
    <div class="card-header d-flex justify-content-between align-items-center bg-white py-2">
        <h6 class="mb-0 fw-bold text-dark">Inbound Products</h6>
        <div class="d-flex align-items-center gap-2">
            <button type="button"
                    id="refreshProductsBtn"
                    class="btn btn-sm btn-outline-primary"
                    title="Refresh newly added products without losing entered data">
                <i class="bi bi-arrow-clockwise"></i> Refresh Products
            </button>
            <button type="button"
                    id="addRowBtn"
                    class="btn btn-sm btn-success">
                <i class="bi bi-plus-lg"></i> Add Row
            </button>
        </div>
    </div>

    <div class="card-body p-0">
        <div class="table-responsive" style="max-height: 350px; overflow-y: auto;">
            <table class="table table-bordered table-sm mb-0 align-middle" id="itemsTable">
                <thead class="table-light">
                <tr>
                    <th width="240">Product</th>
                    <th width="160">Warehouse</th>
                    <th width="130">Product Code</th>
                    <th width="80">Units</th>
                    <th width="70">Pack</th>
                    <th width="80">Total</th>
                    <th width="120">Pallets</th>
                    <th width="110">QC Clearance</th>
                    <th width="110">Status</th>
                    <th width="40"></th>
                </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<div class="mt-3">
    <button class="btn btn-primary">Save Inbound</button>
    <a href="{{ route('inbound.index') }}"
       class="btn btn-secondary">Back</a>
</div>
</form>

{{-- ================= BATCH MODAL ================= --}}
<div class="modal fade" id="batchModal" tabindex="-1" data-bs-backdrop="static">
<div class="modal-dialog modal-md modal-dialog-centered">
<div class="modal-content">

<div class="modal-header bg-dark text-white py-2">
    <h6 class="modal-title fw-bold"><i class="bi bi-tags me-1"></i> Enter Batch &amp; Expiry Details</h6>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
</div>

<div class="modal-body p-3">
    <div class="row g-2">
        <div class="col-md-6 mb-2">
            <label class="form-label fw-bold small">SAP Batch</label>
            <input type="text" class="form-control form-control-sm modal-sap" placeholder="Enter SAP batch">
        </div>
        <div class="col-md-6 mb-2">
            <label class="form-label fw-bold small">Vendor Batch</label>
            <input type="text" class="form-control form-control-sm modal-vendor" placeholder="Enter vendor batch">
        </div>
        <div class="col-md-6 mb-2">
            <label class="form-label fw-bold small">IBD No</label>
            <input type="text" class="form-control form-control-sm modal-ibd" placeholder="Enter inbound delivery no">
        </div>
        <div class="col-md-6 mb-2">
            <label class="form-label fw-bold small">PO No</label>
            <input type="text" class="form-control form-control-sm modal-po" placeholder="Enter purchase order no">
        </div>
        <div class="col-md-6 mb-2">
            <label class="form-label fw-bold small">MFG Date</label>
            <input type="date" class="form-control form-control-sm modal-mfg">
        </div>
        <div class="col-md-6 mb-2">
            <label class="form-label fw-bold small">Expiry Date</label>
            <input type="date" class="form-control form-control-sm modal-expiry">
        </div>
    </div>
</div>

<div class="modal-footer bg-light py-2">
    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
    <button type="button" class="btn btn-primary btn-sm px-3" id="saveBatchBtn">Save Batch Info</button>
</div>

</div>
</div>
</div>

</div>
</div>
</div>

{{-- ================= UNIFIED PALLET ALLOCATION & PREVIEW MODAL ================= --}}
<div class="modal fade" id="palletManualModal" tabindex="-1">
<div class="modal-dialog modal-xl modal-dialog-centered">
<div class="modal-content">
<div class="modal-header bg-light">
    <h6 class="modal-title fw-bold text-dark"><i class="bi bi-box-seam"></i> Pallet Allocation Details & Assignment</h6>
    <button class="btn-close" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body">
    <div class="row g-3">
        <!-- Left Side: Live Preview & Summary -->
        <div class="col-md-5 border-end">
            <div class="p-3 bg-light rounded border mb-3">
                <h6 class="fw-bold mb-2 text-primary">Live Allocation Preview</h6>
                <div id="pallet-preview-summary" class="small" style="max-height: 280px; overflow-y: auto;">
                    <p class="text-muted">Loading live allocation preview...</p>
                </div>
            </div>
            
            <div class="mb-3">
                <label class="form-label fw-bold">Allocation Mode</label>
                <div class="d-flex gap-3">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="allocation_mode" id="mode_auto" value="auto" checked>
                        <label class="form-check-label" for="mode_auto">Auto (FIFO)</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="allocation_mode" id="mode_manual" value="manual">
                        <label class="form-check-label" for="mode_manual">Manual Override</label>
                    </div>
                </div>
            </div>

            <div class="manual-controls-section d-none">
                <div class="mb-3">
                    <label class="form-label fw-bold">Select Warehouse</label>
                    <select class="form-select form-select-sm modal-manual-warehouse">
                        <option value="">-- Select Warehouse --</option>
                        @foreach($warehouses as $w)
                            <option value="{{ $w->id }}">{{ $w->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Select Row</label>
                    <select class="form-select form-select-sm modal-manual-row">
                        <option value="">-- Select Row --</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Starting Pallet Number</label>
                    <input type="number" min="1" class="form-control form-control-sm modal-manual-pallet-start" placeholder="e.g. 1 (Optional - auto find free)">
                </div>
                <div class="manual-range-info p-2 mb-2 border rounded small d-none">
                    <!-- Range info injected here -->
                </div>
            </div>
        </div>

        <!-- Right Side: Pallet Layout / Grid -->
        <div class="col-md-7">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="form-label fw-bold mb-0">Pallet Layout / Grid</h6>
                <div class="d-flex gap-2">
                    <span class="badge bg-success-subtle text-success border border-success">[ ] Empty</span>
                    <span class="badge bg-danger-subtle text-danger border border-danger">[ ] Occupied</span>
                    <span class="badge bg-primary-subtle text-primary border border-primary">[ ] Proposed</span>
                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning">[ ] Reserved (Other Row)</span>
                </div>
            </div>
            <div id="modal-pallet-grid" class="d-flex flex-wrap gap-2 p-2 border rounded bg-light" style="max-height: 400px; overflow-y: auto; align-content: flex-start;">
                <div class="text-muted small p-4 text-center w-100">Select manual mode and a row above to view the layout grid.</div>
            </div>
        </div>
    </div>
</div>
<div class="modal-footer bg-light">
    <button type="button" class="btn btn-secondary btn-sm" id="clearManualPalletBtn">Reset to Auto</button>
    <button type="button" class="btn btn-primary btn-sm" id="saveManualPalletBtn">Apply</button>
</div>
</div>
</div>
</div>
<div id="global-product-autocomplete" class="dropdown-menu shadow" style="max-height: 200px; overflow-y: auto; display: none; position: fixed; z-index: 2050; box-shadow: 0 4px 12px rgba(0,0,0,0.15); background-color: #ffffff; border: 1px solid #ced4da;"></div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {

let rowIndex = 0;
let activeRow = null;
let currentProposedPalletNames = [];
const warehouses = @json($warehouses);
let products = @json($products);

/* ================= LIVE PRODUCT REFRESH (NO PAGE RELOAD) ================= */
let lastProductRefreshAt = Date.now();
let isRefreshingProducts = false;

async function refreshProducts(silent = false) {
    if (isRefreshingProducts) return;
    isRefreshingProducts = true;

    const btn = document.getElementById('refreshProductsBtn');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn && !silent) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Refreshing...';
    }

    try {
        const res = await fetch(`{{ route('inbound.products.list') }}?t=${Date.now()}`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            cache: 'no-store'
        });
        if (!res.ok) return;
        const data = await res.json();
        if (Array.isArray(data)) {
            products = data;
            lastProductRefreshAt = Date.now();

            // If user currently has the autocomplete dropdown open, re-render it immediately
            if (typeof activeAutocompleteInput !== 'undefined' && activeAutocompleteInput) {
                const dropdown = document.getElementById('global-product-autocomplete');
                if (dropdown && dropdown.style.display === 'block') {
                    renderAutocomplete(activeAutocompleteInput);
                }
            }

            if (btn && !silent) {
                btn.innerHTML = `<i class="bi bi-check-lg text-success"></i> Updated (${products.length})`;
                setTimeout(() => {
                    btn.innerHTML = origHtml;
                    btn.disabled = false;
                }, 1500);
                return;
            }
        }
    } catch (err) {
        console.warn('Product refresh failed:', err);
    } finally {
        isRefreshingProducts = false;
        if (btn && !silent) {
            btn.innerHTML = origHtml;
            btn.disabled = false;
        }
    }
}

document.addEventListener('DOMContentLoaded', function () {
    const refreshBtn = document.getElementById('refreshProductsBtn');
    if (refreshBtn) {
        refreshBtn.addEventListener('click', () => refreshProducts(false));
    }
});

// Auto-refresh products when user returns from another tab/window
window.addEventListener('focus', () => {
    if (Date.now() - lastProductRefreshAt > 2000) {
        refreshProducts(true);
    }
});
document.addEventListener('visibilitychange', () => {
    if (!document.hidden && Date.now() - lastProductRefreshAt > 2000) {
        refreshProducts(true);
    }
});
// Also gently refresh when focusing a product search input (at most once every 3s)
document.addEventListener('focusin', (e) => {
    if (e.target && e.target.classList.contains('product-input')) {
        if (Date.now() - lastProductRefreshAt > 3000) {
            refreshProducts(true);
        }
    }
});

// ================= KEYBOARD NAVIGATION HELPERS (Inbound) =================

function getCellFocusables(cell) {
    return Array.from(cell.querySelectorAll('input:not([readonly]):not([disabled]), select:not([disabled]), button:not([disabled])'));
}

function getRowFocusables(row) {
    const focusables = [];
    row.querySelectorAll('td').forEach(td => {
        getCellFocusables(td).forEach(el => focusables.push(el));
    });
    return focusables;
}

function getHeaderFocusables() {
    return Array.from(document.querySelectorAll('#inboundForm input:not([readonly]):not([disabled]), #inboundForm select:not([disabled])'))
        .filter(el => !el.closest('#itemsTable'));
}

/* ================= ENTER KEY NAVIGATION (Inbound) ================= */
document.getElementById('inboundForm').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
        const target = e.target;
        if (target.tagName !== 'INPUT' && target.tagName !== 'SELECT') return;

        // Product input: if dropdown is open, select the first/highlighted item on Enter
        if (target.classList.contains('product-input')) {
            const dropdown = document.getElementById('global-product-autocomplete');
            if (dropdown && dropdown.style.display === 'block') {
                e.preventDefault();
                const highlighted = dropdown.querySelector('.select-autocomplete-product.highlighted') ||
                                    dropdown.querySelector('.select-autocomplete-product');
                if (highlighted) {
                    highlighted.click();
                }
                return;
            }
        }

        const row = target.closest('tr');
        const inTable = row && row.parentElement && row.parentElement.id === 'itemsTable';

        if (inTable) {
            e.preventDefault();
            const focusables = getRowFocusables(row);
            const currentIndex = focusables.indexOf(target);

            if (currentIndex >= 0 && currentIndex < focusables.length - 1) {
                focusables[currentIndex + 1].focus();
            } else {
                const nextRow = row.nextElementSibling;
                if (nextRow) {
                    const nextFocusables = getRowFocusables(nextRow);
                    if (nextFocusables.length > 0) {
                        nextFocusables[0].focus();
                    }
                } else {
                    document.getElementById('addRowBtn').click();
                    setTimeout(() => {
                        const rows = document.querySelectorAll('#itemsTable tbody tr');
                        const lastRow = rows[rows.length - 1];
                        const newFocusables = getRowFocusables(lastRow);
                        if (newFocusables.length > 0) {
                            newFocusables[0].focus();
                        }
                    }, 50);
                }
            }
            return;
        }

        // Header form: Enter moves to next field down
        const form = target.closest('#inboundForm');
        if (form && !target.closest('#itemsTable')) {
            e.preventDefault();
            const focusables = getHeaderFocusables();
            const currentIndex = focusables.indexOf(target);
            if (currentIndex >= 0 && currentIndex < focusables.length - 1) {
                focusables[currentIndex + 1].focus();
            }
        }
    }
});

/* ================= ARROW KEYS NAVIGATION (Inbound) ================= */
document.getElementById('inboundForm').addEventListener('keydown', function(e) {
    if (!['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(e.key)) return;

    const target = e.target;
    if (target.tagName !== 'INPUT' && target.tagName !== 'SELECT') return;

    // Product input: navigate dropdown options with Up/Down when dropdown is open
    if (target.classList.contains('product-input')) {
        const dropdown = document.getElementById('global-product-autocomplete');
        if (dropdown && dropdown.style.display === 'block' && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
            e.preventDefault();
            const items = Array.from(dropdown.querySelectorAll('.select-autocomplete-product'));
            if (items.length === 0) return;
            const current = items.findIndex(it => it.classList.contains('highlighted'));
            let nextIndex = current === -1
                ? (e.key === 'ArrowDown' ? 0 : items.length - 1)
                : current + (e.key === 'ArrowDown' ? 1 : -1);
            nextIndex = (nextIndex + items.length) % items.length;

            items.forEach(it => it.classList.remove('highlighted'));
            items[nextIndex].classList.add('highlighted');
            items[nextIndex].scrollIntoView({ block: 'nearest' });
            return;
        }
    }

    const row = target.closest('tr');
    const inTable = row && row.parentElement && row.parentElement.id === 'itemsTable';

    if (inTable) {
        e.preventDefault();
        const focusables = getRowFocusables(row);
        const currentIndex = focusables.indexOf(target);
        if (currentIndex === -1) return;

        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            let nextIndex = currentIndex + (e.key === 'ArrowRight' ? 1 : -1);
            if (nextIndex >= 0 && nextIndex < focusables.length) {
                focusables[nextIndex].focus();
            }
        } else {
            const nextRow = e.key === 'ArrowDown' ? row.nextElementSibling : row.previousElementSibling;
            if (nextRow) {
                const currentCell = target.closest('td');
                const cellIndex = currentCell ? Array.from(currentCell.parentElement.children).indexOf(currentCell) : -1;
                const nextFocusables = getRowFocusables(nextRow);

                if (cellIndex >= 0) {
                    const nextCell = nextRow.children[cellIndex];
                    if (nextCell) {
                        const cellFocusables = getCellFocusables(nextCell);
                        if (cellFocusables.length > 0) {
                            cellFocusables[0].focus();
                        } else if (nextFocusables.length > 0) {
                            nextFocusables[Math.min(currentIndex, nextFocusables.length - 1)].focus();
                        }
                    }
                } else if (nextFocusables.length > 0) {
                    nextFocusables[Math.min(currentIndex, nextFocusables.length - 1)].focus();
                }
            }
        }
        return;
    }

    // Header form: arrow keys move between fields
    const form = target.closest('#inboundForm');
    if (form && !target.closest('#itemsTable')) {
        e.preventDefault();
        const focusables = getHeaderFocusables();
        const currentIndex = focusables.indexOf(target);
        if (currentIndex === -1) return;

        if (e.key === 'ArrowDown') {
            const nextIndex = Math.min(currentIndex + 1, focusables.length - 1);
            if (nextIndex !== currentIndex) focusables[nextIndex].focus();
        } else if (e.key === 'ArrowUp') {
            const nextIndex = Math.max(currentIndex - 1, 0);
            if (nextIndex !== currentIndex) focusables[nextIndex].focus();
        }
    }
});

document.getElementById('inboundForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    let submitBtn = this.querySelector('button[type="submit"]') || this.querySelector('button.btn-primary');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Saving...';
    }

    let formData = new FormData(this);

    fetch(this.action, {
        method: 'POST',
        body: formData,
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
    .then(response => response.json().then(data => ({ status: response.status, body: data })))
    .then(res => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = 'Save Inbound';
        }

        if (res.status === 422) {
            let errorMsg = '';
            let title = 'Validation Error';

            if (res.body.errors && typeof res.body.errors === 'object') {
                errorMsg = Object.values(res.body.errors).flat().join('<br>');
            } else if (res.body.message) {
                errorMsg = res.body.message;
                let lowerMsg = errorMsg.toLowerCase();
                if (lowerMsg.includes('capacity') || lowerMsg.includes('pallet') || lowerMsg.includes('space') || lowerMsg.includes('warehouse') || lowerMsg.includes('row')) {
                    title = 'Warehouse Space / Capacity Issue';
                } else {
                    title = 'Inbound Error';
                }
            } else if (typeof res.body === 'string') {
                errorMsg = res.body;
            }

            Swal.fire({
                icon: 'error',
                title: title,
                html: errorMsg || 'Please check your input values.',
            });
        } else if (res.status >= 400) {
            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: res.body.message || 'Something went wrong!',
            });
        } else if (res.status === 200 || res.status === 201) {
            Swal.fire({
                icon: 'success',
                title: 'Success',
                text: res.body.message || 'Inbound saved successfully!',
                timer: 2000,
                showConfirmButton: false
            }).then(() => {
                if (res.body.redirect) {
                    window.location.href = res.body.redirect;
                } else {
                    window.location.reload();
                }
            });
        }
    })
    .catch(error => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = 'Save Inbound';
        }
        Swal.fire({
            icon: 'error',
            title: 'Network Error',
            text: 'An error occurred while communicating with the server.',
        });
    });
});

/* ================= ADD ROW ================= */
document.getElementById('addRowBtn').addEventListener('click', function () {
    const globalWarehouseVal = document.getElementById('global_warehouse_id')?.value || 'auto';

    document.querySelector('#itemsTable tbody')
    .insertAdjacentHTML('beforeend', `
<tr>
<td>
<div class="product-autocomplete-wrapper">
    <input type="text"
           class="form-control form-control-sm product-input"
           placeholder="Search product"
           autocomplete="off">
</div>
<input type="hidden"
       name="items[${rowIndex}][product_id]"
       class="product-id">
</td>

<td>
<select name="items[${rowIndex}][warehouse_id]" class="form-select form-select-sm warehouse-select">
    <option value="auto">Auto</option>
    @foreach($warehouses as $w)
        <option value="{{ $w->id }}">{{ $w->name }}</option>
    @endforeach
</select>
</td>

<td>
<input class="form-control form-control-sm product-code bg-light" readonly style="cursor: pointer;" title="Click to view/edit batch details">
</td>

<td>
<input type="number" step="any" min="0.001"
       name="items[${rowIndex}][units_received]"
       class="form-control form-control-sm units">
</td>

<td>
<input type="number" step="any" min="0.001"
       name="items[${rowIndex}][pack_size]"
       class="form-control form-control-sm pack-size"
       placeholder="Pack">
</td>

<td>
<input class="form-control form-control-sm total-qty bg-light fw-bold" readonly>
</td>

<td>
<div class="input-group input-group-sm">
    <input type="number" min="0"
           name="items[${rowIndex}][pallets_used]"
           class="form-control form-control-sm pallets-used"
           placeholder="Auto"
           title="Click eye button to view details or assign manually">
    <button type="button" class="btn btn-outline-secondary btn-sm preview-pallets-btn" title="View Pallet Allocation Preview">
        👁
    </button>
</div>
<input type="hidden" name="items[${rowIndex}][use_pallets]" value="1">
<input type="hidden" class="pallets-per-packing" value="">
<div class="manual-pallet-info mt-1 small text-primary" style="font-size:10px; font-weight:600; line-height: 1.1;"></div>
</td>

<td>
<select name="items[${rowIndex}][quality_clearance]" class="form-select form-select-sm">
    <option value="pending">🟡 Pending</option>
    <option value="approved">🟢 Approved</option>
    <option value="rejected">🔴 Rejected</option>
</select>
</td>

<td>
<div class="btn-group btn-group-sm" role="group">
    <input type="checkbox" class="btn-check" name="items[${rowIndex}][sound_stock]" id="ss_${rowIndex}" checked>
    <label class="btn btn-outline-success px-1 py-0" for="ss_${rowIndex}" title="Sound Stock" style="font-size: 10px; font-weight: 600;">S</label>

    <input type="checkbox" class="btn-check" name="items[${rowIndex}][block_stock]" id="bs_${rowIndex}">
    <label class="btn btn-outline-danger px-1 py-0" for="bs_${rowIndex}" title="Block Stock" style="font-size: 10px; font-weight: 600;">B</label>

    <input type="checkbox" class="btn-check" name="items[${rowIndex}][hold_stock]" id="hs_${rowIndex}">
    <label class="btn btn-outline-warning px-1 py-0" for="hs_${rowIndex}" title="Hold Stock" style="font-size: 10px; font-weight: 600;">H</label>
</div>
</td>

<td>
<button type="button"
        class="btn btn-sm btn-outline-danger removeRow" title="Remove Row">×</button>
</td>

<input type="hidden" name="items[${rowIndex}][sap_batch]">
<input type="hidden" name="items[${rowIndex}][vendor_batch]">
<input type="hidden" name="items[${rowIndex}][ibd_no]">
<input type="hidden" name="items[${rowIndex}][po_no]">
<input type="hidden" name="items[${rowIndex}][mfg_date]">
<input type="hidden" name="items[${rowIndex}][expiry_date]">
<input type="hidden" name="items[${rowIndex}][warehouse_row_id]" class="manual-row-id">
<input type="hidden" name="items[${rowIndex}][pallet_start]" class="manual-pallet-start">
</tr>
`);

    const newRow = document.querySelector('#itemsTable tbody tr:last-child');
    if (newRow) {
        const select = newRow.querySelector('.warehouse-select');
        if (select) {
            select.value = globalWarehouseVal;
        }
    }

    rowIndex++;
});

// Default 5 rows (Excel style)
for (let i = 0; i < 5; i++) {
    document.getElementById('addRowBtn').click();
}

// Sync global warehouse changes if element exists
const globalWhElem = document.getElementById('global_warehouse_id');
if (globalWhElem) {
    globalWhElem.addEventListener('change', function () {
        const val = this.value;
        document.querySelectorAll('.warehouse-select').forEach(select => {
            select.value = val;
        });
    });
}

/* ================= CUSTOM PRODUCT AUTOCOMPLETE (Excel style) ================= */
let activeAutocompleteInput = null;

function renderAutocomplete(input) {
    activeAutocompleteInput = input;
    const globalDropdown = document.getElementById('global-product-autocomplete');
    const query = input.value.trim().toLowerCase();

    const rect = input.getBoundingClientRect();
    globalDropdown.style.top = rect.bottom + 'px';
    globalDropdown.style.left = rect.left + 'px';
    globalDropdown.style.width = Math.max(260, rect.width) + 'px';

    const matches = products.filter(p => {
        if (!query) return true;
        const nameMatch = p.name && p.name.toLowerCase().includes(query);
        const codeMatch = p.item_code && p.item_code.toLowerCase().includes(query);
        return nameMatch || codeMatch;
    });

    if (matches.length === 0) {
        globalDropdown.innerHTML = '<div class="dropdown-item text-muted small">No product found</div>';
        globalDropdown.style.display = 'block';
        return;
    }

    let itemsHtml = '';
    matches.forEach(p => {
        itemsHtml += `<button type="button" class="dropdown-item small text-truncate select-autocomplete-product" 
            data-id="${p.id}" 
            data-name="${p.name}" 
            data-code="${p.item_code}" 
            data-pack="${p.pack_size}" 
            data-cartons="${p.cartons_per_pallet || ''}">
            <strong>${p.name}</strong> (${p.item_code})
        </button>`;
    });

    globalDropdown.innerHTML = itemsHtml;
    globalDropdown.style.display = 'block';
}

document.addEventListener('input', function (e) {
    if (e.target.classList.contains('product-input')) {
        renderAutocomplete(e.target);
    }
});

/* ===== Pack size validation against the product master ===== */
function checkPackSize(input) {
    const row = input.closest('tr');
    if (!row) return;

    const pId = row.querySelector('.product-id')?.value;
    const product = pId ? products.find(p => String(p.id) === String(pId)) : null;

    input.classList.remove('is-invalid');
    input.removeAttribute('title');

    if (!product) return;

    const defined = Number(product.pack_size);
    const entered = Number(input.value);

    if (input.value === '' || isNaN(entered) || !(defined > 0)) return;

    if (Math.abs(entered - defined) > 0.0005) {
        input.classList.add('is-invalid');
        input.title = 'Pack size mismatch: ' + product.item_code + ' is defined with pack size ' + defined + '. Enter ' + defined + '.';
        Swal.fire({
            icon: 'warning',
            title: 'Pack Size mismatch',
            html: '<b>' + product.item_code + '</b> is defined with pack size <b>' + defined + '</b>.<br>You entered <b>' + entered + '</b>.<br>Select the correct item code, or enter ' + defined + '.'
        });
    }
}

document.addEventListener('change', function (e) {
    if (e.target.classList.contains('pack-size')) {
        checkPackSize(e.target);
    }
});

document.addEventListener('focusin', function (e) {
    if (e.target.classList.contains('product-input')) {
        renderAutocomplete(e.target);
    }
});

document.addEventListener('click', function (e) {
    if (e.target.classList.contains('product-input')) {
        renderAutocomplete(e.target);
    }
});

// Click handler to select autocomplete item
document.addEventListener('click', function (e) {
    const item = e.target.closest('.select-autocomplete-product');
    if (item && activeAutocompleteInput) {
        const input = activeAutocompleteInput;
        const row = input.closest('tr');
        const globalDropdown = document.getElementById('global-product-autocomplete');

        const pId = item.dataset.id;
        const pName = item.dataset.name;
        const pCode = item.dataset.code;
        const pPack = item.dataset.pack;
        const pCartons = item.dataset.cartons;

        input.value = `${pName} (${pCode})`;
        row.querySelector('.product-id').value = pId;
        row.querySelector('.pack-size').value = pPack;
        row.querySelector('.product-code').value = pCode;
        row.querySelector('.pallets-per-packing').value = pCartons;

        const palletsInput = row.querySelector('.pallets-used');
        if (pCartons) {
            const units = Number(row.querySelector('.units').value || 0);
            palletsInput.value = units > 0 ? Math.ceil(units / Number(pCartons)) : '';
            palletsInput.placeholder = 'Auto (' + pCartons + ' ctn/pallet)';
        } else {
            palletsInput.placeholder = 'Enter pallets';
        }

        globalDropdown.innerHTML = '';
        globalDropdown.style.display = 'none';

        activeRow = row;

        document.querySelector('.modal-sap').value = '';
        document.querySelector('.modal-vendor').value = '';
        document.querySelector('.modal-ibd').value = '';
        document.querySelector('.modal-po').value = '';
        document.querySelector('.modal-mfg').value = '';
        document.querySelector('.modal-expiry').value = '';

        new bootstrap.Modal(document.getElementById('batchModal')).show();
        return;
    }

    if (!e.target.closest('.product-input') && !e.target.closest('#global-product-autocomplete')) {
        const globalDropdown = document.getElementById('global-product-autocomplete');
        if (globalDropdown) {
            globalDropdown.style.display = 'none';
        }
    }
});

document.addEventListener('scroll', function (e) {
    const globalDropdown = document.getElementById('global-product-autocomplete');
    if (globalDropdown) {
        globalDropdown.style.display = 'none';
    }
}, true);

/* ================= PRODUCT CODE CLICK → EDIT ================= */
document.addEventListener('click', function (e) {
    if (!e.target.classList.contains('product-code')) return;

    const row = e.target.closest('tr');
    if (!row) return;

    activeRow = row;

    document.querySelector('.modal-sap').value =
        row.querySelector('input[name$="[sap_batch]"]').value || '';

    document.querySelector('.modal-vendor').value =
        row.querySelector('input[name$="[vendor_batch]"]').value || '';

    document.querySelector('.modal-ibd').value =
        row.querySelector('input[name$="[ibd_no]"]').value || '';

    document.querySelector('.modal-po').value =
        row.querySelector('input[name$="[po_no]"]').value || '';

    document.querySelector('.modal-mfg').value =
        row.querySelector('input[name$="[mfg_date]"]').value || '';

    document.querySelector('.modal-expiry').value =
        row.querySelector('input[name$="[expiry_date]"]').value || '';

    new bootstrap.Modal(document.getElementById('batchModal')).show();
});

/* ================= SAVE MODAL ================= */
document.getElementById('saveBatchBtn').addEventListener('click', function () {
    if (!activeRow) return;

    activeRow.querySelector('input[name$="[sap_batch]"]').value =
        document.querySelector('.modal-sap').value;

    activeRow.querySelector('input[name$="[vendor_batch]"]').value =
        document.querySelector('.modal-vendor').value;

    activeRow.querySelector('input[name$="[ibd_no]"]').value =
        document.querySelector('.modal-ibd').value;

    activeRow.querySelector('input[name$="[po_no]"]').value =
        document.querySelector('.modal-po').value;

    activeRow.querySelector('input[name$="[mfg_date]"]').value =
        document.querySelector('.modal-mfg').value;

    activeRow.querySelector('input[name$="[expiry_date]"]').value =
        document.querySelector('.modal-expiry').value;

    bootstrap.Modal.getInstance(
        document.getElementById('batchModal')
    ).hide();

    // After batch modal closes, move focus to Warehouse cell (next cell after product)
    const whSelect = activeRow.querySelector('.warehouse-select');
    if (whSelect) whSelect.focus();
});

/* ================= REAL-TIME UNITS / PACK-SIZE → TOTAL + PALLETS ================= */
document.addEventListener('input', function (e) {
    if (!e.target.classList.contains('units') && !e.target.classList.contains('pack-size')) return;

    const row   = e.target.closest('tr');
    const units = Number(row.querySelector('.units')?.value || 0);
    const pack  = Number(row.querySelector('.pack-size')?.value || 0);

    const totalQty = units * pack;
    row.querySelector('.total-qty').value = Number.isInteger(totalQty) ? totalQty : parseFloat(totalQty.toFixed(3));

    if (e.target.classList.contains('units')) {
        const cartonsPerPallet = Number(row.querySelector('.pallets-per-packing')?.value || 0);
        const palletsInput = row.querySelector('.pallets-used');
        if (palletsInput && cartonsPerPallet > 0 && units > 0) {
            palletsInput.value = Math.ceil(units / cartonsPerPallet);
        }
    }
});

/* ================= REMOVE ROW ================= */
document.addEventListener('click', function (e) {
    if (e.target.classList.contains('removeRow')) {
        e.target.closest('tr').remove();
    }
});

/* ================= SHOW UNIFIED PALLET MODAL ================= */
function openUnifiedPalletModal(row) {
    const rowWhId = row.querySelector('.warehouse-select')?.value;
    const globalWhId = document.getElementById('global_warehouse_id')?.value;
    const whId = rowWhId || globalWhId;
    activeRow = row;

    document.getElementById('pallet-preview-summary').innerHTML = '<div class="text-center"><div class="spinner-border spinner-border-sm text-primary"></div> Calculating allocation...</div>';
    
    const manualRowId = row.querySelector('.manual-row-id').value;
    const manualPalletStart = row.querySelector('.manual-pallet-start').value;
    
    if (manualRowId) {
        document.getElementById('mode_manual').checked = true;
        document.querySelector('.manual-controls-section').classList.remove('d-none');
    } else {
        document.getElementById('mode_auto').checked = true;
        document.querySelector('.manual-controls-section').classList.add('d-none');
    }

    const modalWh = document.querySelector('.modal-manual-warehouse');
    const selectedWhId = (whId && whId !== 'auto') ? whId : (warehouses[0]?.id || '');
    modalWh.value = selectedWhId;

    const rowSelect = document.querySelector('.modal-manual-row');
    rowSelect.innerHTML = '<option value="">-- Select Row --</option>';
    if (selectedWhId) {
        const wh = warehouses.find(w => w.id == selectedWhId);
        if (wh && wh.rows) {
            wh.rows.forEach(r => {
                rowSelect.innerHTML += `<option value="${r.id}">Row ${r.row_name} (Capacity: ${r.pallet_capacity})</option>`;
            });
        }
    }
    
    rowSelect.value = manualRowId || '';
    document.querySelector('.modal-manual-pallet-start').value = manualPalletStart || '';

    const modalEl = document.getElementById('palletManualModal');
    const modalObj = new bootstrap.Modal(modalEl);
    modalObj.show();

    fetchPreviewAndRender();
}

function fetchPreviewAndRender() {
    if (!activeRow) return;

    const rowWhVal = activeRow.querySelector('.warehouse-select')?.value;
    const globalWhVal = document.getElementById('global_warehouse_id')?.value;
    const activeWhVal = rowWhVal || globalWhVal;

    const isManual = document.getElementById('mode_manual').checked;
    const manualWhId = document.querySelector('.modal-manual-warehouse').value;
    const manualRowId = document.querySelector('.modal-manual-row').value;
    const manualPalletStart = document.querySelector('.modal-manual-pallet-start').value;

    let targetWhId = isManual && manualWhId ? manualWhId : ((activeWhVal && activeWhVal !== 'auto') ? activeWhVal : (warehouses[0]?.id || ''));
    let whObj = warehouses.find(w => w.id == targetWhId) || warehouses[0];
    let defaultRowId = (whObj && whObj.rows && whObj.rows.length > 0) ? whObj.rows[0].id : null;

    const tableRows = document.querySelectorAll('#itemsTable tbody tr');
    const items = [];
    let activeRowIndex = 0;

    tableRows.forEach((row, idx) => {
        if (row === activeRow) {
            activeRowIndex = idx;
        }

        const pId = row.querySelector('.product-id').value;
        const uVal = row.querySelector('.units').value || 0;
        const wVal = row.querySelector('.warehouse-select')?.value || activeWhVal;
        const pUsed = row.querySelector('.pallets-used').value || 0;
        const mRowId = row.querySelector('.manual-row-id').value;
        const mPalletStart = row.querySelector('.manual-pallet-start').value;

        items.push({
            product_id: pId || '',
            pack_size: row.querySelector('.pack-size')?.value || '',
            units_received: uVal,
            warehouse_id: wVal,
            pallets_used: pUsed,
            warehouse_row_id: mRowId,
            pallet_start: mPalletStart
        });
    });

    if (isManual) {
        items[activeRowIndex].warehouse_id = manualWhId;
        items[activeRowIndex].warehouse_row_id = manualRowId;
        items[activeRowIndex].pallet_start = manualPalletStart;
    }

    const rangeInfoDiv = document.querySelector('.manual-range-info');
    rangeInfoDiv.classList.add('d-none');
    rangeInfoDiv.innerHTML = '';

    const activeItem = items[activeRowIndex];

    if (isManual && !activeItem.warehouse_id) {
        document.getElementById('pallet-preview-summary').innerHTML = '<div class="alert alert-warning py-2 mb-0">Please select a specific warehouse to use manual override.</div>';
        if (defaultRowId) {
            loadPalletGridWithProposed(defaultRowId, []);
        } else {
            document.getElementById('modal-pallet-grid').innerHTML = '<div class="text-muted small p-3">Please select a specific warehouse.</div>';
        }
        return;
    }

    const requestData = {
        items: items,
        active_row_index: activeRowIndex,
        _token: '{{ csrf_token() }}'
    };

    $.post('/inbound/preview-pallets', requestData, function(response) {
        if (!response.success) {
            document.getElementById('pallet-preview-summary').innerHTML = `<div class="text-danger small">${response.message}</div>`;
            return;
        }

        let summaryHtml = '';
        currentProposedPalletNames = [];
        currentAllProposedPallets = response.all_proposed_pallets || [];
        let firstAssignedRowId = null;
        let firstAssignedRowIdx = null;

        if (response.all_proposed_pallets && response.all_proposed_pallets.length > 0) {
            response.all_proposed_pallets.forEach(function(p) {
                if (p.is_active) {
                    currentProposedPalletNames.push(p.name);
                }
            });
        }

        if (response.allocations && response.allocations.length > 0) {
            response.allocations.forEach(function(alloc) {
                const badgeColor = alloc.type === 'manual' ? 'bg-primary' : (alloc.type === 'partial' ? 'bg-warning text-dark' : 'bg-success');
                
                let pNamesStr = '';
                if (alloc.pallet_names && alloc.pallet_names.length > 0) {
                    if (alloc.pallets_count > 1) {
                        pNamesStr = `<strong class="text-dark">${alloc.pallet_names[0]} to ${alloc.pallet_names[alloc.pallet_names.length - 1]}</strong> (${alloc.pallets_count} pallets contiguous)`;
                    } else {
                        pNamesStr = alloc.pallet_names.map(name => `<strong class="text-dark">${name}</strong>`).join(', ');
                    }
                }

                const rowIdAttr = alloc.row_id ? `data-row-id="${alloc.row_id}"` : '';
                const rowIdxAttr = alloc.form_row_idx ? `data-row-idx="${alloc.form_row_idx}"` : '';
                const clickStyle = alloc.row_id ? 'cursor: pointer; transition: all 0.2s;' : '';
                const clickClass = alloc.row_id ? 'allocation-item-card p-2 mb-2 rounded border hover-shadow bg-white' : 'p-2 mb-2 rounded border bg-light';

                summaryHtml += `
                    <div class="${clickClass}" ${rowIdAttr} ${rowIdxAttr} style="${clickStyle}">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="badge ${badgeColor}">${alloc.type.toUpperCase()}</span>
                            <span class="text-muted fw-bold" style="font-size:11px;">${alloc.units} cartons</span>
                        </div>
                        <div class="mb-1" style="font-size:12px;"><strong>Warehouse:</strong> ${alloc.warehouse_name}</div>
                        <div class="mb-1" style="font-size:12px;"><strong>Row/Location:</strong> ${alloc.row_name}</div>
                        <div style="font-size:12px;"><strong>Pallets:</strong> ${pNamesStr}</div>
                        ${alloc.row_id ? '<div class="text-end mt-1"><span class="badge bg-primary-subtle text-primary" style="font-size: 9px;"><i class="bi bi-grid-3x3"></i> Click to View Grid</span></div>' : ''}
                    </div>
                `;

                if (!firstAssignedRowId && alloc.row_id) {
                    firstAssignedRowId = alloc.row_id;
                    firstAssignedRowIdx = alloc.form_row_idx;
                }
            });

            if (isManual) {
                const alloc = response.allocations[0];
                rangeInfoDiv.classList.remove('d-none');
                rangeInfoDiv.className = 'manual-range-info p-2 mb-2 border rounded small bg-info-subtle text-info-emphasis border-info';
                
                let rangeText = '';
                if (alloc.pallet_names && alloc.pallet_names.length > 0) {
                    const startP = alloc.pallet_names[0];
                    const endP = alloc.pallet_names[alloc.pallet_names.length - 1];
                    rangeText = `<strong>Range:</strong> ${startP} to ${endP} (${alloc.pallets_count} pallets)`;
                } else {
                    rangeText = `<strong>Range:</strong> No pallets allocated yet.`;
                }

                rangeInfoDiv.innerHTML = `
                    <div class="fw-bold mb-1 text-primary"><i class="bi bi-info-circle"></i> Manual Assignment Details:</div>
                    <div class="mb-1" style="font-size:11px;"><strong>Warehouse:</strong> ${alloc.warehouse_name}</div>
                    <div class="mb-1" style="font-size:11px;">${rangeText}</div>
                    <div class="manual-warnings text-danger fw-bold small" style="font-size:11px;"></div>
                `;
            }
        } else {
            summaryHtml = '<div class="alert alert-info py-2 mb-0">No pallets allocated. Enter cartons and/or pallets to see preview.</div>';
        }

        document.getElementById('pallet-preview-summary').innerHTML = summaryHtml;

        const gridRowId = (isManual && manualRowId) ? manualRowId : (firstAssignedRowId || defaultRowId);
        if (gridRowId) {
            loadPalletGridWithProposed(gridRowId, currentAllProposedPallets, firstAssignedRowIdx);
            setTimeout(() => {
                const activeCard = document.querySelector(`.allocation-item-card[data-row-id="${gridRowId}"]`);
                if (activeCard) {
                    activeCard.classList.remove('bg-white');
                    activeCard.classList.add('border-primary', 'bg-primary-subtle');
                }
            }, 50);
        } else {
            document.getElementById('modal-pallet-grid').innerHTML = '<div class="text-muted small p-3 text-center w-100">No row layout grid loaded. Switch to Manual Mode or select a specific Warehouse & Row.</div>';
        }
    }).fail(function(xhr) {
        const errorMsg = xhr.responseJSON ? (xhr.responseJSON.message || 'Error fetching preview') : 'Failed to fetch preview.';
        document.getElementById('pallet-preview-summary').innerHTML = `<div class="alert alert-danger py-2 mb-0">${errorMsg}</div>`;
    });
}

function getPalletDisplayName(rowName, palletNumber) {
    if (!rowName) return 'Pallet ' + palletNumber;
    const parts = rowName.split(/\s+to\s+/i);
    const firstPallet = parts[0];
    const match = firstPallet.match(/^(.*?)(\d+)$/);
    if (match) {
        const prefix = match[1];
        const startNum = parseInt(match[2], 10);
        const digits = match[2].length;
        const actualNum = startNum + palletNumber - 1;
        return prefix + String(actualNum).padStart(digits, '0');
    }
    return rowName + ' - P' + palletNumber;
}

let currentAllProposedPallets = [];

function loadPalletGridWithProposed(rowId, allProposedArray, activeCardRowIdx) {
    const gridContainer = document.getElementById('modal-pallet-grid');
    gridContainer.innerHTML = '<div class="text-center w-100 py-3"><div class="spinner-border spinner-border-sm text-primary"></div> Loading pallet grid...</div>';

    let rowName = '';

    warehouses.forEach(wh => {
        if (wh.rows) {
            const foundRow = wh.rows.find(r => r.id == rowId);
            if (foundRow) rowName = foundRow.row_name;
        }
    });

    $.get('/warehouses/rows/' + rowId + '/pallets', function(data) {
        gridContainer.innerHTML = '';
        let occupiedProposed = [];
        let reservedOtherProposed = [];

        data.pallets.forEach(function(pallet) {
            const displayName = getPalletDisplayName(rowName, pallet.pallet_number);

            let proposedItem = null;
            if (Array.isArray(allProposedArray)) {
                proposedItem = allProposedArray.find(p => {
                    const clean = p.name.split(' (')[0];
                    return p.row_id == rowId && clean === displayName;
                });
            }

            const isForActiveCard = proposedItem ? ((activeCardRowIdx && proposedItem.row_idx == activeCardRowIdx) || proposedItem.is_active) : false;

            if (proposedItem && isForActiveCard && !pallet.is_empty) {
                occupiedProposed.push(displayName);
            }
            if (proposedItem && !isForActiveCard && pallet.is_empty) {
                reservedOtherProposed.push(`${displayName} (Row ${proposedItem.row_idx})`);
            }

            const box = document.createElement('div');
            box.className = 'pallet-box p-2 border rounded text-center small position-relative';
            box.style.width = '120px';
            box.style.minHeight = '75px';
            box.style.cursor = pallet.is_empty ? 'pointer' : 'not-allowed';
            box.dataset.number = pallet.pallet_number;
            box.dataset.isEmpty = pallet.is_empty ? '1' : '0';
            box.dataset.displayName = displayName;

            if (proposedItem && pallet.is_empty) {
                if (isForActiveCard) {
                    box.style.backgroundColor = '#cfe2ff';
                    box.style.borderColor = '#9ec5fe';
                    box.style.borderWidth = '2px';
                    box.style.boxShadow = '0 0 5px rgba(13, 110, 253, 0.5)';
                    box.innerHTML = `
                        <div class="fw-bold text-primary" style="font-size:11px;">${displayName}</div>
                        <div class="text-muted fw-semibold" style="font-size:10px; margin-top: 4px;">[ Proposed ]</div>
                    `;
                } else {
                    box.style.backgroundColor = '#fff3cd';
                    box.style.borderColor = '#ffe69c';
                    box.style.borderWidth = '2px';
                    box.style.boxShadow = '0 0 4px rgba(255, 193, 7, 0.5)';
                    box.innerHTML = `
                        <div class="fw-bold text-warning-emphasis" style="font-size:11px;">${displayName}</div>
                        <div class="text-dark-emphasis fw-bold" style="font-size:9.5px; margin-top: 4px;">[ Reserved (Row ${proposedItem.row_idx}) ]</div>
                    `;
                }
            } else if (pallet.is_empty) {
                box.style.backgroundColor = '#d1e7dd';
                box.style.borderColor = '#a3cfbb';
                box.innerHTML = `
                    <div class="fw-bold text-success" style="font-size:11px;">${displayName}</div>
                    <div class="text-muted" style="font-size:10px; margin-top: 4px;">[ Empty ]</div>
                `;
            } else {
                box.style.backgroundColor = '#f8d7da';
                box.style.borderColor = '#f5c2c7';
                box.innerHTML = `
                    <div class="fw-bold text-danger" style="font-size:11px;">${displayName}</div>
                    <div class="text-truncate text-muted fw-semibold" style="font-size:9px; margin-top: 2px;" title="${pallet.product_name || ''}">${pallet.product_name || '[ Occupied ]'}</div>
                    <div class="text-muted" style="font-size:9px;">${pallet.carton_qty ? 'Qty: ' + pallet.carton_qty : '[ Occupied ]'}</div>
                `;
            }

            box.addEventListener('click', function() {
                if (!pallet.is_empty) return;
                if (!document.getElementById('mode_manual').checked) {
                    Swal.fire('Info', 'Switch to "Manual Override" allocation mode to manually assign pallets.', 'info');
                    return;
                }
                if (proposedItem && !isForActiveCard) {
                    Swal.fire('Reserved Pallet', `Pallet ${displayName} is already reserved by Form Row ${proposedItem.row_idx}. Please select an available (empty) pallet.`, 'warning');
                    return;
                }
                if (rowId) {
                    document.querySelector('.modal-manual-row').value = rowId;
                }
                document.querySelector('.modal-manual-pallet-start').value = pallet.pallet_number;
                fetchPreviewAndRender();
            });

            gridContainer.appendChild(box);
        });

        const warningDiv = document.querySelector('.manual-warnings');
        if (warningDiv) {
            const rangeInfoDiv = document.querySelector('.manual-range-info');
            if (occupiedProposed.length > 0) {
                warningDiv.innerHTML = `⚠️ No Space Available: Pallet(s) ${occupiedProposed.join(', ')} are already occupied. Please select another starting position or row.`;
                if (rangeInfoDiv) {
                    rangeInfoDiv.className = 'manual-range-info p-2 mb-2 border rounded small bg-danger-subtle text-danger border-danger';
                }
            } else if (reservedOtherProposed.length > 0 && document.getElementById('mode_manual').checked) {
                const isManualRowSelected = document.querySelector('.modal-manual-row').value == rowId;
                if (isManualRowSelected) {
                    warningDiv.innerHTML = `⚠️ Reserved Pallets: Pallet(s) ${reservedOtherProposed.join(', ')} are already reserved by previous form rows.`;
                    if (rangeInfoDiv) {
                        rangeInfoDiv.className = 'manual-range-info p-2 mb-2 border rounded small bg-warning-subtle text-warning-emphasis border-warning';
                    }
                } else {
                    warningDiv.innerHTML = '';
                }
            } else {
                warningDiv.innerHTML = '';
            }
        }

    });
}

document.addEventListener('click', function (e) {
    const card = e.target.closest('.allocation-item-card');
    if (card && card.dataset.rowId) {
        const rowId = card.dataset.rowId;
        const rowIdx = card.dataset.rowIdx;
        document.querySelectorAll('.allocation-item-card').forEach(c => {
            c.classList.remove('border-primary', 'bg-primary-subtle');
            c.classList.add('bg-white');
        });
        card.classList.remove('bg-white');
        card.classList.add('border-primary', 'bg-primary-subtle');
        loadPalletGridWithProposed(rowId, currentAllProposedPallets, rowIdx);
    }

    if (e.target.classList.contains('preview-pallets-btn') || e.target.closest('.preview-pallets-btn')) {
        const btn = e.target.classList.contains('preview-pallets-btn') ? e.target : e.target.closest('.preview-pallets-btn');
        const row = btn.closest('tr');
        openUnifiedPalletModal(row);
    }
});

document.querySelectorAll('input[name="allocation_mode"]').forEach(radio => {
    radio.addEventListener('change', function() {
        if (this.value === 'manual') {
            document.querySelector('.manual-controls-section').classList.remove('d-none');
        } else {
            document.querySelector('.manual-controls-section').classList.add('d-none');
        }
        fetchPreviewAndRender();
    });
});

document.querySelector('.modal-manual-warehouse').addEventListener('change', function() {
    const whId = this.value;
    const rowSelect = document.querySelector('.modal-manual-row');
    rowSelect.innerHTML = '<option value="">-- Select Row --</option>';
    if (whId) {
        const wh = warehouses.find(w => w.id == whId);
        if (wh && wh.rows) {
            wh.rows.forEach(r => {
                rowSelect.innerHTML += `<option value="${r.id}">Row ${r.row_name} (Capacity: ${r.pallet_capacity})</option>`;
            });
        }
    }
    fetchPreviewAndRender();
});

document.querySelector('.modal-manual-row').addEventListener('change', function() {
    fetchPreviewAndRender();
});

document.querySelector('.modal-manual-pallet-start').addEventListener('input', function() {
    fetchPreviewAndRender();
});

document.getElementById('saveManualPalletBtn').addEventListener('click', function() {
    if (!activeRow) return;

    const isManual = document.getElementById('mode_manual').checked;
    const manualWhId = document.querySelector('.modal-manual-warehouse').value;
    const manualRowId = document.querySelector('.modal-manual-row').value;
    const manualPalletStart = document.querySelector('.modal-manual-pallet-start').value;
    const infoDiv = activeRow.querySelector('.manual-pallet-info');

    if (isManual) {
        if (!manualWhId) {
            Swal.fire('Warning', 'Please select a Warehouse for manual assignment.', 'warning');
            return;
        }

        const whSelect = activeRow.querySelector('.warehouse-select');
        if (whSelect && manualWhId) {
            whSelect.value = manualWhId;
        }

        activeRow.querySelector('.manual-row-id').value = manualRowId || '';
        activeRow.querySelector('.manual-pallet-start').value = manualPalletStart || '';

        const whObj = warehouses.find(w => w.id == manualWhId);
        const whName = whObj ? whObj.name : 'Warehouse';
        const rowObj = whObj && whObj.rows ? whObj.rows.find(r => r.id == manualRowId) : null;
        
        let rowName = rowObj ? rowObj.row_name : '';
        if (!rowName) {
            const firstCard = document.querySelector('#pallet-preview-summary .allocation-item-card');
            if (firstCard) {
                rowName = firstCard.querySelector('div:nth-child(3)')?.textContent?.replace('Row/Location:', '')?.trim() || 'Auto Row';
            } else {
                rowName = 'Auto Row';
            }
        }
        
        const startText = manualPalletStart ? `, Start: P${manualPalletStart}` : '';

        if (infoDiv) {
            infoDiv.innerHTML = `<span class="badge bg-warning text-dark"><i class="bi bi-pin-angle-fill me-1"></i>Manual: ${whName} - ${rowName}${startText}</span>`;
        }
    } else {
        activeRow.querySelector('.manual-row-id').value = '';
        activeRow.querySelector('.manual-pallet-start').value = '';
        
        let firstAllocText = '';
        const cards = document.querySelectorAll('#pallet-preview-summary .allocation-item-card');
        if (cards.length > 0) {
            const firstCard = cards[0];
            const whText = firstCard.querySelector('div:nth-child(2)')?.textContent?.replace('Warehouse:', '')?.trim() || '';
            const rowText = firstCard.querySelector('div:nth-child(3)')?.textContent?.replace('Row/Location:', '')?.trim() || '';
            const palletText = firstCard.querySelector('div:nth-child(4)')?.textContent?.replace('Pallets:', '')?.trim() || '';
            firstAllocText = `<span class="badge bg-success-subtle text-success border border-success"><i class="bi bi-magic me-1"></i>Auto: ${whText} - ${rowText} (${palletText})</span>`;
        } else {
            firstAllocText = `<span class="badge bg-secondary-subtle text-secondary border"><i class="bi bi-magic me-1"></i>Auto FIFO</span>`;
        }

        if (infoDiv) {
            infoDiv.innerHTML = firstAllocText;
        }
    }

    bootstrap.Modal.getInstance(document.getElementById('palletManualModal')).hide();
});

document.getElementById('clearManualPalletBtn').addEventListener('click', function() {
    document.getElementById('mode_auto').checked = true;
    document.querySelector('.manual-controls-section').classList.add('d-none');
    document.querySelector('.modal-manual-row').value = '';
    document.querySelector('.modal-manual-pallet-start').value = '';
    
    if (activeRow) {
        activeRow.querySelector('.manual-row-id').value = '';
        activeRow.querySelector('.manual-pallet-start').value = '';
        const infoDiv = activeRow.querySelector('.manual-pallet-info');
        if (infoDiv) infoDiv.innerHTML = '';
    }

    fetchPreviewAndRender();
});

});

// Move to next field on Enter instead of submitting the form
(function () {
    const form = document.getElementById('inboundForm');
    if (!form) return;

    form.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        const target = e.target;
        if (!target) return;

        // Allow buttons to be clicked with Enter
        if (target.tagName === 'BUTTON' || target.type === 'submit') return;

        // Allow newlines in textarea only with Shift+Enter
        if (target.tagName === 'TEXTAREA' && e.shiftKey) return;

        e.preventDefault();

        const selector = 'input:not([type="hidden"]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled]):not([readonly])';
        const fields = Array.from(form.querySelectorAll(selector)).filter(el => {
            if (el.tabIndex === -1) return false;
            return el.offsetParent !== null;
        });

        const idx = fields.indexOf(target);
        if (idx !== -1 && idx + 1 < fields.length) {
            const next = fields[idx + 1];
            next.focus();
            if (next.select && (next.tagName === 'INPUT' && next.type !== 'checkbox' && next.type !== 'radio')) {
                try { next.select(); } catch (_) {}
            }
        }
    });
})();
</script>
@endpush
