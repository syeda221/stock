@extends('layouts.app')

@section('content')
<div class="row g-3">
    <div class="col-12">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <div>
                <h4 class="fw-bold mb-1"><i class="bi bi-file-earmark-arrow-up text-primary me-2"></i>Import Opening Stock</h4>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0" style="font-size: 13px;">
                        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}" class="text-decoration-none">Dashboard</a></li>
                        <li class="breadcrumb-item"><a href="{{ route('opening-stock.index') }}" class="text-decoration-none">Opening Stock</a></li>
                        <li class="breadcrumb-item active" aria-current="page">Import</li>
                    </ol>
                </nav>
            </div>
            <a href="{{ route('opening-stock.index') }}" class="btn btn-sm btn-outline-secondary rounded-3">
                <i class="bi bi-arrow-left me-1"></i> Back to List
            </a>
        </div>
    </div>

    @if(session('error'))
    <div class="col-12">
        <div class="alert alert-danger border-0 shadow-sm rounded-4 mb-3">
            <div class="d-flex align-items-start gap-2">
                <i class="bi bi-exclamation-octagon-fill text-danger fs-5 mt-1"></i>
                <div class="w-100">
                    <div class="fw-bold">Import Issue</div>
                    <div>{!! session('error') !!}</div>
                    @if(session('import_errors') && count(session('import_errors')) > 0)
                        <div class="mt-2 pt-2 border-top border-danger border-opacity-25">
                            <div class="fw-semibold small mb-1">All Skipped / Error Rows ({{ count(session('import_errors')) }}):</div>
                            <ul class="mb-0 ps-3 small" style="max-height: 300px; overflow-y: auto;">
                                @foreach(session('import_errors') as $err)
                                    <li>{{ $err }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
    @endif

    @if(session('success'))
    <div class="col-12">
        <div class="alert alert-success border-0 shadow-sm rounded-4 mb-3">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-check-circle-fill text-success fs-5"></i>
                <div class="fw-semibold">{!! session('success') !!}</div>
            </div>
        </div>
    </div>
    @endif

    <div class="col-md-8">
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="card-header bg-white border-bottom pt-3 pb-3 px-4">
                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-cloud-upload text-primary me-2"></i>Upload Opening Stock CSV</h6>
            </div>
            <div class="card-body p-4">
                <form action="{{ route('opening-stock.import.store') }}" method="POST" enctype="multipart/form-data">
                    @csrf

                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-secondary">Import Mode <span class="text-danger">*</span></label>
                        <div class="d-flex flex-column gap-2 mt-1">
                            <label class="d-flex align-items-start gap-2 p-3 border rounded-3 cursor-pointer" style="cursor:pointer;" id="mode-update-label">
                                <input type="radio" name="import_mode" value="update_only" id="mode_update_only" class="form-check-input mt-0 flex-shrink-0" checked>
                                <div>
                                    <div class="fw-semibold text-dark" style="font-size:13.5px;">
                                        <i class="bi bi-pencil-square text-primary me-1"></i> Update Batch Info Only
                                    </div>
                                    <div class="text-muted" style="font-size:12px;">
                                        Match existing stock by Item Code and update only IBD, PO, SAP Batch, Vendor Batch, dates etc.
                                        <strong class="text-success">Warehouse &amp; pallet locations will NOT change.</strong>
                                    </div>
                                </div>
                            </label>
                            <label class="d-flex align-items-start gap-2 p-3 border rounded-3" style="cursor:pointer;" id="mode-append-label">
                                <input type="radio" name="import_mode" value="append" id="mode_append" class="form-check-input mt-0 flex-shrink-0">
                                <div>
                                    <div class="fw-semibold text-dark" style="font-size:13.5px;">
                                        <i class="bi bi-plus-circle text-success me-1"></i> Append / Add Stock
                                    </div>
                                    <div class="text-muted" style="font-size:12px;">
                                        Add new opening stock items from CSV to existing stock.
                                        <strong class="text-success">Existing records will NOT be deleted.</strong>
                                    </div>
                                </div>
                            </label>
                            <label class="d-flex align-items-start gap-2 p-3 border rounded-3" style="cursor:pointer;" id="mode-replace-label">
                                <input type="radio" name="import_mode" value="full_replace" id="mode_full_replace" class="form-check-input mt-0 flex-shrink-0">
                                <div>
                                    <div class="fw-semibold text-dark" style="font-size:13.5px;">
                                        <i class="bi bi-arrow-repeat text-warning me-1"></i> Full Replace
                                    </div>
                                    <div class="text-muted" style="font-size:12px;">
                                        Delete all existing opening stock and re-import from scratch with auto-assigned locations.
                                        <strong class="text-danger">This will re-assign all pallet locations.</strong>
                                    </div>
                                </div>
                            </label>
                        </div>
                    </div>

                    <div class="mb-3" id="warehouse-field">
                        <label class="form-label fw-semibold small text-secondary">Warehouse <small class="text-muted">(leave empty for auto-assignment)</small></label>
                        <select name="warehouse_id" class="form-select rounded-3 py-2">
                            <option value="">Auto-Assign (find available space)</option>
                            @foreach($warehouses as $w)
                                <option value="{{ $w->id }}">{{ $w->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-semibold small text-secondary">CSV File <span class="text-danger">*</span></label>
                        <input type="file" name="csv_file" class="form-control rounded-3 py-2" accept=".csv,.txt" required>
                        <div class="form-text mt-2">
                            Upload a CSV file containing your opening inventory items.
                            <a href="{{ route('opening-stock.import.template') }}" class="fw-semibold text-primary text-decoration-none">
                                <i class="bi bi-download me-1"></i>Download Template
                            </a>
                        </div>
                        @error('csv_file')
                            <div class="text-danger small mt-1"><i class="bi bi-x-circle me-1"></i>{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-semibold small text-secondary">CSV Format & Requirements</label>
                        <div class="p-3 bg-light rounded-3 border" style="font-size: 13px;">
                            <p class="mb-2 fw-semibold text-dark"><i class="bi bi-info-circle me-1 text-primary"></i>Required & Supported Headers:</p>
                            <code class="d-block p-2 bg-white rounded border text-dark font-monospace" style="font-size: 12px; word-break: break-all;">
                                Item Code, Units Received, IBD, PO, SAP Batch, Vendor Batch, MFG Date, Expiry Date, Quality Check, Blocked, Hold, Remarks
                            </code>
                            <hr class="my-2">
                            <p class="mb-1 fw-semibold text-dark">Data Specifications:</p>
                            <ul class="mb-0 text-muted ps-3" style="font-size: 12.5px;">
                                <li><strong>Item Code</strong> — Must exist in product catalog</li>
                                <li><strong>Quality Check</strong> — <code>pending</code> / <code>approved</code> / <code>rejected</code></li>
                                <li><strong>Blocked / Hold</strong> — <code>Yes</code> or <code>No</code></li>
                                <li><strong>Dates</strong> — <code>YYYY-MM-DD</code> or <code>DD.MM.YYYY</code> format</li>
                            </ul>
                        </div>
                    </div>

                    <div class="d-flex gap-2 pt-2">
                        <button type="submit" class="btn btn-primary px-4 py-2 rounded-3 fw-bold">
                            <i class="bi bi-upload me-1"></i> Upload & Import
                        </button>
                        <a href="{{ route('opening-stock.import.template') }}" class="btn btn-outline-secondary px-3 py-2 rounded-3">
                            <i class="bi bi-download me-1"></i> Template
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
            <div class="card-header bg-white border-bottom pt-3 pb-3 px-4">
                <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-card-checklist text-primary me-2"></i>Instructions</h6>
            </div>
            <div class="card-body p-4" style="font-size: 13px;">
                <ol class="mb-0 ps-3 text-secondary">
                    <li class="mb-3">Select a target warehouse or choose <strong>Auto-Assign</strong> to fill space dynamically via FIFO.</li>
                    <li class="mb-3">Download the sample CSV template to ensure headers match.</li>
                    <li class="mb-3">Ensure product Item Codes exist in the Products Master.</li>
                    <li class="mb-3">Save file in CSV format (comma-separated).</li>
                    <li class="mb-0">Click <strong>Upload & Import</strong> to process stock.</li>
                </ol>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {

    // ── Import Mode Toggle ────────────────────────────────────────
    const modeRadios      = document.querySelectorAll('input[name="import_mode"]');
    const warehouseField  = document.getElementById('warehouse-field');
    const updateLabel     = document.getElementById('mode-update-label');
    const appendLabel     = document.getElementById('mode-append-label');
    const replaceLabel    = document.getElementById('mode-replace-label');

    function applyMode() {
        const selected = document.querySelector('input[name="import_mode"]:checked').value;
        const showWarehouse = selected === 'full_replace' || selected === 'append';

        // Show warehouse for full replace or append
        warehouseField.style.display = showWarehouse ? '' : 'none';

        // Highlight active card
        updateLabel.classList.toggle('border-primary', selected === 'update_only');
        updateLabel.classList.toggle('bg-primary', selected === 'update_only');
        updateLabel.classList.toggle('bg-opacity-10', selected === 'update_only');

        appendLabel.classList.toggle('border-success', selected === 'append');
        appendLabel.classList.toggle('bg-success', selected === 'append');
        appendLabel.classList.toggle('bg-opacity-10', selected === 'append');

        replaceLabel.classList.toggle('border-warning', selected === 'full_replace');
        replaceLabel.classList.toggle('bg-warning', selected === 'full_replace');
        replaceLabel.classList.toggle('bg-opacity-10', selected === 'full_replace');
    }

    modeRadios.forEach(r => r.addEventListener('change', applyMode));
    applyMode(); // init

    @if(session('success'))
        Swal.fire({
            icon: 'success',
            title: 'Import Successful!',
            html: `{!! addslashes(session('success')) !!}`,
            confirmButtonColor: '#0d6efd',
            confirmButtonText: 'View Opening Stock',
        }).then(function() {
            window.location.href = '{{ route("opening-stock.index") }}';
        });
    @endif

    @if(session('error'))
        (function() {
            const importErrors = @json(session('import_errors', []));
            let errorHtml = '<div class="text-start">' + @json(session('error'));
            if (importErrors.length > 0) {
                errorHtml += '<div class="mt-2 fw-semibold small">All Skipped / Error Rows (' + importErrors.length + '):</div>';
                errorHtml += '<ul class="mt-1 mb-0 ps-3 small" style="max-height: 260px; overflow-y: auto;">';
                importErrors.forEach(function(e) {
                    const div = document.createElement('div');
                    div.textContent = e;
                    errorHtml += '<li>' + div.innerHTML + '</li>';
                });
                errorHtml += '</ul>';
            }
            errorHtml += '</div>';

            Swal.fire({
                icon: 'error',
                title: 'Import Issue',
                html: errorHtml,
                width: importErrors.length > 0 ? '42rem' : undefined,
                confirmButtonColor: '#dc3545',
                confirmButtonText: 'OK',
            });
        })();
    @endif
});
</script>
@endpush
