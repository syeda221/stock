@extends('layouts.app')

@section('content')
<div class="container-fluid p-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="fw-bold text-dark mb-1"><i class="bi bi-person-circle text-primary me-2"></i>My Profile</h4>
            <p class="text-secondary small mb-0">Update your account details and password</p>
        </div>
        <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary btn-sm rounded-3 px-3 fw-semibold">
            <i class="bi bi-arrow-left me-1"></i> Back to Dashboard
        </a>
    </div>

    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show rounded-3 small" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i>{{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger alert-dismissible fade show rounded-3 small" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i>
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="card border-0 shadow-sm rounded-4 col-12 col-md-8 col-lg-6 mx-auto">
        <div class="card-body p-4">
            <div class="d-flex align-items-center gap-3 mb-4 pb-3 border-bottom">
                <img src="https://ui-avatars.com/api/?name={{ urlencode($user->name) }}&background=random"
                     alt="User" style="width: 56px; height: 56px; border-radius: 999px; object-fit: cover;">
                <div>
                    <div class="fw-bold">{{ $user->name }}</div>
                    <div class="text-muted small">{{ $user->email }}</div>
                </div>
            </div>

            <form action="{{ route('profile.update') }}" method="POST">
                @csrf
                @method('PUT')

                <div class="mb-3">
                    <label class="form-label fw-semibold small">Full Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control rounded-3"
                           value="{{ old('name', $user->name) }}" required>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-semibold small">Email Address <span class="text-danger">*</span></label>
                    <input type="email" name="email" class="form-control rounded-3"
                           value="{{ old('email', $user->email) }}" required>
                </div>

                <hr class="my-4">
                <p class="fw-semibold small text-muted mb-3">Change Password <span class="fw-normal">(leave blank to keep current password)</span></p>

                <div class="mb-3">
                    <label class="form-label fw-semibold small">Current Password</label>
                    <input type="password" name="current_password" class="form-control rounded-3"
                           placeholder="Enter current password" autocomplete="current-password">
                </div>

                <div class="mb-3">
                    <label class="form-label fw-semibold small">New Password</label>
                    <input type="password" name="password" class="form-control rounded-3"
                           placeholder="New password (min 4 characters)" autocomplete="new-password">
                </div>

                <div class="mb-4">
                    <label class="form-label fw-semibold small">Confirm New Password</label>
                    <input type="password" name="password_confirmation" class="form-control rounded-3"
                           placeholder="Re-type new password" autocomplete="new-password">
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <a href="{{ route('dashboard') }}" class="btn btn-light rounded-3 px-4">Cancel</a>
                    <button type="submit" class="btn btn-primary rounded-3 px-4">
                        <i class="bi bi-save me-1"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
