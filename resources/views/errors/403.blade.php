@extends('layouts.app')

@section('content')
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-7 col-lg-6">
            <div class="card border-0 shadow-sm rounded-4 text-center p-4 p-md-5">
                <div class="mb-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger bg-opacity-10 text-danger" style="width: 72px; height: 72px;">
                        <i class="bi bi-shield-lock-fill fs-1"></i>
                    </span>
                </div>
                <h2 class="fw-bold text-dark mb-2">403 — Access Denied</h2>
                <p class="text-muted mb-4">
                    You do not have permission to perform this action or view this page.
                    Please contact your administrator if you need access.
                </p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('dashboard') }}" class="btn btn-outline-secondary rounded-3 px-4">
                        <i class="bi bi-arrow-left me-1"></i> Go Back
                    </a>
                    <a href="{{ route('dashboard') }}" class="btn btn-primary rounded-3 px-4">
                        <i class="bi bi-house-door me-1"></i> Dashboard
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
