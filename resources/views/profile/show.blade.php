<x-app-layout>
    <x-slot name="header">
        {{ __('Profile Dashboard') }}
    </x-slot>

    <style>
        .prof-avatar-img {
            width: 140px;
            height: 140px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid #6CB5F0;
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.12);
            margin-bottom: 14px;
        }
        .prof-info-list {
            border-top: 1px solid #e2e8f0;
            padding-top: 14px;
            margin-top: 12px;
            font-size: 0.85rem;
            text-align: left;
            display: flex;
            flex-direction: column;
            gap: 8px;
            width: 100%;
        }
        .prof-info-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            border-bottom: 1px dashed #e2e8f0;
            padding-bottom: 4px;
        }
        .prof-info-row:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }
        .prof-section-banner {
            background: #e0e7ff;
            color: #1e1b4b;
            font-weight: 700;
            font-size: 0.90rem;
            padding: 8px 12px;
            border-radius: 6px;
            border-bottom: 2px solid #6366f1;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .prof-perm-grid {
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 8px;
        }
        @media (min-width: 576px) {
            .prof-perm-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (min-width: 992px) {
            .prof-perm-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }
        @media (min-width: 1400px) {
            .prof-perm-grid {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
        }
        .prof-perm-item {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 0.80rem;
            font-weight: 600;
            color: #334155;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .prof-tabs-bar.nav-tabs {
            display: flex;
            background: #f1f5f9;
            border-bottom: 2px solid #cbd5e1;
            flex-wrap: wrap;
            margin: 0;
            padding: 0;
        }
        .prof-tabs-bar.nav-tabs .nav-item {
            flex: 1;
            min-width: 115px;
        }
        .prof-tabs-bar.nav-tabs .nav-link {
            width: 100%;
            padding: 12px 14px;
            font-weight: 700;
            font-size: 0.88rem;
            border: none;
            border-radius: 0;
            background: transparent;
            color: #64748b;
            border-bottom: 3px solid transparent;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin-bottom: 0;
        }
        .prof-tabs-bar.nav-tabs .nav-link:hover {
            background: #e2e8f0;
            color: #1e293b;
        }
        .prof-tabs-bar.nav-tabs .nav-link.active {
            background: #ffffff !important;
            color: #2563eb !important;
            border-bottom: 3px solid #2563eb !important;
        }
        [data-bs-theme="dark"] .prof-tabs-bar.nav-tabs {
            background: #0f172a;
            border-bottom-color: #334155;
        }
        [data-bs-theme="dark"] .prof-tabs-bar.nav-tabs .nav-link {
            color: #94a3b8;
        }
        [data-bs-theme="dark"] .prof-tabs-bar.nav-tabs .nav-link:hover {
            background: #1e293b;
            color: #f8fafc;
        }
        [data-bs-theme="dark"] .prof-tabs-bar.nav-tabs .nav-link.active {
            background: var(--bs-card-bg, #111827) !important;
            color: #60a5fa !important;
            border-bottom-color: #3b82f6 !important;
        }
        .prof-box-dashed {
            background: #f8fafc;
            border: 1px dashed #94a3b8;
            border-radius: 8px;
            padding: 14px;
        }
        .prof-box-soft {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            padding: 16px;
        }
        .prof-session-item {
            display: flex;
            align-items: center;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 6px 10px;
        }
        .prof-recovery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
            gap: 8px;
            font-family: monospace;
            font-size: 0.86rem;
            background: #ffffff;
            padding: 12px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
        }
        .prof-recovery-item {
            padding: 4px 8px;
            background: #f1f5f9;
            border-radius: 4px;
            color: #0f172a;
            font-weight: 600;
            text-align: center;
        }
        .prof-form-label {
            display: block;
            font-weight: 700;
            font-size: 0.85rem;
            color: #1e293b;
            margin-bottom: 4px;
        }
        .prof-form-input {
            padding: 8px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 0.90rem;
        }
        .prof-btn-primary {
            background: linear-gradient(to right, #2563eb, #1d4ed8);
            color: #ffffff;
            font-weight: 700;
            font-size: 0.88rem;
            padding: 8px 20px;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            box-shadow: 0 2px 6px rgba(37, 99, 235, 0.25);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .prof-btn-success {
            background: #16a34a;
            color: #ffffff;
            font-weight: 700;
            font-size: 0.85rem;
            padding: 8px 16px;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .prof-btn-secondary {
            background: #f1f5f9;
            color: #334155;
            font-weight: 600;
            font-size: 0.85rem;
            padding: 8px 16px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .prof-btn-danger {
            background: #ef4444;
            color: #ffffff;
            font-weight: 600;
            font-size: 0.85rem;
            padding: 8px 16px;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .prof-btn-slate {
            background: #475569;
            color: #ffffff;
            font-weight: 700;
            font-size: 0.86rem;
            padding: 8px 18px;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            box-shadow: 0 2px 6px rgba(71, 85, 105, 0.25);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        [data-bs-theme="dark"] .prof-perm-item,
        [data-bs-theme="dark"] .prof-box-dashed,
        [data-bs-theme="dark"] .prof-box-soft,
        [data-bs-theme="dark"] .prof-session-item {
            background: #1e293b;
            border-color: #334155;
            color: #e2e8f0;
        }
        [data-bs-theme="dark"] .prof-recovery-grid {
            background: #0f172a;
            border-color: #334155;
        }
        [data-bs-theme="dark"] .prof-recovery-item {
            background: #1e293b;
            color: #f1f5f9;
        }
        [data-bs-theme="dark"] .prof-form-label {
            color: #e2e8f0;
        }
        [data-bs-theme="dark"] .prof-btn-secondary {
            background: #1e293b;
            color: #e2e8f0;
            border-color: #475569;
        }
        [data-bs-theme="dark"] .prof-section-banner {
            background: #1e1b4b;
            color: #e0e7ff;
            border-bottom-color: #6366f1;
        }
        [data-bs-theme="dark"] .prof-info-list,
        [data-bs-theme="dark"] .prof-info-row {
            border-color: #334155;
        }
        [data-bs-theme="dark"] .prof-text-dark {
            color: #f1f5f9 !important;
        }
        [data-bs-theme="dark"] .prof-text-muted {
            color: #94a3b8 !important;
        }
    </style>

    <div class="row justify-content-center">
        <div class="col-md-12">
            <div class="row">
                <div class="col-xl-5">
                    <div class="card">
                        <div class="card-body profile-card pt-4 d-flex flex-column align-items-center text-center">
                            <img src="{{ Auth::user()->profile_photo_url }}" alt="{{ Auth::user()->name }}" class="profileImagePreview prof-avatar-img rounded-circle">
                            <h3 class="prof-text-dark" style="font-size: 1.35rem; font-weight: 800; color: #1e293b; margin: 0 0 8px 0;">{{ Auth::user()->name }}</h3>

                            <div style="margin-bottom: 10px;">
                                @if(Auth::user()->roles->isNotEmpty())
                                    @foreach (Auth::user()->roles as $role)
                                        <span style="display: inline-flex; align-items: center; gap: 5px; background: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe; padding: 4px 12px; border-radius: 20px; font-weight: 700; font-size: 0.84rem; margin: 2px;">
                                            <i class="bi bi-shield-check"></i>
                                            Act as : {{ ucfirst($role->name) }}
                                        </span>
                                    @endforeach
                                @else
                                    <div style="background: #fffbeb; border: 1px solid #fde68a; padding: 8px 12px; border-radius: 6px; color: #92400e; font-size: 0.82rem; text-align: left;">
                                        <p class="p-0 m-0"><strong>Hi, Your Registration is Completed.</strong></p>
                                        <p class="p-0 m-0 fw-semibold">But No Role Assigned.</p>
                                        <p class="p-0 m-0">Wait for Admin Approval. OR Contact Super Admin for More Information.</p>
                                    </div>
                                @endif
                            </div>

                            <div class="prof-info-list">
                                <div class="prof-info-row">
                                    <span class="prof-text-muted" style="color: #64748b; font-weight: 600;">Email:</span>
                                    <span class="prof-text-dark text-break text-end" style="color: #1e293b; font-weight: 700;">{{ Auth::user()->email }}</span>
                                </div>
                                <div class="prof-info-row">
                                    <span class="prof-text-muted" style="color: #64748b; font-weight: 600;">Mobile:</span>
                                    <span class="prof-text-dark text-end" style="color: #1e293b; font-weight: 700;">{{ Auth::user()->mobile ?? 'N/A' }}</span>
                                </div>
                                <div class="prof-info-row">
                                    <span class="prof-text-muted" style="color: #64748b; font-weight: 600;">Address:</span>
                                    <span class="prof-text-dark text-end" style="color: #1e293b; font-weight: 700;">{{ Auth::user()->address ?? 'N/A' }}</span>
                                </div>
                                <div class="prof-info-row">
                                    <span class="prof-text-muted" style="color: #64748b; font-weight: 600;">Member Since:</span>
                                    <span class="prof-text-dark text-end" style="color: #1e293b; font-weight: 700;">{{ Auth::user()->created_at ? Auth::user()->created_at->format('d M Y') : 'N/A' }}</span>
                                </div>
                            </div>

                            <div class="social-links mt-3">
                                <a wire:navigate.hover wire:current="active" href="#" class="twitter"><i class="bi bi-twitter"></i></a>
                                <a wire:navigate.hover wire:current="active" href="#" class="facebook"><i class="bi bi-facebook"></i></a>
                                <a wire:navigate.hover wire:current="active" href="#" class="instagram"><i class="bi bi-instagram"></i></a>
                                <a wire:navigate.hover wire:current="active" href="#" class="linkedin"><i class="bi bi-linkedin"></i></a>
                            </div>
                        </div>
                    </div>

                    <div class="row pt-3 g-1">
                        @canany(['create-role', 'edit-role', 'delete-role'])
                            <a wire:navigate.hover wire:current="active" class="btn btn-primary col-md mx-1" href="{{ route('admin-roles') }}">
                                <i class="fa-solid fa-users-gear"></i> Manage Roles</a>
                        @endcanany
                        @canany(['create-user', 'edit-user', 'delete-user'])
                            <a wire:navigate.hover wire:current="active" class="btn btn-success col-md mx-1" href="{{ route('admin-users') }}">
                                <i class="fa-solid fa-user-gear"></i> Manage Users</a>
                        @endcanany
                        @canany(['create', 'edit', 'delete','view'])
                            <a wire:navigate.hover wire:current="active" class="btn btn-info col-md mx-1" href="{{ route('dashboard') }}"><i class="fa-brands fa-squarespace"></i> {{ __('Dashboard') }}</a>
                        @endcanany
                    </div>
                </div>

                <div class="col-xl-7">
                    <div class="card overflow-hidden">
                        <!-- Tab Headers -->
                        <ul class="nav nav-tabs prof-tabs-bar" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#profile-overview" aria-selected="true" role="tab">
                                    <i class="bi bi-info-circle"></i> Overview
                                </button>
                            </li>
                            @if (Laravel\Fortify\Features::canUpdateProfileInformation() || Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" data-bs-toggle="tab" data-bs-target="#profile-edit" aria-selected="false" tabindex="-1" role="tab">
                                        <i class="bi bi-pencil-square"></i> Edit Profile
                                    </button>
                                </li>
                            @endif
                            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" data-bs-toggle="tab" data-bs-target="#profile-change-password" aria-selected="false" tabindex="-1" role="tab">
                                        <i class="bi bi-key"></i> Password
                                    </button>
                                </li>
                            @endif
                            @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" data-bs-toggle="tab" data-bs-target="#profile-two-factor" aria-selected="false" tabindex="-1" role="tab">
                                        <i class="bi bi-shield-check"></i> Two-Factor
                                    </button>
                                </li>
                            @endif
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#profile-browser-sessions" aria-selected="false" tabindex="-1" role="tab">
                                    <i class="bi bi-pc-display"></i> Sessions
                                </button>
                            </li>
                        </ul>

                        <div class="card-body pt-3">
                            <div class="tab-content pt-2">
                                <div class="p-3 tab-pane fade show active" id="profile-overview" role="tabpanel">
                                    <div class="prof-section-banner">
                                        <i class="bi bi-shield-check text-primary"></i> {{ __('Roles & System Permissions') }}
                                    </div>

                                    <div style="margin-bottom: 20px;">
                                        <h4 class="prof-text-muted" style="font-size: 0.85rem; text-transform: uppercase; color: #64748b; font-weight: 700; margin: 0 0 8px 0; letter-spacing: 0.5px;">Assigned Roles</h4>
                                        <div style="display: flex; flex-wrap: wrap; gap: 8px;">
                                            @forelse(Auth::user()->roles as $role)
                                                <span style="background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; font-weight: 700; font-size: 0.82rem; padding: 4px 10px; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px;">
                                                    <i class="bi bi-check-circle-fill" style="color: #10b981;"></i> {{ ucfirst($role->name) }} Role: Yes
                                                </span>
                                            @empty
                                                <p class="prof-text-muted" style="color: #94a3b8; font-size: 0.85rem; margin: 0;">No roles assigned.</p>
                                            @endforelse
                                        </div>
                                    </div>

                                    <div>
                                        <h4 class="prof-text-muted" style="font-size: 0.85rem; text-transform: uppercase; color: #64748b; font-weight: 700; margin: 0 0 10px 0; letter-spacing: 0.5px;">Effective Permissions</h4>
                                        <div class="prof-perm-grid">
                                            @if(Auth::user()->hasRole('Super Admin'))
                                                @foreach (\Spatie\Permission\Models\Permission::pluck('name') as $permission)
                                                    <div class="prof-perm-item">
                                                        <i class="bi bi-check-circle-fill" style="color: #3b82f6; flex-shrink: 0;"></i>
                                                        <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ ucfirst($permission) }}</span>
                                                    </div>
                                                @endforeach
                                            @else
                                                @forelse(Auth::user()->getPermissionsViaRoles()->pluck('name') as $permission)
                                                    <div class="prof-perm-item">
                                                        <i class="bi bi-check-circle-fill" style="color: #3b82f6; flex-shrink: 0;"></i>
                                                        <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ ucfirst($permission) }}</span>
                                                    </div>
                                                @empty
                                                    <p class="prof-text-muted" style="color: #94a3b8; font-size: 0.85rem; margin: 0;">No individual permissions assigned.</p>
                                                @endforelse
                                            @endif
                                        </div>
                                    </div>
                                </div>
                                @if (Laravel\Fortify\Features::canUpdateProfileInformation() || Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                                    <div class="p-3 tab-pane fade" id="profile-edit" role="tabpanel">
                                        @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                                            @livewire('profile.update-profile-information-form')
                                            <x-section-border />
                                        @endif
                                        @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                                            @livewire('profile.delete-user-form')
                                        @endif
                                    </div>
                                @endif
                                @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                                    <div class="p-3 tab-pane fade" id="profile-change-password" role="tabpanel">
                                            @livewire('profile.update-password-form')
                                    </div>
                                @endif
                                @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                                    <div class="p-3 tab-pane fade" id="profile-two-factor" role="tabpanel">
                                            @livewire('profile.two-factor-authentication-form')
                                    </div>
                                @endif
                                <div class="p-3 tab-pane fade" id="profile-browser-sessions" role="tabpanel">
                                    {{-- @if (Laravel\Jetstream\Jetstream::hasSessionFeatures()) --}}
                                        @livewire('profile.logout-other-browser-sessions-form')
                                    {{-- @endif --}}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div>
        <div class="mx-auto">
        </div>
    </div>
</x-app-layout>
