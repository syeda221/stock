@extends('layouts.app')

@section('content')
<div class="container-fluid p-4">
    <div class="mb-4">
        <h4 class="fw-bold text-dark mb-1"><i class="bi bi-gear-fill text-primary me-2"></i>Settings</h4>
        <p class="text-secondary small mb-0">Manage your account and application configuration</p>
    </div>

    <div class="row g-3">
        <div class="col-md-6 col-lg-4">
            <a href="{{ route('profile.edit') }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                    <div class="card-body d-flex align-items-center gap-3">
                        <div style="width: 48px; height: 48px; background: #dbeafe; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                            <i class="bi bi-person-fill" style="font-size: 22px; color: #2563eb;"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">My Profile</div>
                            <small class="text-muted">Name, email & password</small>
                        </div>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-6 col-lg-4">
            <a href="{{ route('users.index') }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                    <div class="card-body d-flex align-items-center gap-3">
                        <div style="width: 48px; height: 48px; background: #dcfce7; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                            <i class="bi bi-people-fill" style="font-size: 22px; color: #16a34a;"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">Users &amp; Access</div>
                            <small class="text-muted">Manage user accounts</small>
                        </div>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-6 col-lg-4">
            <a href="{{ route('shifts.index') }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                    <div class="card-body d-flex align-items-center gap-3">
                        <div style="width: 48px; height: 48px; background: #fef3c7; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                            <i class="bi bi-clock-history" style="font-size: 22px; color: #d97706;"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">Work Shifts</div>
                            <small class="text-muted">Login time restrictions</small>
                        </div>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-6 col-lg-4">
            <a href="{{ route('roles.index') }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                    <div class="card-body d-flex align-items-center gap-3">
                        <div style="width: 48px; height: 48px; background: #cffafe; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                            <i class="bi bi-shield-lock-fill" style="font-size: 22px; color: #0891b2;"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">Roles &amp; Permissions</div>
                            <small class="text-muted">Control access levels</small>
                        </div>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-6 col-lg-4">
            <a href="{{ route('login-logs.index') }}" class="text-decoration-none">
                <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                    <div class="card-body d-flex align-items-center gap-3">
                        <div style="width: 48px; height: 48px; background: #f3e8ff; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                            <i class="bi bi-shield-check" style="font-size: 22px; color: #7c3aed;"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">Login Audit Log</div>
                            <small class="text-muted">Track sign-in activity</small>
                        </div>
                    </div>
                </div>
            </a>
        </div>
    </div>
</div>
@endsection
